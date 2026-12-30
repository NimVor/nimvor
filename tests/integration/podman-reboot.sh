#!/usr/bin/env bash
#
# Run as root on a test server with NimVor installed (--enable-writes):
#   podman-reboot.sh create   install Podman and start a container through the panel
#   (reboot)
#   podman-reboot.sh check    the container must be serving again; then remove it

set -Eeuo pipefail
export NIMVOR_TESTING=1
P=http://127.0.0.1:${PORT:-8090}
# With --public-https the session cookie is HTTPS-only, and curl before 7.79 (EL9) will not send it over HTTP.
if curl --noproxy '*' -ksf -m 5 "https://127.0.0.1:${HTTPS_PORT:-8443}/healthz" >/dev/null 2>&1; then P=https://127.0.0.1:${HTTPS_PORT:-8443}; fi
NAME=reboot-check
URL=http://127.0.0.1:20811/
J=$(mktemp -d)
trap 'rm -rf "$J"' EXIT
CLI=(runuser -u nimvor -- env NIMVOR_CONFIG=/etc/nimvor/panel.php php /opt/nimvor/panel/bin/nimvor)
fail() { echo "FAIL: $*" >&2; journalctl -u nimvor-agent -u podman-restart --no-pager -n 30 -o cat >&2; podman ps -a >&2 || true; exit 1; }
waitfor() { local t=$1; shift; for _ in $(seq 1 "$t"); do "$@" >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }
token() { grep -o 'name="_token" value="[^"]*"' "$1" | head -1 | sed 's/.*value="//;s/"$//'; }
get() { curl --noproxy '*' -ksS -b "$J/c" -c "$J/c" -o "$J/page" "$P$1"; }
# post PAGE_WITH_FORM PATH field=value...
post() {
    local from=$1 path=$2 kv; shift 2
    get "$from"
    local args=(--data-urlencode "_token=$(token "$J/page")")
    for kv in "$@"; do args+=(--data-urlencode "$kv"); done
    curl --noproxy '*' -ksS -b "$J/c" -c "$J/c" -o "$J/post" "${args[@]}" "$P$path"
}
serving() { curl --noproxy '*' -fsS -m 10 "$URL"; }
installed() { journalctl -u nimvor-agent -o cat --no-pager | grep -q '"target":"container_runtime:podman","status":"succeeded"'; }

case ${1:-} in
create)
    password=podman-Reboot-4521
    printf '%s\n' "$password" | "${CLI[@]}" user:password admin >/dev/null
    post /login /login username=admin "password=$password"
    get /setup
    get /
    grep -q 'action="/logout"' "$J/page" || fail "could not sign in to the panel at $P"
    if ! command -v podman >/dev/null; then
        post /containers /containers/runtime/install engine=podman
        waitfor 900 installed || fail "Podman was not installed"
    fi
    # The panel's default restart policy, "Unless stopped".
    post /containers/create /containers/create runtime=podman "name=$NAME" image=docker.io/library/nginx:1.27-alpine ports=20811:80 restart=unless-stopped
    waitfor 600 serving || { sed 's/<[^>]*>//g' "$J/post" | grep -v '^[[:space:]]*$' | head -20 >&2; fail "the container does not answer"; }
    systemctl is-enabled podman-restart.service || fail "podman-restart.service is not enabled"
    echo "  ok  container created"
    ;;
check)
    waitfor 180 serving || fail "the container did not come back after the reboot"
    echo "  ok  container serving after the reboot"
    podman rm -f "$NAME" >/dev/null
    ;;
*) sed -n '3,6p' "$0"; exit 2 ;;
esac
