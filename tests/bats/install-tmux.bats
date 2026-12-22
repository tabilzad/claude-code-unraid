#!/usr/bin/env bats
# scripts/install-tmux against a file:// mirror holding a tiny fake package.

load '../helpers/fixtures'

SCRIPT_UNDER_TEST="$SCRIPTS/install-tmux"

setup() {
  make_fakeroot
  export CCU_TEST_MODE=1
  MIRROR="$BATS_TEST_TMPDIR/mirror"
  PKG=tmux-3.5a-x86_64-1.txz
  make_pkg "$PKG"
  CACHE="$FAKEROOT/boot/config/plugins/$PLUGIN/pkg"
  LIBDIR="$FAKEROOT/usr/local/lib/$PLUGIN"
  TARGET="$LIBDIR/bin/tmux"
  STATE="$FAKEROOT/run/$PLUGIN/tmux.state"
  SOCK="$FAKEROOT/run/$PLUGIN/tmux.sock"
  # Every run of a packaged binary appends "<its path> <args>" here.
  export TMUX_CALLS="$BATS_TEST_TMPDIR/tmux-calls"
  # What a server already running on the socket reports as its version.
  export SERVER_VERSION_FILE="$BATS_TEST_TMPDIR/server-version"
}

# running_server VERSION: a server of tmux VERSION answers on the plugin's socket
running_server() {
  mkdir -p "$(dirname "$SOCK")"
  : >"$SOCK"
  printf '%s\n' "$1" >"$SERVER_VERSION_FILE"
}

# make_pkg NAME [without-binary|broken|reports=VERSION]
#   The packaged tmux prints "tmux <version from NAME>" for -V, unless it is
#   broken (fails the way a binary fails when the host's glibc is too old) or
#   reports another version. As a client it answers display-message with the
#   version in SERVER_VERSION_FILE (see running_server).
make_pkg() {
  local root="$BATS_TEST_TMPDIR/pkgroot-$1" version=${1#tmux-}
  version=${version%%-x86_64-*}
  case "${2:-}" in reports=*) version=${2#reports=} ;; esac
  rm -rf "$root"
  mkdir -p "$root/usr/bin" "$root/install" "$MIRROR"
  if [ "${2:-}" = broken ]; then
    cat >"$root/usr/bin/tmux" <<'FAKE'
#!/bin/bash
echo "$0: /lib64/libc.so.6: version GLIBC_2.99 not found" >&2
exit 1
FAKE
  elif [ "${2:-}" != without-binary ]; then
    cat >"$root/usr/bin/tmux" <<FAKE
#!/bin/bash
printf '%s\\n' "\$0 \$*" >>"\${TMUX_CALLS:-/dev/null}"
case "\$*" in
  -V) echo "tmux $version" ;;
  *display-message*) [ -s "\$SERVER_VERSION_FILE" ] && cat "\$SERVER_VERSION_FILE" ;;
  *) exit 1 ;;
esac
FAKE
  fi
  [ ! -e "$root/usr/bin/tmux" ] || chmod 0755 "$root/usr/bin/tmux"
  printf 'tmux: tmux\n' >"$root/install/slack-desc"
  (cd "$root" && tar -cJf "$MIRROR/$1" usr install)
}
pkg_sha() { sha256sum "$MIRROR/$1" | cut -d' ' -f1; }

