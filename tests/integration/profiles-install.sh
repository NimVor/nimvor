#!/usr/bin/env bash
#
# Installation profiles on a real systemd server (run as root in CI; the runner and every virtual machine):
# a FRESH installation for every profile, who can reach the panel from this computer's own addresses (loopback,
# the network address, IPv6 where there is any), the firewall, the agent's own reading of the result (Server → Network
# access), Local SSL with the CA trusted by the system, local domain resolution, switching modes, then REINSTALL and
# UPGRADE and UNINSTALL keeping what the administrator chose.
#
#   FORCE=--force-unsupported   passed to the installer (Debian experiments)
#
# It removes any earlier NimVor installation first (uninstall --purge) and leaves the server uninstalled.

set -uo pipefail
export NIMVOR_TESTING=1
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
FORCE=${FORCE:-}
PHPBIN=${PHPBIN:-php}
fail=0
ok() { echo "ok   $*"; }
bad() { echo "FAIL $*"; fail=1; }
expect() { if [[ $2 == "$3" ]]; then ok "$1: $2"; else bad "$1: got '$2', want '$3'"; fi; }
note() { echo "note $*"; }

# shellcheck source=../../installer/lib/desktop.sh
source "$ROOT/installer/lib/desktop.sh"
# shellcheck source=../../installer/lib/profiles.sh
source "$ROOT/installer/lib/profiles.sh"

HAVE6=0; [[ -e /proc/net/if_inet6 ]] && ip -6 addr show dev lo 2>/dev/null | grep -q '::1' && HAVE6=1
OWN_IPS=$(ip -4 -o addr show scope global | awk '{print $4}' | cut -d/ -f1)
OWN_IP=$(nv_lan_ip)
[[ -n $OWN_IP ]] || OWN_IP=$(awk '{print $1}' <<<"$OWN_IPS")
SUBNET=$(nv_lan_subnet)
echo "host: $(. /etc/os-release; echo "$PRETTY_NAME") $(uname -m); own address ${OWN_IP:-none}, private network ${SUBNET:-none}, IPv6 loopback $HAVE6"

