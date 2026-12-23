#!/usr/bin/env bash
# installer/lib/profiles.sh: the installation profiles, the panel's Nginx site as the installer writes it (every way of
# listening, with real "nginx -t" when nginx is installed), the network arithmetic, the firewall rules and the options of
# install.sh. A fake "ip" is used; nothing on the machine is read or changed.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
mkdir -p "$T/bin"
fail=0
check() { if [[ $2 == "$3" ]]; then echo "ok   $1"; else echo "FAIL $1: got '$2', want '$3'"; fail=1; fi; }
has() { if grep -qE -- "$3" <<<"$2"; then echo "ok   $1"; else echo "FAIL $1: no match for $3"; fail=1; fi; }
hasnot() { if grep -qE -- "$3" <<<"$2"; then echo "FAIL $1: unexpected $3"; fail=1; else echo "ok   $1"; fi; }

fakeip() { # $1 route output, $2 addr output
    cat >"$T/bin/ip" <<EOT
#!/usr/bin/env bash
if [[ \$* == *"route get"* ]]; then printf '%s\n' '$1'; else printf '%s\n' '$2'; fi
EOT
    chmod +x "$T/bin/ip"
}
# shellcheck source=../../installer/lib/desktop.sh
source "$ROOT/installer/lib/desktop.sh"
# shellcheck source=../../installer/lib/profiles.sh
source "$ROOT/installer/lib/profiles.sh"
export NV_IP="$T/bin/ip"

# --- network arithmetic
check "net of /24" "$(nv_net_of 192.168.1.57 24)" "192.168.1.0/24"
check "net of /16" "$(nv_net_of 172.20.33.4 16)" "172.20.0.0/16"
check "net of /22" "$(nv_net_of 10.1.7.9 22)" "10.1.4.0/22"
check "net of /32" "$(nv_net_of 10.1.7.9 32)" "10.1.7.9/32"
nv_net_of 10.1.7.9 7 >/dev/null 2>&1 && { echo "FAIL a /7 was accepted"; fail=1; } || echo "ok   a /7 is refused"
nv_net_of 10.1.x.9 24 >/dev/null 2>&1 && { echo "FAIL junk was accepted"; fail=1; } || echo "ok   junk is refused"
for a in 10.0.0.1 192.168.5.5 172.16.0.1 172.31.255.1 100.64.0.1 100.127.1.1; do nv_is_private_ip $a || { echo "FAIL $a is private"; fail=1; }; done
for a in 8.8.8.8 172.32.0.1 172.15.0.1 100.128.0.1 203.0.113.9 192.169.0.1; do nv_is_private_ip $a && { echo "FAIL $a is not private"; fail=1; }; done
echo "ok   private and public addresses told apart"

# --- suggestions: what the environment looks like, never a decision
ADDRS_PRIV=$'2: enp2s0    inet 192.168.1.100/24 brd 192.168.1.255 scope global dynamic enp2s0'
ADDRS_PUB=$'2: eth0    inet 203.0.113.9/24 scope global eth0'
fakeip '1.1.1.1 via 192.168.1.1 dev enp2s0 src 192.168.1.100 uid 0' "$ADDRS_PRIV"
NV_DESKTOP=1 NV_DESKTOP_WHY="gdm3.service is running"
check "a desktop is suggested the developer profile" "$(nv_suggest_profile | cut -d'|' -f1)" "desktop-dev"
NV_DESKTOP=0
check "a headless machine on a private network: local development server" "$(nv_suggest_profile | cut -d'|' -f1)" "local-server"
fakeip '1.1.1.1 via 203.0.113.1 dev eth0 src 203.0.113.9 uid 0' "$ADDRS_PUB"
check "a machine with a public address: public server" "$(nv_suggest_profile | cut -d'|' -f1)" "public-server"
fakeip '' ''
check "no network at all: local development server" "$(nv_suggest_profile | cut -d'|' -f1)" "local-server"
fakeip '1.1.1.1 via 192.168.1.1 dev enp2s0 src 192.168.1.100 uid 0' "$ADDRS_PRIV"
check "the LAN subnet of the address in use" "$(nv_lan_subnet)" "192.168.1.0/24"
fakeip '1.1.1.1 via 203.0.113.1 dev eth0 src 203.0.113.9 uid 0' "$ADDRS_PUB"
check "no LAN subnet on a public address" "$(nv_lan_subnet)" ""
for p in "${NV_PROFILES[@]}"; do nv_profile_valid "$p" || { echo "FAIL $p invalid"; fail=1; }; [[ -n $(nv_profile_text "$p") && -n $(nv_profile_title "$p") ]] || { echo "FAIL $p undescribed"; fail=1; }; done
nv_profile_valid "everything" && { echo "FAIL a made-up profile is valid"; fail=1; }
echo "ok   every profile is described, a made-up one is refused"