# install [PKG] [URL] [SHA]
install() {
  local pkg=${1:-$PKG} url=${2:-file://$MIRROR/${1:-$PKG}} sha=${3:-$(pkg_sha "${1:-$PKG}")}
  TMUX_PKG="$pkg" TMUX_URL="$url" TMUX_SHA256="$sha" TMUX_SIZE="$(stat -c %s "$MIRROR/$pkg" 2>/dev/null || echo 100)" "$SCRIPT_UNDER_TEST"
}
state() { sed -n "s/^$1=//p" "$STATE"; }

@test "fresh install: fetches, verifies, caches and extracts usr/bin/tmux only" {
  run install
  [ "$status" -eq 0 ]
  [ "$(state version)" = 3.5a ]
  [ "$(state source)" = download ]
  [ "$(state path)" = "$TARGET" ]
  [ -z "$(state error)" ]
  assert_file_mode "$TARGET" 755
  [ "$("$TARGET" -V)" = "tmux 3.5a" ]
  [ -f "$CACHE/$PKG" ]
  [ -f "$CACHE/$PKG.sha256" ]
  [ ! -e "$LIBDIR/install" ]
  [ -z "$(find "$FAKEROOT/run/$PLUGIN" "$LIBDIR" -maxdepth 1 -name '*tmux.*' -type d)" ]
  [ -z "$(calls notify)" ]
}

@test "the extracted binary is tried before it is installed, never from noexec /run (#22)" {
  run install
  [ "$status" -eq 0 ]
  run cat "$TMUX_CALLS"
  # One probe, from a work directory under the plugin's lib dir, before the copy.
  [ "${#lines[@]}" -eq 1 ]
  [[ "${lines[0]}" == "$LIBDIR/.tmux."*"/usr/bin/tmux -V" ]]
  assert_not_contains "$output" "/run/"
}

@test "a binary that does not run on this host is refused and the installed one kept (#22)" {
  install >/dev/null
  make_pkg tmux-3.6b-x86_64-1.txz broken
  run install tmux-3.6b-x86_64-1.txz
  [ "$status" -eq 0 ]
  [ -z "$(state version)" ]
  assert_contains "$(state error)" "tmux 3.6b does not run on this host"
  assert_contains "$(state error)" "GLIBC_2.99 not found"
  [ "$("$TARGET" -V)" = "tmux 3.5a" ]
  assert_contains "$(calls notify)" "-i warning"
  [ -z "$(find "$LIBDIR" -maxdepth 1 -name '.tmux.*')" ]
}

@test "a binary that reports another version than the package is refused" {
  make_pkg tmux-3.6b-x86_64-1.txz reports=3.2a
  run install tmux-3.6b-x86_64-1.txz
  [ "$status" -eq 0 ]
  assert_contains "$(state error)" "tmux 3.6b does not run on this host (tmux -V: tmux 3.2a)"
  [ ! -e "$TARGET" ]
}

@test "an update warns when sessions still run in the replaced tmux server (#22)" {
  running_server 3.2a
  run install
  [ "$status" -eq 0 ]
  [ "$(state version)" = 3.5a ]
  [ -z "$(state error)" ]
  assert_contains "$(calls notify)" 'Restart\ Claude\ Code\ sessions'
  assert_contains "$(calls notify)" 'tmux\ 3.2a'
  assert_contains "$(cat "$FAKEROOT/var/log/$PLUGIN/install.log")" "still running in tmux 3.2a"
  assert_contains "$(cat "$TMUX_CALLS")" "$TARGET -S $SOCK display-message -p #{version}"
}

@test "no warning when the running server already is the installed version" {
  running_server 3.5a
  run install
  [ "$status" -eq 0 ]
  [ -z "$(calls notify)" ]
}

@test "without a tmux socket no server is queried" {
  printf '3.2a\n' >"$SERVER_VERSION_FILE"
  run install
  [ "$status" -eq 0 ]
  [ -z "$(calls notify)" ]
  assert_not_contains "$(cat "$TMUX_CALLS")" display-message
}

@test "a work directory left by an interrupted run is removed" {
  mkdir -p "$LIBDIR/.tmux.leftover/usr/bin"
  run install
  [ "$status" -eq 0 ]
  [ ! -e "$LIBDIR/.tmux.leftover" ]
}

@test "a valid cache is reused without downloading" {
  install >/dev/null
  rm -f "$TARGET"
  run install "$PKG" "file://$MIRROR/does-not-exist/$PKG"
  [ "$status" -eq 0 ]
  [ "$(state source)" = cache ]
  [ -x "$TARGET" ]
}

@test "a corrupt cache is re-downloaded" {
  install >/dev/null
  printf 'corrupt' >"$CACHE/$PKG"
  run install
  [ "$status" -eq 0 ]
  [ "$(state source)" = download ]
  cmp -s "$CACHE/$PKG" "$MIRROR/$PKG"
}

@test "download failure degrades with a warning and exits 0" {
  run install "$PKG" "file://$MIRROR/does-not-exist/$PKG"
  [ "$status" -eq 0 ]
  [ -z "$(state version)" ]
  assert_contains "$(state error)" "download failed"
  [ ! -e "$TARGET" ]
  assert_contains "$(calls notify)" "-i warning"
  assert_contains "$(calls notify)" 'tmux\ unavailable'
}

@test "a redirect to an http mirror is followed and the package still verified (#7)" {
  # This curl stub acts like curl redirected to an http mirror: refused unless
  # both --proto and --proto-redir allow http, otherwise it delivers the package.
  export STUB_PKG_FILE="$MIRROR/$PKG"
  cat >"$FAKEROOT/stubs/bin/curl" <<'STUB'
#!/usr/bin/env bash
proto='' redir='' out=''
while [ $# -gt 0 ]; do
  case "$1" in
    --proto) proto=$2 ;;
    --proto-redir) redir=$2 ;;
    --output) out=$2 ;;
  esac
  shift