# --- helpers
site_file() { for f in /etc/nginx/sites-available/nimvor-panel.conf /etc/nginx/nimvor-available/nimvor-panel.conf /etc/nginx/conf.d/nimvor-panel.conf; do [[ -e $f ]] && { echo "$f"; return; }; done; }
site_port() { nv_site_port "$(site_file)"; }
# code HOST PORT: the HTTP status of the panel's health page over HTTPS, or "refused".
code() {
    local host=$1 port=$2 out
    [[ $host == *:* ]] && host="[$host]"
    out=$(curl --noproxy '*' -sk -o /dev/null -w '%{http_code}' --max-time 5 "https://$host:$port/healthz" 2>/dev/null) || out=000
    [[ $out == 000 ]] && echo refused || echo "$out"
}
# act ACTION [JSON]: the answer's "data" (or the whole answer when the action failed)
act() {
    local out
    out=$(act_raw "$@")
    "$PHPBIN" -r '$j = json_decode($argv[1], true); echo json_encode(($j["success"] ?? false) ? ($j["data"] ?? new stdClass) : $j);' "$out"
}
act_raw() {
    curl -sS --noproxy '*' --unix-socket /run/nimvor/agent.sock -H "Authorization: Bearer $(cat /etc/nimvor/agent.token)" -H 'Content-Type: application/json' -d "${2:-{\}}" "http://agent/v1/actions/$1"
}
jget() { "$PHPBIN" -r '$j = json_decode(stream_get_contents(STDIN), true); $v = $j; foreach (explode(".", $argv[1]) as $k) { $v = is_array($v) ? ($v[$k] ?? null) : null; } echo is_bool($v) ? ($v ? "true" : "false") : (is_array($v) ? json_encode($v) : (string) $v);' "$1"; }
# the real panel and the agent answer
healthy() { curl --noproxy '*' -fsS http://127.0.0.1:8090/healthz >/dev/null 2>&1; }
waitfor() { local t=$1; shift; for _ in $(seq 1 "$t"); do "$@" && return 0; sleep 1; done; return 1; }
firewall_mentions() { # firewall_mentions PORT: 0 when an active firewall has a rule for it
    local p=$1
    local out
    if command -v ufw >/dev/null; then out=$(ufw status 2>/dev/null || true); if grep -q 'Status: active' <<<"$out"; then grep -qE "(^|[^0-9])$p(/tcp)?[[:space:]]" <<<"$out"; return; fi; fi
    if command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; then out=$({ firewall-cmd --list-ports; firewall-cmd --list-rich-rules; } 2>/dev/null || true); grep -q "$p" <<<"$out"; return; fi
    return 2
}
firewall_active() { local out; if command -v ufw >/dev/null; then out=$(ufw status 2>/dev/null || true); grep -q 'Status: active' <<<"$out" && return 0; fi; command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; }
listeners_on() { ss -ltnH 2>/dev/null | awk -v p=":$1" '$4 ~ p"$" {print $4}'; }

firewall_forget_panel() { # the uninstaller leaves firewall rules behind: drop those for the panel's ports so each profile is judged alone
    local n out
    if command -v ufw >/dev/null; then
        out=$(ufw status 2>/dev/null || true)
        if grep -q 'Status: active' <<<"$out"; then
            while n=$(ufw status numbered 2>/dev/null | grep -E '(^|[^0-9])84[4-5][0-9](/tcp)?[[:space:]]' | head -1 | sed -E 's/^\[ *([0-9]+)\].*/\1/'); [[ -n $n ]]; do
                ufw --force delete "$n" >/dev/null 2>&1 || break
            done
        fi
    fi
    if command -v firewall-cmd >/dev/null && firewall-cmd --state >/dev/null 2>&1; then
        for n in $(seq 8443 8459); do
            firewall-cmd --permanent --remove-port="$n/tcp" >/dev/null 2>&1 || true
        done
        firewall-cmd --permanent --list-rich-rules 2>/dev/null | grep -E 'port="84[45][0-9]"' | while IFS= read -r n; do
            firewall-cmd --permanent --remove-rich-rule="$n" >/dev/null 2>&1 || true
        done
        firewall-cmd --reload >/dev/null 2>&1 || true
    fi
}
fresh() { # remove any earlier installation completely
    firewall_forget_panel
    if [[ -d /opt/nimvor || -d /etc/nimvor ]]; then printf 'y\n' | "$ROOT/installer/uninstall.sh" --purge >/dev/null 2>&1; fi
    rm -rf /var/lib/nimvor-agent /var/lib/nimvor
    systemctl reset-failed 'nimvor-*' >/dev/null 2>&1 || true
}
install_with() { # install_with LABEL args... → installs, returns the installer's status
    local label=$1; shift
    "$ROOT/installer/install.sh" $FORCE --yes --install-deps --enable-writes --profile=none --admin-user=admin --admin-email=admin@nimvor.test "$@" >"/tmp/install-$label.log" 2>&1
    local rc=$?
    if [[ $rc -ne 0 ]]; then tail -25 "/tmp/install-$label.log"; fi
    return $rc
}
# The sums of what a reinstall or an upgrade must not change.
fingerprint() {
    { grep -E '^\s*listen |nimvor-netmode|ssl_certificate' "$(site_file)" 2>/dev/null; cat /etc/nimvor/install-profile 2>/dev/null; cat /var/lib/nimvor-agent/netmode.json 2>/dev/null | "$PHPBIN" -r '$j=json_decode(stream_get_contents(STDIN),true); echo is_array($j) ? ($j["mode"] ?? "") : "";'; } | sha256sum | cut -c1-16
}

common_checks() { # common_checks LABEL
    local l=$1
    waitfor 40 healthy && ok "$l: the panel answers on 127.0.0.1:8090" || bad "$l: the panel does not answer"
    if nginx -t >/dev/null 2>&1; then ok "$l: nginx -t"; else bad "$l: nginx -t: $(nginx -t 2>&1 | tail -3)"; fi
    # The panel's own plain-HTTP port is loopback only, whatever the profile.
    if listeners_on 8090 | grep -qvE '^(127\.0\.0\.1|\[::1\]):8090$'; then bad "$l: port 8090 listens beyond loopback: $(listeners_on 8090 | tr '\n' ' ')"; else ok "$l: port 8090 is loopback only"; fi
    [[ $(act netmode.status | jget supported) == true || -z $(site_file) ]] && ok "$l: the agent reads the panel's site (or there is none)" || bad "$l: the agent cannot read the site: $(act netmode.status | head -c 300)"
}

profile_checks() { # profile_checks PROFILE
    local p=$1 port bind
    port=$(site_port)
    [[ -n $port ]] || { bad "$p: no HTTPS site was written"; return; }
    bind=$(nv_site_bind "$(site_file)")
    expect "$p: install-profile record" "$(sed -n 's/^profile=//p' /etc/nimvor/install-profile 2>/dev/null)" "$p"
    expect "$p: the agent reports the profile" "$(act netmode.status | jget install_profile.profile)" "$p"
    case $p in
        desktop-dev|local-server)
            expect "$p: the site listens on loopback" "$bind" localhost
            expect "$p: the agent classifies it" "$(act netmode.status | jget detected.kind)" localhost
            expect "$p: 127.0.0.1 answers" "$(code 127.0.0.1 "$port")" 200
            for ip in $OWN_IPS; do expect "$p: $ip is refused" "$(code "$ip" "$port")" refused; done
            if listeners_on "$port" | grep -qvE '^(127\.0\.0\.1|\[::1\]):'"$port"'$'; then bad "$p: the HTTPS port listens beyond loopback: $(listeners_on "$port" | tr '\n' ' ')"; else ok "$p: the HTTPS port listens on loopback only"; fi
            if [[ $HAVE6 -eq 1 ]]; then
                grep -q "listen \[::1\]:$port ssl" "$(site_file)" && ok "$p: the site also listens on [::1]" || bad "$p: no [::1] listen line on a host with IPv6"
                expect "$p: ::1 answers" "$(code ::1 "$port")" 200
            fi
            if firewall_mentions "$port"; then bad "$p: the firewall has a rule for $port"; else ok "$p: nothing opened in the firewall for $port"; fi
            ;;
        lan-server)
            expect "$p: the site has the LAN guard" "$bind" "lan $SUBNET"
            expect "$p: the agent classifies it" "$(act netmode.status | jget detected.kind)" lan
            expect "$p: 127.0.0.1 answers" "$(code 127.0.0.1 "$port")" 200
            expect "$p: the network address $OWN_IP answers (it is inside $SUBNET)" "$(code "$OWN_IP" "$port")" 200
            grep -q 'return 403' "$(site_file)" && ok "$p: Nginx refuses addresses outside the network" || bad "$p: no refusal in the site"
            if firewall_active; then
                if firewall_mentions "$port"; then ok "$p: the firewall has a rule for $port"; else bad "$p: the active firewall has no rule for $port"; fi
                fwrules=$({ ufw status 2>/dev/null; firewall-cmd --list-rich-rules 2>/dev/null; } || true)
                if grep -q -- "$SUBNET" <<<"$fwrules"; then ok "$p: the firewall rule is limited to $SUBNET"; else bad "$p: the firewall rule is not limited to $SUBNET"; printf '%s\n' "$fwrules" | sed 's/^/      firewall: /'; fi
            else note "$p: no active firewall on this host: the firewall rule was not checked"; fi
            ;;
        public-server)
            expect "$p: the site listens on every address" "$bind" all
            expect "$p: 127.0.0.1 answers" "$(code 127.0.0.1 "$port")" 200
            expect "$p: the network address answers" "$(code "$OWN_IP" "$port")" 200
            if [[ $HAVE6 -eq 1 ]]; then expect "$p: ::1 answers" "$(code ::1 "$port")" 200; fi
            ;;
    esac
}

