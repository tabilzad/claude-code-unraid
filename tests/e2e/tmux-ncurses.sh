#!/usr/bin/env bash
# Issue #22 end to end: the real Slackware tmux binaries on the library
# generation of current Unraid hosts (glibc 2.40+, ncurses 6.5), in the hostenv
# image. Needs network access and no root.
#
#   DEV_ENV_IMAGE=hostenv ./scripts/dev-env make e2e-tmux
#
# tmux 3.2a, the Slackware 15.0 build the plugin pinned before, passes ncurses
# string capabilities that ncurses 6.4-20230408 and later refuse to expand
# when the terminal description loaded at the time does not declare them.
# tparm() returns NULL, tmux writes it to the terminal anyway and the server
# segfaults, ending every session in it. tmux 3.4 switched to tiparm_s() and
# checks the result. The capabilities are Cs (cursor colour) and Ms (set the
# clipboard); tmux adds them for xterm-like terminals such as ttyd's xterm.js.
#
# Scenarios, each with one client attached on a pty (socat, like ttyd):
#   cursor       the pane sets the cursor colour (OSC 12), so tmux sends Cs
#   clipboard    the pane sets the clipboard (OSC 52, set-clipboard on): Ms
#   load-buffer  `tmux load-buffer -w -`, which Claude Code runs to copy inside
#                tmux: Ms
#
# Checks:
#   1 control: every scenario kills a tmux 3.2a server here (this environment
#     reproduces #22), using the old pin, fetched by its sha256
#   2 the real install-tmux installs the package from release/tmux.lock over
#     the old binary, leaves a running 3.2a server alone and reports it
#   3 the pinned binary needs nothing newer than Unraid 7.0.0 ships
#   4 every scenario leaves a server of the pinned tmux running, and the
#     capability reached the client terminal (the code path did run)
set -uo pipefail

PLUGIN=claude-code-unraid
REPO=${REPO_ROOT:-/work}
SCRIPTS="$REPO/src/usr/local/emhttp/plugins/$PLUGIN/scripts"
LOCK="$REPO/release/tmux.lock"
# The pin before issue #22, from the frozen Slackware 15.0 tree.
OLD_URL=https://slackware.uk/slackware/slackware64-15.0/slackware64/ap/tmux-3.2a-x86_64-1.txz
OLD_SHA256=c54aaafd013b09ade3ffbdc553b64b9a29835bc717435982defced205a6772b9
# What Unraid 7.0.0, the oldest supported release, provides (read from its
# release zip; docs/SPIKE.md section 12).
UNRAID_GLIBC=2.40
UNRAID_NCURSES=6.5.20240427
UNRAID_LIBS=" libc.so.6 libm.so.6 libresolv.so.2 libutil.so.1 libtinfo.so.6 libevent_core-2.1.so.7 "
SCENARIOS="cursor clipboard load-buffer"
pass_n=0
socks=()
pids=()

fail() {
  printf 'e2e-tmux: FAIL: %s\n' "$*" >&2
  local f
  for f in "$W"/*.log "$W"/root/var/log/"$PLUGIN"/install.log; do
    [ -f "$f" ] || continue
    printf -- '--- %s ---\n' "${f##*/}" >&2
    tail -n 30 "$f" >&2
  done
  exit 1
}
ok() {
  printf '  ok   %s\n' "$*"
  pass_n=$((pass_n + 1))
}

for tool in curl readelf socat sha256sum tar xz; do
  command -v "$tool" >/dev/null 2>&1 || {
    echo "e2e-tmux: missing $tool (run it in the hostenv image: DEV_ENV_IMAGE=hostenv ./scripts/dev-env make e2e-tmux)" >&2
    exit 1
  }