# --- the panel's Nginx site
render() { BIND=$1 PORT_HTTPS=8443 PORT_PANEL=8090 PORT_TERMINAL=8091 CERT=/etc/ssl/nimvor/panel.crt KEY=/etc/ssl/nimvor/panel.key IPV6=$2 SUBNET=${3:-} nv_render_panel_site; }
cmp -s <(render all 1) "$ROOT/tests/fixtures/panel-site-all-ipv6.conf" && echo "ok   BIND=all (IPv6) is byte for byte what earlier installers wrote" || { echo "FAIL BIND=all differs from the earlier installer's site"; diff <(render all 1) "$ROOT/tests/fixtures/panel-site-all-ipv6.conf" | head; fail=1; }
cmp -s <(render all 0) "$ROOT/tests/fixtures/panel-site-all-ipv4.conf" && echo "ok   BIND=all (no IPv6) is byte for byte what earlier installers wrote" || { echo "FAIL BIND=all without IPv6 differs"; fail=1; }
L=$(render localhost 1)
has "localhost: loopback IPv4 only" "$L" '^    listen 127\.0\.0\.1:8443 ssl;$'
has "localhost: loopback IPv6" "$L" '^    listen \[::1\]:8443 ssl;$'
hasnot "localhost: no all-address listen" "$L" '^    listen (\[::\]:)?8443 ssl;$'
hasnot "localhost: no LAN guard" "$L" 'nimvor-netmode'
L4=$(render localhost 0)
hasnot "localhost without IPv6: no [::1]" "$L4" '\[::1\]:8443'
N=$(render lan 1 192.168.1.0/24)
has "lan: listens on every address" "$N" '^    listen 8443 ssl;$'
has "lan: marker with the network" "$N" '^# nimvor-netmode: lan 192\.168\.1\.0/24$'
has "lan: geo block" "$N" '^    192\.168\.1\.0/24 1;$'
has "lan: refusal after the listen lines" "$N" 'if \(\$nimvor_panel_lan = 0\) \{ return 403; \}'
check "lan: the refusal comes right after the last listen line" "$(grep -n 'listen \[::\]:8443 ssl;' <<<"$N" | cut -d: -f1)" "$(( $(grep -n 'return 403' <<<"$N" | cut -d: -f1) - 2 ))"
render lan 1 "" >/dev/null 2>&1 && { echo "FAIL a LAN site without a network was written"; fail=1; } || echo "ok   a LAN site needs its network"
render sideways 1 >/dev/null 2>&1 && { echo "FAIL an unknown bind was written"; fail=1; } || echo "ok   an unknown bind is refused"

# --- an existing site's binding is read back (a reinstall keeps it)
for case in "all 1" "all 0" "localhost 1" "localhost 0"; do
    set -- $case
    render "$1" "$2" > "$T/site.conf"
    check "a reinstall reads back '$case'" "$(nv_site_bind "$T/site.conf")" "$1"
done
render lan 1 10.0.0.0/8 > "$T/site.conf"
check "a reinstall reads back the LAN site and its network" "$(nv_site_bind "$T/site.conf")" "lan 10.0.0.0/8"
check "no site: all (as before)" "$(nv_site_bind "$T/none.conf")" "all"

# --- the port and the "this computer only" test, for every form of the site (a reinstall and "nimvor url" read them)
for form in "all 1" "all 0" "localhost 1" "localhost 0"; do
    set -- $form
    render "$1" "$2" > "$T/site.conf"
    check "the port of '$form'" "$(nv_site_port "$T/site.conf")" "8443"
    if nv_site_local_only "$T/site.conf"; then got=yes; else got=no; fi
    check "local only? '$form'" "$got" "$([[ $1 == localhost ]] && echo yes || echo no)"
done
render lan 1 10.0.0.0/8 > "$T/site.conf"
check "the port of a LAN site" "$(nv_site_port "$T/site.conf")" "8443"
nv_site_local_only "$T/nothing.conf" && { echo "FAIL a missing site is local only"; fail=1; } || echo "ok   a missing site is not 'local only'"
check "no site: no port" "$(nv_site_port "$T/nothing.conf")" ""

# --- firewall rules
check "ufw, LAN" "$(nv_firewall_rule lan 8443 192.168.1.0/24 ufw)" "ufw allow from 192.168.1.0/24 to any port 8443 proto tcp"
check "ufw, all" "$(nv_firewall_rule all 8443 "" ufw)" "ufw allow 8443/tcp"
check "firewalld, all" "$(nv_firewall_rule all 8443 "" firewalld)" "firewall-cmd --permanent --add-port=8443/tcp"
check "localhost: no rule at all" "$(nv_firewall_rule localhost 8443 "" ufw)" ""
has "firewalld, LAN: a rich rule for the network" "$(nv_firewall_rule lan 8443 192.168.1.0/24 firewalld)" 'source address="192\.168\.1\.0/24" port port="8443"'

