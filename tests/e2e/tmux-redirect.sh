#!/usr/bin/env bash
# Issue #7 end to end: the tmux download redirected to an http mirror, with the
# real curl and the real install-tmux, inside the dev container as root.
#
#   ./scripts/dev-env --root make e2e-redirect
#
# A Slackware mirror may redirect a request to another mirror, and some of
# those are http: the Slackware redirector (mirrors.slackware.com), where the
# package came from when #7 was reported, picks one by location. The host in
# release/tmux.lock and an http mirror behind it are stood in for locally,
# nothing is fetched from the network:
#   - /etc/hosts points the lock's host at 127.0.0.1;
#   - an https server there, with a certificate from a throwaway CA added to
#     the system trust store, answers every request with a 302 to an http
#     mirror on 127.0.0.1:8080;
#   - that mirror serves a fake tmux package under the lock's path.
# install-tmux runs unmodified (not in test mode) against a fake root, with
# the URL from release/tmux.lock.
#
# Checks:
#   1 the setup reproduces #7: curl with the old flags refuses the redirect
#   2 install-tmux follows the redirect, verifies and extracts the package
#   3 a default download (the Claude binary's) still refuses the redirect
#   4 a tampered package on the http mirror is rejected by the pinned sha256
set -uo pipefail

PLUGIN=claude-code-unraid
REPO=${REPO_ROOT:-/work}
SCRIPTS="$REPO/src/usr/local/emhttp/plugins/$PLUGIN/scripts"
MIRROR_PORT=8080
# Everything about the package comes from the lock, so a re-pin is covered.
PKG=$(sed -n 's/^TMUX_PKG=//p' "$REPO/release/tmux.lock")
URL=$(sed -n 's/^TMUX_URL=//p' "$REPO/release/tmux.lock")
VERSION=${PKG#tmux-}
VERSION=${VERSION%%-x86_64-*}
HOST=${URL#https://}
HOST=${HOST%%/*}
AP=${URL#https://"$HOST"}
AP=${AP%/*}
CA_FILE=/usr/local/share/ca-certificates/ccu-e2e-redirect.crt
pass_n=0
pids=()

fail() {
  printf 'e2e-redirect: FAIL: %s\n' "$*" >&2
  local f
  for f in "$W"/*.log; do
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

[ "$(id -u)" = 0 ] || {
  echo "e2e-redirect: needs root (./scripts/dev-env --root make e2e-redirect)" >&2
  exit 1
}
for tool in curl openssl python3 update-ca-certificates xz; do
  command -v "$tool" >/dev/null 2>&1 || {
    echo "e2e-redirect: missing $tool" >&2
    exit 1
  }
done
if [ -z "$PKG" ] || [ "$URL" != "https://$HOST$AP/$PKG" ]; then
  echo "e2e-redirect: release/tmux.lock has no https TMUX_URL ending in TMUX_PKG" >&2
  exit 1
fi

# Real behaviour only: no test-mode shortcuts in lib.sh.
unset CCU_TEST_MODE CCU_FORCE_WGET CCU_DOWNLOAD_REDIRECTS

W=$(mktemp -d /tmp/e2e-redirect.XXXXXXXX)
cp /etc/hosts "$W/hosts.orig"

cleanup() {
  local pid
  for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null; done
  # /etc/hosts is a bind mount in a container: rewrite it, never replace it.
  cat "$W/hosts.orig" >/etc/hosts
  if [ -e "$CA_FILE" ]; then
    rm -f "$CA_FILE"
    update-ca-certificates --fresh >/dev/null 2>&1
  fi
  rm -rf "$W"
}
trap cleanup EXIT

# make_pkg DEST TEXT: a Slackware-shaped package whose usr/bin/tmux prints TEXT.
make_pkg() {
  local root="$W/pkgroot"
  rm -rf "$root"
  mkdir -p "$root/usr/bin" "$root/install" "$(dirname "$1")"
  printf '#!/bin/sh\necho "%s"\n' "$2" >"$root/usr/bin/tmux"
  chmod 0755 "$root/usr/bin/tmux"
  printf 'tmux: tmux (e2e fake)\n' >"$root/install/slack-desc"
  (cd "$root" && tar -cJf "$1" usr install)
}

printf '\n==> setup: CA, %s on 127.0.0.1, https redirector, http mirror\n' "$HOST"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=claude-code-unraid e2e CA' \
  -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign,cRLSign' \
  -keyout "$W/ca.key" -out "$W/ca.crt" >"$W/openssl.log" 2>&1 || fail "cannot create the CA"
openssl req -newkey rsa:2048 -nodes -subj "/CN=$HOST" \
  -keyout "$W/srv.key" -out "$W/srv.csr" >>"$W/openssl.log" 2>&1 || fail "cannot create the server key"
printf 'subjectAltName=DNS:%s\nextendedKeyUsage=serverAuth\n' "$HOST" >"$W/srv.ext"
openssl x509 -req -in "$W/srv.csr" -CA "$W/ca.crt" -CAkey "$W/ca.key" -CAcreateserial -days 2 \
  -extfile "$W/srv.ext" -out "$W/srv.crt" >>"$W/openssl.log" 2>&1 || fail "cannot sign the server certificate"
cp "$W/ca.crt" "$CA_FILE"
update-ca-certificates >/dev/null 2>&1 || fail "update-ca-certificates failed"
printf '127.0.0.1 %s\n' "$HOST" >>/etc/hosts

make_pkg "$W/mirror$AP/$PKG" "tmux $VERSION"
sha=$(sha256sum "$W/mirror$AP/$PKG" | cut -d' ' -f1)
size=$(stat -c %s "$W/mirror$AP/$PKG")

python3 -I -m http.server "$MIRROR_PORT" --bind 127.0.0.1 --directory "$W/mirror" >>"$W/mirror.log" 2>&1 &
pids+=("$!")

cat >"$W/redirector.py" <<'PY'
import http.server
import ssl
import sys

cert, key, target, log = sys.argv[1:5]


class Redirect(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def do_GET(self):
        with open(log, "a", encoding="utf-8") as f:
            f.write(self.path + "\n")
        self.send_response(302)
        self.send_header("Location", target + self.path)
        self.send_header("Content-Length", "0")
        self.end_headers()

    do_HEAD = do_GET

    def log_message(self, *args):
        pass


server = http.server.ThreadingHTTPServer(("127.0.0.1", 443), Redirect)
ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
ctx.load_cert_chain(cert, key)
server.socket = ctx.wrap_socket(server.socket, server_side=True)
server.serve_forever()
PY
python3 -I "$W/redirector.py" "$W/srv.crt" "$W/srv.key" "http://127.0.0.1:$MIRROR_PORT" "$W/redirector-requests.log" >"$W/redirector.log" 2>&1 &
pids+=("$!")

ready=0
for _ in $(seq 1 50); do
  if curl -s -o /dev/null "http://127.0.0.1:$MIRROR_PORT/" &&
    [ "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$URL")" = "302 http://127.0.0.1:$MIRROR_PORT$AP/$PKG" ]; then
    ready=1
    break
  fi
  sleep 0.2
done
[ "$ready" = 1 ] || fail "the redirector or the mirror did not come up"
ok "https://$HOST$AP/... answers 302 to http://127.0.0.1:$MIRROR_PORT$AP/... (trusted certificate)"

printf '\n==> 1 the setup reproduces #7\n'
rc=0
# The flags download() used before the fix, for the tmux download.
curl --fail --silent --show-error --proto '=https' --proto-redir '=https,http' --tlsv1.2 \
  --location --max-redirs 3 --output "$W/old-flags.out" -- "$URL" 2>"$W/old-flags.log" || rc=$?
[ "$rc" = 1 ] || fail "curl with the old flags exited $rc, expected 1 (unsupported protocol)"
grep -q 'Protocol "http"' "$W/old-flags.log" || fail "curl with the old flags did not report the http protocol"
ok "curl $(curl --version | sed -n '1s/^curl \([^ ]*\).*/\1/p') with the old flags: exit 1, $(head -n 1 "$W/old-flags.log")"

printf '\n==> 2 install-tmux follows the redirect\n'
run_install_tmux() {
  ROOT="$W/root" TMUX_PKG="$PKG" TMUX_URL="$URL" TMUX_SHA256="$sha" TMUX_SIZE="$size" \
    "$SCRIPTS/install-tmux" >"$W/install-tmux.log" 2>&1
}
state() { sed -n "s/^$1=//p" "$W/root/run/$PLUGIN/tmux.state"; }
# mirror_served: the http mirror answered 200 for the package since the log was
# last emptied (the servers append, so emptying it is safe).
mirror_served() { grep -aqE "\"GET $AP/$PKG HTTP/1\\.[01]\" 200 " "$W/mirror.log"; }
target="$W/root/usr/local/lib/$PLUGIN/bin/tmux"
cache="$W/root/boot/config/plugins/$PLUGIN/pkg/$PKG"
: >"$W/mirror.log"
run_install_tmux || fail "install-tmux exited non-zero"
[ -z "$(state error)" ] || fail "install-tmux recorded an error: $(state error)"
[ "$(state version)" = "$VERSION" ] || fail "tmux.state version is '$(state version)', expected $VERSION"
[ "$(state source)" = download ] || fail "tmux.state source is '$(state source)', expected download"
mirror_served || fail "the http mirror did not serve the package"
[ "$(sha256sum "$cache" | cut -d' ' -f1)" = "$sha" ] || fail "the cached package is not the verified one"
[ "$("$target" -V)" = "tmux $VERSION" ] || fail "the extracted tmux does not run"
ok "followed the redirect: the http mirror served the package, sha256 verified, cached and extracted"

printf '\n==> 3 a default download stays https only\n'
rc=0
# download() without CCU_DOWNLOAD_REDIRECTS, the way fetch_verified calls it
# for the Claude binary.
# shellcheck disable=SC2016 # expanded by the inner bash, from its arguments
ROOT="$W/root-strict" bash -c '. "$1/lib.sh" && download "$2" "$3" "$4"' _ \
  "$SCRIPTS" "$URL" "$W/strict.out" "$size" 2>"$W/strict.log" || rc=$?
[ "$rc" = 1 ] || fail "download() without CCU_DOWNLOAD_REDIRECTS exited $rc, expected 1"
grep -q 'Protocol "http"' "$W/strict.log" || fail "the default download did not refuse the http redirect"
[ ! -s "$W/strict.out" ] || fail "the default download wrote data"
ok "download() without CCU_DOWNLOAD_REDIRECTS refuses the same redirect (exit 1)"

printf '\n==> 4 a tampered package over http is rejected\n'
make_pkg "$W/mirror$AP/$PKG" "tampered"
rm -f "$cache" "$cache.sha256" "$target"
: >"$W/mirror.log"
run_install_tmux || fail "install-tmux exited non-zero on a tampered package"
mirror_served || fail "the tampered package was not fetched over http"
case "$(state error)" in
  *"sha256 mismatch"*) ;;
  *) fail "tmux.state error is '$(state error)', expected a sha256 mismatch" ;;
esac
[ ! -e "$target" ] || fail "a tampered tmux was extracted"
[ ! -e "$cache" ] || fail "a tampered package was cached"
ok "the tampered package was fetched over http and refused: $(state error)"

printf '\ne2e-redirect: all %d checks passed\n' "$pass_n"