done
PKG=$(sed -n 's/^TMUX_PKG=//p' "$LOCK")
URL=$(sed -n 's/^TMUX_URL=//p' "$LOCK")
SHA=$(sed -n 's/^TMUX_SHA256=//p' "$LOCK")
SIZE=$(sed -n 's/^TMUX_SIZE=//p' "$LOCK")
VERSION=${PKG#tmux-}
VERSION=${VERSION%%-x86_64-*}
[ -n "$PKG" ] && [ -n "$URL" ] && [ -n "$SHA" ] || {
  echo "e2e-tmux: cannot read $LOCK" >&2
  exit 1
}

# Real behaviour only: no test-mode shortcuts in lib.sh.
unset CCU_TEST_MODE CCU_FORCE_WGET CCU_DOWNLOAD_REDIRECTS TMUX TMUX_PANE
export TERM=xterm-256color LANG=C.UTF-8

W=$(mktemp -d /tmp/e2e-tmux.XXXXXXXX)
cleanup() {
  local s pid
  for s in "${socks[@]}"; do
    "$W/old/usr/bin/tmux" -S "$s" kill-server 2>/dev/null
    "$W/root/usr/local/lib/$PLUGIN/bin/tmux" -S "$s" kill-server 2>/dev/null
  done
  for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null; done
  rm -rf "$W"
}
trap cleanup EXIT

# start_server BIN SOCK SESSION COMMAND [CONF]: a detached session on SOCK
start_server() {
  socks+=("$2")
  "$1" -S "$2" -f "${5:-/dev/null}" new-session -d -s "$3" -x 80 -y 24 "$4"
}

# scenario BIN NAME: start a server of BIN on a fresh socket, attach a client
# on a pty, play NAME and set RESULT to "alive" or "gone" for the server. The
# client's output is left in $SC/client.out. Not for $(...): it sets globals.
scenario() {
  local bin=$1 name=$2 sock conf pane client input
  RESULT=""
  SC=$(mktemp -d "$W/scenario.XXXXXXXX")
  sock=$SC/sock conf=$SC/tmux.conf
  : >"$conf"
  # The pane waits until the client is attached, so its output reaches it.
  pane="while [ ! -e $SC/go ]; do sleep 0.1; done"
  case "$name" in
    cursor) pane="$pane; printf '\\033]12;#ff8800\\007'; exec sleep 600" ;;
    clipboard)
      printf 'set -g set-clipboard on\n' >"$conf"
      pane="$pane; printf '\\033]52;c;aGVsbG8=\\007'; exec sleep 600"
      ;;
    load-buffer) pane="exec sleep 600" ;;
  esac
  start_server "$bin" "$sock" e2e "$pane" "$conf" || {
    RESULT="did not start"
    return 0
  }
  # The client's input is a fifo this shell holds open: socat needs both
  # directions for the client to get a terminal, and nothing is ever typed.
  mkfifo "$SC/input"
  exec {input}<>"$SC/input"
  socat - EXEC:"$bin -S $sock attach-session -t e2e",pty,setsid,ctty,stderr <&"$input" >"$SC/client.out" 2>&1 &
  client=$!
  pids+=("$client")
  for _ in $(seq 1 50); do
    "$bin" -S "$sock" list-clients 2>/dev/null | grep -q . && break
    sleep 0.1
  done
  : >"$SC/go"
  [ "$name" = load-buffer ] && printf 'hello' | "$bin" -S "$sock" load-buffer -w - 2>/dev/null
  sleep 3
  if "$bin" -S "$sock" has-session -t e2e 2>/dev/null; then RESULT=alive; else RESULT=gone; fi
  "$bin" -S "$sock" kill-server 2>/dev/null
  kill "$client" 2>/dev/null
  wait "$client" 2>/dev/null
  exec {input}>&-
}

# sent_to_client NAME: the client terminal got the sequence NAME makes tmux send
sent_to_client() {
  case "$1" in
    cursor) grep -aqF $'\e]12;' "$SC/client.out" ;;
    *) grep -aqF $'\e]52;' "$SC/client.out" ;;
  esac
}

printf '\n==> environment\n'
ldd_line=$(ldd --version 2>&1 | head -n 1)
tinfo=$(readlink -f "$(ldconfig -p | sed -n 's/.*libtinfo\.so\.6 (libc6,x86-64) => //p' | head -n 1)")
printf '  %s; %s\n' "$ldd_line" "${tinfo##*/}"

printf '\n==> 1 control: the old pin (tmux 3.2a) crashes here\n'
curl -fsS --proto '=https' --proto-redir '=https' --tlsv1.2 --retry 3 --max-time 120 \
  -o "$W/old.txz" "$OLD_URL" 2>"$W/old-download.log" || fail "cannot download $OLD_URL"
[ "$(sha256sum "$W/old.txz" | cut -d' ' -f1)" = "$OLD_SHA256" ] || fail "the 3.2a package does not match its sha256"
mkdir -p "$W/old"
tar -xJf "$W/old.txz" -C "$W/old" usr/bin/tmux || fail "cannot extract the 3.2a package"
OLD="$W/old/usr/bin/tmux"
[ "$("$OLD" -V)" = "tmux 3.2a" ] || fail "the 3.2a binary does not run here"
for name in $SCENARIOS; do
  scenario "$OLD" "$name"
  [ "$RESULT" = gone ] || fail "tmux 3.2a survived '$name' ($RESULT): this environment does not reproduce #22"
  grep -aq 'server exited unexpectedly' "$SC/client.out" || fail "the 3.2a client did not report the crash in '$name'"
  ok "$name: the tmux 3.2a server crashed (client: server exited unexpectedly)"
done