# ===================================================================== fresh installs, one per profile
for P in desktop-dev local-server lan-server public-server; do
    echo "=================== fresh installation: $P"
    if [[ $P == lan-server && -z $SUBNET ]]; then note "$P: this host has no private network: the LAN profile is refused, as it should be"; fresh; install_with lan-refused --install-profile=lan-server && bad "lan-server was installed without a private network" || ok "lan-server is refused without a private network"; continue; fi
    fresh
    args=(--install-profile="$P")
    [[ $P == public-server ]] && args+=(--public-https=8443)
    if ! install_with "$P" "${args[@]}"; then bad "$P: the installer failed"; continue; fi
    ok "$P: installed"
    common_checks "$P"
    profile_checks "$P"
done

# ===================================================================== custom: nothing preset
echo "=================== fresh installation: custom (no options)"
fresh
if install_with custom --install-profile=custom; then
    ok "custom: installed"
    common_checks custom
    [[ -z $(site_file) ]] && ok "custom: no HTTPS site was written (the panel stays on 127.0.0.1)" || bad "custom: an HTTPS site was written"
else bad "custom: the installer failed"; fi

# ===================================================================== no profile at all: earlier behaviour, nothing silent
echo "=================== fresh installation: no profile (earlier defaults)"
fresh
if install_with none; then
    ok "none: installed"
    grep -q 'no installation profile chosen' /tmp/install-none.log && ok "none: the installer said it kept the earlier defaults and named the suggestion" || bad "none: no notice about the earlier defaults"
    [[ ! -e /etc/nimvor/install-profile ]] && ok "none: no profile was recorded" || bad "none: a profile was recorded"
