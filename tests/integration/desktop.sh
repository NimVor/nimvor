#!/usr/bin/env bash
# installer/lib/desktop.sh: the local address and the desktop detection, with
# a fake "ip" and "systemctl" (nothing on the machine is read or changed).
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
T=$(mktemp -d); trap 'mv "$T" "$T.done" 2>/dev/null || true' EXIT
mkdir -p "$T/bin"
fail=0
check() { if [[ $2 == "$3" ]]; then echo "ok   $1"; else echo "FAIL $1: got '$2', want '$3'"; fail=1; fi; }

fakeip() { # $1 route output, $2 addr output
    cat >"$T/bin/ip" <<EOF
#!/usr/bin/env bash
if [[ \$* == *"route get"* ]]; then printf '%s\n' '$1'; else printf '%s\n' '$2'; fi
EOF
    chmod +x "$T/bin/ip"
}
# shellcheck source=../../installer/lib/desktop.sh
source "$ROOT/installer/lib/desktop.sh"
export NV_IP="$T/bin/ip"

ADDRS=$'2: wlp3s0    inet 192.168.1.100/24 brd 192.168.1.255 scope global dynamic wlp3s0\n3: docker0    inet 172.17.0.1/16 scope global docker0\n4: enp2s0    inet 10.0.0.7/24 scope global enp2s0\n5: virbr0    inet 192.168.122.1/24 scope global virbr0\n6: tun0    inet 10.8.0.2/24 scope global tun0\n7: wwan0    inet 100.64.3.4/10 scope global wwan0'
fakeip '1.1.1.1 via 192.168.1.1 dev wlp3s0 src 192.168.1.100 uid 0' "$ADDRS"
check "the interface in use comes first" "$(nv_lan_ip)" "192.168.1.100"
check "virtual interfaces are left out" "$(nv_lan_ips | tr '\n' ' ')" "192.168.1.100 10.0.0.7 100.64.3.4 "
check "the url uses the address" "$(nv_panel_url https 8443)" "https://192.168.1.100:8443/"

# The address changes (DHCP): the next call shows the new one.
fakeip '1.1.1.1 via 192.168.1.1 dev wlp3s0 src 192.168.1.57 uid 0' "${ADDRS//192.168.1.100/192.168.1.57}"
check "a new DHCP address is picked up" "$(nv_lan_ip)" "192.168.1.57"

# No default route (cable unplugged): a private address is still shown.
fakeip '' $'4: enp2s0    inet 10.0.0.7/24 scope global enp2s0'
check "no route, one private address" "$(nv_lan_ip)" "10.0.0.7"

# No network at all: loopback.
fakeip '' ''
check "no network" "$(nv_lan_ip)" ""
check "no network url" "$(nv_panel_url https 8443)" "https://127.0.0.1:8443/"

# Only virtual interfaces: loopback too.
fakeip '' $'3: docker0    inet 172.17.0.1/16 scope global docker0'
check "only docker" "$(nv_lan_ip)" ""

# Desktop detection.
cat >"$T/bin/systemctl" <<'EOF'
#!/usr/bin/env bash
case $1 in
    get-default) echo "${FAKE_TARGET:-multi-user.target}" ;;
    is-active) [[ ${FAKE_DM_ACTIVE:-no} == yes ]] ;;
esac
EOF
chmod +x "$T/bin/systemctl"
PATH="$T/bin:$PATH"
# (no display manager installed in this test machine's fake root: read-only check of the logic via the unit files)
if [[ -e /usr/lib/systemd/system/gdm3.service || -e /lib/systemd/system/gdm3.service || -e /usr/lib/systemd/system/gdm.service || -e /usr/lib/systemd/system/lightdm.service || -e /usr/lib/systemd/system/sddm.service || -e /etc/systemd/system/display-manager.service ]]; then
    FAKE_TARGET=graphical.target nv_detect_desktop; check "a display manager and the graphical target" "$NV_DESKTOP" "1"
    FAKE_TARGET=multi-user.target FAKE_DM_ACTIVE=no nv_detect_desktop; check "a display manager that is off at the text console" "$NV_DESKTOP" "0"
else
    FAKE_TARGET=graphical.target nv_detect_desktop; check "no display manager: a server" "$NV_DESKTOP" "0"
fi
# Repair of an earlier NimVor's process cap on a desktop.
NV_FORKBOMB_FILE="$T/forkbomb.conf"
printf '# Managed by NimVor: Shell Fork Bomb Protection.\n1000: hard nproc 300\n' >"$NV_FORKBOMB_FILE"
NV_DESKTOP=0; check "a server keeps its cap" "$(nv_repair_desktop)" ""; [[ -f $NV_FORKBOMB_FILE ]] || { echo "FAIL cap removed on a server"; fail=1; }
NV_DESKTOP=1; out=$(nv_repair_desktop); [[ $out == *"Removed NimVor's process cap"* && ! -f $NV_FORKBOMB_FILE && -f $NV_FORKBOMB_FILE.disabled-by-nimvor ]] && echo "ok   the cap is set aside on a desktop" || { echo "FAIL repair: $out"; fail=1; }
printf '# written by the administrator\n* hard nproc 5000\n' >"$NV_FORKBOMB_FILE"
check "a file that is not NimVor's stays" "$(nv_repair_desktop)" ""

# "nimvor url" follows the address: the CLI with a fake prefix, site file and ip.
mkdir -p "$T/prefix/panel/bin"; : >"$T/prefix/panel/bin/nimvor"
printf 'server {\n    listen 8443 ssl;\n}\n' >"$T/site.conf"
fakeip '1.1.1.1 via 192.168.1.1 dev wlp3s0 src 192.168.1.57 uid 0' "${ADDRS//192.168.1.100/192.168.1.57}"
url() { NIMVOR_PREFIX="$T/prefix" NIMVOR_LIB="$ROOT/installer/lib/desktop.sh" NIMVOR_PANEL_SITE="$T/site.conf" NV_IP="$T/bin/ip" bash "$ROOT/installer/config/nimvor-cli" url 2>&1; }
check "nimvor url" "$(url | head -1)" "https://192.168.1.57:8443/"
fakeip '' ''
check "nimvor url without a network" "$(url | head -1 | cut -d' ' -f1)" "https://127.0.0.1:8443/"
exit $fail