printf '\n==> 2 install-tmux replaces the binary and reports the old server\n'
ROOTFS="$W/root"
TARGET="$ROOTFS/usr/local/lib/$PLUGIN/bin/tmux"
SOCK="$ROOTFS/run/$PLUGIN/tmux.sock"
NOTIFY_LOG="$W/notify.log"
mkdir -p "$(dirname "$TARGET")" "$(dirname "$SOCK")" "$ROOTFS/usr/local/emhttp/webGui/scripts"
install -m 0755 "$OLD" "$TARGET"
cat >"$ROOTFS/usr/local/emhttp/webGui/scripts/notify" <<EOF
#!/bin/sh
printf '%s\n' "\$*" >>"$NOTIFY_LOG"
EOF
chmod 0755 "$ROOTFS/usr/local/emhttp/webGui/scripts/notify"
# A session from before the update, in a server of the old binary.
start_server "$TARGET" "$SOCK" "$PLUGIN-before" "exec sleep 600" || fail "cannot start the 3.2a server"
ROOT="$ROOTFS" TMUX_PKG="$PKG" TMUX_URL="$URL" TMUX_SHA256="$SHA" TMUX_SIZE="$SIZE" \
  "$SCRIPTS/install-tmux" >"$W/install-tmux.log" 2>&1 || fail "install-tmux exited non-zero"
state() { sed -n "s/^$1=//p" "$ROOTFS/run/$PLUGIN/tmux.state"; }
[ -z "$(state error)" ] || fail "install-tmux recorded an error: $(state error)"
[ "$(state version)" = "$VERSION" ] || fail "tmux.state version is '$(state version)', expected $VERSION"
[ "$("$TARGET" -V)" = "tmux $VERSION" ] || fail "the installed tmux does not report $VERSION"
ok "tmux $VERSION downloaded from $URL, verified and installed (source: $(state source))"
"$OLD" -S "$SOCK" has-session -t "=$PLUGIN-before" 2>/dev/null || fail "the running 3.2a server did not survive the update"
[ "$("$TARGET" -S "$SOCK" display-message -p '#{version}')" = 3.2a ] || fail "tmux $VERSION cannot query the 3.2a server"
grep -q "still running in tmux 3.2a" "$ROOTFS/var/log/$PLUGIN/install.log" || fail "install-tmux did not log the old server"
grep -q "Restart Claude Code sessions" "$NOTIFY_LOG" || fail "install-tmux did not notify about the old server"
ok "the running 3.2a server was left alone, detected by the new client and reported (log and notification)"
"$OLD" -S "$SOCK" kill-server 2>/dev/null

printf '\n==> 3 the pinned binary fits Unraid %s\n' 7.0.0
needed=$(readelf -d "$TARGET" | sed -n 's/.*(NEEDED).*Shared library: \[\(.*\)\]/\1/p')
for lib in $needed; do
  case "$UNRAID_LIBS" in
    *" $lib "*) ;;
    *) fail "tmux $VERSION needs $lib, which Unraid 7.0.0 does not ship" ;;
  esac
done
versions=$(readelf -V -W "$TARGET")
glibc=$(printf '%s\n' "$versions" | grep -o 'GLIBC_[0-9][0-9.]*' | sed 's/^GLIBC_//' | sort -uV | tail -n 1)
ncurses=$(printf '%s\n' "$versions" | grep -o 'NCURSES6_TINFO_[0-9][0-9.]*' | sed 's/^NCURSES6_TINFO_//' | sort -uV | tail -n 1)
[ -n "$glibc" ] || fail "cannot read the glibc versions tmux $VERSION needs"
[ "$(printf '%s\n%s\n' "$glibc" "$UNRAID_GLIBC" | sort -V | tail -n 1)" = "$UNRAID_GLIBC" ] ||
  fail "tmux $VERSION needs GLIBC_$glibc; Unraid 7.0.0 has $UNRAID_GLIBC"
if [ -n "$ncurses" ]; then
  [ "$(printf '%s\n%s\n' "$ncurses" "$UNRAID_NCURSES" | sort -V | tail -n 1)" = "$UNRAID_NCURSES" ] ||
    fail "tmux $VERSION needs NCURSES6_TINFO_$ncurses; Unraid 7.0.0 has $UNRAID_NCURSES"
fi
ok "needs ${needed//$'\n'/ }; GLIBC_$glibc${ncurses:+, NCURSES6_TINFO_$ncurses}"

printf '\n==> 4 the pinned tmux %s survives every scenario\n' "$VERSION"
for name in $SCENARIOS; do
  scenario "$TARGET" "$name"
  [ "$RESULT" = alive ] || fail "tmux $VERSION did not survive '$name' ($RESULT)"
  sent_to_client "$name" || fail "'$name' did not reach the client terminal, so it proves nothing"
  ok "$name: the server is alive and the client terminal got the sequence"
done

printf '\ne2e-tmux: all %d checks passed\n' "$pass_n"