# --- real nginx accepts every form
if command -v nginx >/dev/null && command -v openssl >/dev/null; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=t -keyout "$T/k.pem" -out "$T/c.pem" >/dev/null 2>&1
    for form in "all 1" "all 0" "localhost 1" "localhost 0" "lan 1 192.168.1.0/24" "lan 0 192.168.1.0/24"; do
        set -- $form
        if [[ $2 == 1 && ! -e /proc/net/if_inet6 ]]; then echo "skip nginx -t '$form' (this host has no IPv6)"; continue; fi
        BIND=$1 PORT_HTTPS=18443 PORT_PANEL=18090 PORT_TERMINAL=18091 CERT=$T/c.pem KEY=$T/k.pem IPV6=$2 SUBNET=${3:-} nv_render_panel_site \
            | sed -e '/nimvor-dbtools.d/d' -e '/nimvor-streams.d/d' > "$T/site.conf"
        printf 'pid %s/nginx.pid;\nerror_log %s/e.log;\nevents {}\nhttp {\n access_log off;\n client_body_temp_path %s/b; proxy_temp_path %s/p; fastcgi_temp_path %s/f; uwsgi_temp_path %s/u; scgi_temp_path %s/s;\n include %s/site.conf;\n}\n' "$T" "$T" "$T" "$T" "$T" "$T" "$T" "$T" > "$T/nginx.conf"
        if out=$(nginx -t -c "$T/nginx.conf" 2>&1); then echo "ok   nginx -t accepts '$form'"; else echo "FAIL nginx -t rejects '$form': $out"; fail=1; fi
    done
else
    echo "skip nginx -t (nginx or openssl is not installed)"
fi

# --- the options of install.sh
I="$ROOT/installer/install.sh"
out=$("$I" --list-install-profiles 2>&1) || { echo "FAIL --list-install-profiles"; fail=1; }
has "--list-install-profiles lists them all" "$out" 'desktop-dev.*\n?'
for p in desktop-dev local-server lan-server public-server custom; do has "listed: $p" "$out" "^  $p "; done
out=$("$I" --install-profile=bogus 2>&1 || true)
has "a made-up profile is refused" "$out" 'must be desktop-dev'
out=$("$I" --agent-only --install-profile=lan-server 2>&1 || true)
has "--agent-only has no profile" "$out" 'installs no panel'

# --- the prompt, through a pseudo-terminal (needs root: install.sh checks it, and util-linux "script")
if [[ $EUID -eq 0 ]] && command -v script >/dev/null; then
    prompt() { # $1 what is typed, $2 route output, $3 addr output
        fakeip "$2" "$3"
        printf '%s\n' "$1" | NV_IP="$T/bin/ip" timeout 60 script -qec "$I --dry-run" /dev/null 2>&1 | sed 's/\x1b\[[0-9;]*m//g' || true
    }
    PUB_R='1.1.1.1 via 203.0.113.1 dev eth0 src 203.0.113.9 uid 0'
    PRIV_R='1.1.1.1 via 192.168.1.1 dev enp2s0 src 192.168.1.100 uid 0'
    out=$(prompt '' "$PUB_R" "$ADDRS_PUB")
    has "a public address: public-server is suggested" "$out" 'Suggested for this computer: public-server'
    has "…but Enter does not select it" "$out" 'no installation profile chosen: the defaults of earlier releases are kept'
    hasnot "…and no profile was applied" "$out" '==> Installation profile:'
    out=$(prompt 'public-server' "$PUB_R" "$ADDRS_PUB")
    has "public-server only when typed" "$out" '==> Installation profile: public-server'
    out=$(prompt '' "$PRIV_R" "$ADDRS_PRIV")
    has "private addresses: local-server is suggested" "$out" 'Suggested for this computer: local-server'
    has "…and Enter takes it" "$out" '==> Installation profile: local-server'
    has "…which keeps the panel on this computer" "$out" 'the panel will answer on this computer only'
    out=$(prompt 'nonsense' "$PRIV_R" "$ADDRS_PRIV")
    has "a made-up name is refused" "$out" 'is not a profile'
    # No terminal and no choice: nothing is applied.
    fakeip "$PUB_R" "$ADDRS_PUB"
    out=$(NV_IP="$T/bin/ip" "$I" --dry-run --yes 2>&1 </dev/null | sed 's/\x1b\[[0-9;]*m//g' || true)
    has "--yes without a profile: earlier defaults, suggestion named" "$out" 'no installation profile chosen: the defaults of earlier releases are kept. Suggested for this computer: public-server'
    hasnot "--yes without a profile: nothing selected" "$out" '==> Installation profile:'
else
    echo "skip the prompt tests (needs root and util-linux script)"
fi

if (( fail )); then echo "profile checks FAILED"; exit 1; fi
echo "Profile checks passed."