done
allows_http() {
  case ",${1#=}," in
    *,http,*) return 0 ;;
  esac
  return 1
}
if ! allows_http "$proto" || ! allows_http "$redir"; then
  echo 'curl: (1) Protocol "http" disabled (in redirect)' >&2
  exit 1
fi
cp -- "${STUB_PKG_FILE:?}" "$out"
STUB
  chmod 0755 "$FAKEROOT/stubs/bin/curl"
  run install "$PKG" "https://slackware.uk/cumulative/slackware64-current/slackware64/ap/$PKG"
  [ "$status" -eq 0 ]
  [ -z "$(state error)" ]
  [ "$(state source)" = download ]
  [ "$("$TARGET" -V)" = "tmux 3.5a" ]
}

@test "a sha256 mismatch is rejected" {
  run install "$PKG" "" "0000000000000000000000000000000000000000000000000000000000000000"
  [ "$status" -eq 0 ]
  assert_contains "$(state error)" "sha256 mismatch"
  [ ! -e "$CACHE/$PKG" ]
  [ ! -e "$TARGET" ]
}

@test "a package without usr/bin/tmux is rejected after verification" {
  make_pkg tmux-3.3-x86_64-1.txz without-binary
  run install tmux-3.3-x86_64-1.txz
  [ "$status" -eq 0 ]
  assert_contains "$(state error)" "does not contain usr/bin/tmux"
  [ ! -e "$TARGET" ]
}

@test "invalid parameters are refused" {
  run env TMUX_PKG="screen-4.9-x86_64-1.txz" TMUX_URL="file://$MIRROR/$PKG" TMUX_SHA256="$(pkg_sha "$PKG")" "$SCRIPT_UNDER_TEST"
  [ "$status" -eq 0 ]
  assert_contains "$(state error)" "TMUX_PKG"
  run env TMUX_PKG="$PKG" TMUX_URL="https://evil.example/$PKG" TMUX_SHA256="$(pkg_sha "$PKG")" "$SCRIPT_UNDER_TEST"
  assert_contains "$(state error)" "TMUX_URL"
  # The Slackware 15.0 tree only holds 3.2a, which crashes on Unraid (#22).
  run env TMUX_PKG="$PKG" TMUX_URL="https://mirrors.slackware.com/slackware/slackware64-15.0/slackware64/ap/$PKG" TMUX_SHA256="$(pkg_sha "$PKG")" "$SCRIPT_UNDER_TEST"
  assert_contains "$(state error)" "TMUX_URL"
  run env TMUX_PKG="$PKG" TMUX_URL="file://$MIRROR/$PKG" TMUX_SHA256="nope" "$SCRIPT_UNDER_TEST"
  assert_contains "$(state error)" "TMUX_SHA256"
  [ ! -e "$TARGET" ]
}

@test "a symlink at the tmux target is refused" {
  mkdir -p "$(dirname "$TARGET")"
  ln -s "$FAKEROOT/etc/unraid-version" "$TARGET"
  run install
  [ "$status" -eq 0 ]
  assert_contains "$(state error)" "not a regular file"
  [ -L "$TARGET" ]
}

@test "older cached tmux packages are pruned to current plus one" {
  mkdir -p "$CACHE"
  for p in tmux-3.0-x86_64-1.txz tmux-3.1-x86_64-1.txz; do
    printf 'old' >"$CACHE/$p"
  done
  touch -d '2026-01-01' "$CACHE/tmux-3.0-x86_64-1.txz"
  touch -d '2026-01-02' "$CACHE/tmux-3.1-x86_64-1.txz"
  install >/dev/null
  run ls "$CACHE"
  assert_contains "$output" "tmux-3.1-x86_64-1.txz"
  assert_not_contains "$output" "tmux-3.0-x86_64-1.txz"
  assert_contains "$output" "$PKG"
}