else bad "none: the installer failed"; fi

# ===================================================================== the full journey on a local profile
echo "=================== desktop-dev: Local SSL, local domains, switching, reinstall, upgrade, uninstall"
fresh
if install_with journey --install-profile=desktop-dev; then
    port=$(site_port)
    # Local SSL: create the CA, trust it in the system, give the panel a certificate from it.
    r=$(act netmode.apply "{\"mode\":\"localhost\",\"certificate\":\"local_ca\",\"create_ca\":true}")
    [[ $(jget verified <<<"$r") == true ]] && ok "local SSL: the panel was given a certificate from the local CA and verified" || bad "local SSL: netmode.apply: $(head -c 400 <<<"$r")"
    r=$(act localca.trust_install '{"confirm":true}')
    [[ $(act localca.status | jget trust.trusted) == true ]] && ok "local SSL: the system trusts the CA" || bad "local SSL: the CA is not trusted: $(head -c 300 <<<"$r")"
    # A client that verifies the certificate against the SYSTEM store (no -k, no --cacert).
    out=$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' --max-time 5 --resolve "localhost:$port:127.0.0.1" "https://localhost:$port/healthz" 2>&1) || true
    expect "local SSL: curl verifies the certificate with the system trust store" "$out" 200
    if [[ $HAVE6 -eq 1 ]]; then
        out=$(curl --noproxy '*' -sS -g -o /dev/null -w '%{http_code}' --max-time 5 "https://[::1]:$port/healthz" 2>&1) || true
        expect "local SSL: verified over IPv6 (::1 is in the certificate)" "$out" 200
    fi
    nginx -t >/dev/null 2>&1 && ok "local SSL: nginx -t after the change" || bad "local SSL: nginx -t fails"
    # Local domains.
    r=$(act localdns.add '{"name":"journey.test"}')
    got=$(getent hosts journey.test | awk '{print $1}' | head -1)
    expect "local domains: journey.test resolves through the system" "$got" 127.0.0.1
    [[ $(act localdns.status | jget entries) == *journey.test* ]] && ok "local domains: listed by the agent" || bad "local domains: not listed"
    # Switch to every address and back: the panel is reachable, then not.
    r=$(act netmode.apply '{"mode":"public","acknowledge_exposure":true}')
    [[ $(jget verified <<<"$r") == true ]] && ok "switching: public mode applied and verified" || bad "switching: public: $(head -c 400 <<<"$r")"
    expect "switching: the network address answers in public mode" "$(code "$OWN_IP" "$port")" 200
    FP=$(fingerprint)
    # A reinstall (no profile given) keeps who can reach the panel and the CA/trust.
    if install_with reinstall --reinstall; then
        ok "reinstall: completed"
        expect "reinstall: the site still listens on every address (what the administrator chose)" "$(nv_site_bind "$(site_file)")" all
        expect "reinstall: nothing the administrator chose changed" "$(fingerprint)" "$FP"
        [[ $(act localca.status | jget exists) == true ]] && ok "reinstall: the local CA is kept" || bad "reinstall: the local CA is gone"
        [[ $(act localdns.status | jget entries) == *journey.test* ]] && ok "reinstall: local domains kept" || bad "reinstall: local domains lost"
    else bad "reinstall: failed"; fi
    waitfor 40 healthy || bad "reinstall: the panel does not answer"
    # Back to this computer only.
    r=$(act netmode.apply '{"mode":"localhost"}')
    [[ $(jget verified <<<"$r") == true ]] && ok "switching: back to localhost, verified" || bad "switching: localhost: $(head -c 400 <<<"$r")"
    expect "switching: the network address is refused again" "$(code "$OWN_IP" "$port")" refused
    FP=$(fingerprint)
    # An upgrade of the installed tree keeps it too.
    systemctl reset-failed 'nimvor-*' >/dev/null 2>&1 || true # the steps before restarted the services many times in a few seconds
    if "$ROOT/installer/upgrade.sh" --yes --wait=0 >/tmp/upgrade.log 2>&1; then
        ok "upgrade: completed"
        expect "upgrade: nothing the administrator chose changed" "$(fingerprint)" "$FP"
        waitfor 40 healthy && ok "upgrade: the panel answers" || bad "upgrade: the panel does not answer"
        expect "upgrade: still localhost-only" "$(code "$OWN_IP" "$port")" refused
    else tail -20 /tmp/upgrade.log; bad "upgrade: failed"; fi
    # Uninstall keeps websites/data, removes NimVor's own site and services.
    printf 'y\n' | "$ROOT/installer/uninstall.sh" >/tmp/uninstall.log 2>&1 && ok "uninstall: completed" || { tail -10 /tmp/uninstall.log; bad "uninstall: failed"; }
    [[ -z $(site_file) ]] && ok "uninstall: the panel's Nginx site is gone" || bad "uninstall: the panel's Nginx site is still there"
    nginx -t >/dev/null 2>&1 && ok "uninstall: nginx -t still passes" || bad "uninstall: nginx -t fails after uninstall"
    [[ ! -d /opt/nimvor ]] && ok "uninstall: program files removed" || bad "uninstall: /opt/nimvor remains"
    [[ -d /etc/nimvor ]] && ok "uninstall: configuration kept without --purge" || bad "uninstall: configuration removed without --purge"
    expect "uninstall: the panel port is closed" "$(code "$OWN_IP" "$port")" refused
    # What an uninstall keeps, a resume restores: this computer only, as chosen (and never more).
    if install_with after-uninstall --resume; then
        ok "resume after uninstall: completed"
        waitfor 40 healthy && ok "resume after uninstall: the panel answers" || bad "resume after uninstall: the panel does not answer"
        port2=$(site_port)
        [[ -n $port2 ]] && ok "resume after uninstall: the HTTPS site is back (port $port2)" || bad "resume after uninstall: no HTTPS site"
        expect "resume after uninstall: it listens on this computer only, as before" "$(nv_site_bind "$(site_file)")" localhost
        expect "resume after uninstall: the network address is refused" "$(code "$OWN_IP" "${port2:-1}")" refused
        expect "resume after uninstall: 127.0.0.1 answers" "$(code 127.0.0.1 "${port2:-1}")" 200
    else bad "resume after uninstall: failed"; fi
else bad "journey: the installer failed"; fi

fresh
if (( fail )); then echo "installation profile checks FAILED"; exit 1; fi
echo "Installation profile checks passed."
