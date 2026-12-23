#!/usr/bin/env bash
# Who can reach the panel, with a real Nginx: the site the installer writes for each way of listening (localhost, local
# network, every address) is run on a high port in front of a dummy panel, and asked from this computer, from a
# private test address inside the chosen network, and from an address outside it (and over IPv6 where this host has it).
# Needs root (it adds and removes a test address), nginx, openssl, curl, ip and python3. Changes nothing that stays.
set -uo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
[[ $EUID -eq 0 ]] || { echo "skip: needs root"; exit 0; }
for c in nginx openssl curl ip python3; do command -v "$c" >/dev/null || { echo "skip: $c is not installed"; exit 0; }; done
T=$(mktemp -d)
fail=0
PORT=${LIVE_PORT:-18443}; BACK=${LIVE_BACKEND:-18090}
IN_IP=10.77.0.2; OUT_IP=""
ok() { echo "ok   $*"; }
bad() { echo "FAIL $*"; fail=1; }
cleanup() {
    [[ -f $T/nginx.pid ]] && kill "$(cat "$T/nginx.pid")" 2>/dev/null
    [[ -f $T/back.pid ]] && kill "$(cat "$T/back.pid")" 2>/dev/null
    [[ -n ${DEV:-} ]] && ip addr del "$IN_IP/24" dev "$DEV" 2>/dev/null
    rm -rf "$T"
}
trap cleanup EXIT
# shellcheck source=../../installer/lib/desktop.sh
source "$ROOT/installer/lib/desktop.sh"
# shellcheck source=../../installer/lib/profiles.sh
source "$ROOT/installer/lib/profiles.sh"

# A private address inside the chosen network, and one outside it: this host's own address on its main interface.
DEV=$(ip -4 route show default 2>/dev/null | awk '{print $5; exit}')
[[ -n $DEV ]] || DEV=$(ip -4 -o addr show scope global | awk '{print $2; exit}')
[[ -n $DEV ]] || { echo "skip: no network interface"; exit 0; }
ip addr add "$IN_IP/24" dev "$DEV" 2>/dev/null || { echo "skip: a test address cannot be added"; DEV=""; exit 0; }
for a in $(ip -4 -o addr show scope global | awk '{print $4}' | cut -d/ -f1); do [[ $a == "$IN_IP" ]] || { OUT_IP=$a; break; }; done
[[ -n $OUT_IP ]] || { echo "skip: no second address to ask from"; exit 0; }
HAVE6=0; [[ -e /proc/net/if_inet6 ]] && ip -6 addr show dev lo 2>/dev/null | grep -q '::1' && HAVE6=1

openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=t -keyout "$T/k.pem" -out "$T/c.pem" >/dev/null 2>&1
printf 'ok' > "$T/index.html"
python3 -m http.server "$BACK" --bind 127.0.0.1 --directory "$T" >/dev/null 2>&1 &
echo $! > "$T/back.pid"
sleep 1

start_nginx() { # $1 bind, $2 ipv6, $3 subnet
    if [[ -f $T/nginx.pid ]]; then
        local pid; pid=$(cat "$T/nginx.pid" 2>/dev/null)
        [[ -z $pid ]] || { kill "$pid" 2>/dev/null; for _ in 1 2 3 4 5 6 7 8 9 10; do kill -0 "$pid" 2>/dev/null || break; sleep 0.3; done; }
        rm -f "$T/nginx.pid"
    fi
    BIND=$1 PORT_HTTPS=$PORT PORT_PANEL=$BACK PORT_TERMINAL=18091 CERT=$T/c.pem KEY=$T/k.pem IPV6=$2 SUBNET=${3:-} nv_render_panel_site \
        | sed -e '/nimvor-dbtools.d/d' -e '/nimvor-streams.d/d' > "$T/site.conf"
    printf 'pid %s/nginx.pid;\nerror_log %s/e.log;\nevents {}\nhttp {\n access_log off;\n client_body_temp_path %s/b; proxy_temp_path %s/p; fastcgi_temp_path %s/f; uwsgi_temp_path %s/u; scgi_temp_path %s/s;\n include %s/site.conf;\n}\n' "$T" "$T" "$T" "$T" "$T" "$T" "$T" "$T" > "$T/nginx.conf"
    nginx -c "$T/nginx.conf" -p "$T" 2>"$T/start.err" || { cat "$T/start.err" "$T/e.log" 2>/dev/null; return 1; }
    sleep 0.5
}
# code ADDRESS [SOURCE]: the HTTP status, or "refused" when nothing answers.
code() {
    local host=$1 src=${2:-} out
    local -a a=(curl --noproxy '*' -sk -o /dev/null -w '%{http_code}' --max-time 4)
    [[ -n $src ]] && a+=(--interface "$src")
    [[ $host == *:* ]] && host="[$host]"
    out=$("${a[@]}" "https://$host:$PORT/" 2>/dev/null) || out=000
    [[ $out == 000 ]] && echo refused || echo "$out"
}
expect() { # name got want
    if [[ $2 == "$3" ]]; then ok "$1: $2"; else bad "$1: got $2, want $3"; fi
}

for v6 in 0 $([[ $HAVE6 -eq 1 ]] && echo 1); do
    tag=$([[ $v6 -eq 1 ]] && echo "IPv4+IPv6" || echo "IPv4")
    echo "== localhost ($tag)"
    start_nginx localhost "$v6" || { bad "nginx did not start (localhost, $tag)"; continue; }
    expect "localhost: this computer, 127.0.0.1" "$(code 127.0.0.1)" 200
    expect "localhost: the network address $OUT_IP is refused" "$(code "$OUT_IP")" refused
    expect "localhost: the test address $IN_IP is refused" "$(code "$IN_IP")" refused
    [[ $v6 -eq 1 ]] && expect "localhost: this computer over IPv6, ::1" "$(code ::1)" 200
    if ss -ltnH 2>/dev/null | awk '{print $4}' | grep -qE "^(0\.0\.0\.0|\*|\[::\]):$PORT$"; then bad "localhost: something listens on every address"; else ok "localhost: nothing listens on every address"; fi

    echo "== lan ($tag), network 10.77.0.0/24"
    start_nginx lan "$v6" 10.77.0.0/24 || { bad "nginx did not start (lan, $tag)"; continue; }
    expect "lan: this computer, 127.0.0.1" "$(code 127.0.0.1)" 200
    expect "lan: from inside the network ($IN_IP)" "$(code "$IN_IP" "$IN_IP")" 200
    expect "lan: from outside the network ($OUT_IP)" "$(code "$OUT_IP" "$OUT_IP")" 403
    [[ $v6 -eq 1 ]] && expect "lan: this computer over IPv6, ::1" "$(code ::1)" 200

    echo "== all addresses ($tag), as earlier installers"
    start_nginx all "$v6" || { bad "nginx did not start (all, $tag)"; continue; }
    expect "all: this computer" "$(code 127.0.0.1)" 200
    expect "all: the network address $OUT_IP" "$(code "$OUT_IP")" 200
done

if (( fail )); then echo "live exposure checks FAILED"; exit 1; fi
echo "Live exposure checks passed."
