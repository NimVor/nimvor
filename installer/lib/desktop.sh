# NimVor: is this computer a desktop or laptop, and what is its local address?
# Sourced by install.sh, upgrade.sh and the "nimvor" command; read-only: it
# changes nothing on the machine.

# nv_detect_desktop sets NV_DESKTOP=1 when somebody signs in to this
# computer on a screen (a display manager is installed and runs or is the
# boot default), else 0, and NV_DESKTOP_WHY to the evidence. A server that
# has a desktop installed but boots to the text console is a server.
nv_detect_desktop() {
    NV_DESKTOP=0
    NV_DESKTOP_WHY=""
    local dm="" t u target
    t=$(readlink -f /etc/systemd/system/display-manager.service 2>/dev/null || true)
    case ${t##*/} in gdm.service|gdm3.service|lightdm.service|sddm.service|lxdm.service|xdm.service) dm=${t##*/} ;; esac
    if [[ -z $dm ]]; then
        for u in gdm3 gdm lightdm sddm; do
            if [[ -e /usr/lib/systemd/system/$u.service || -e /lib/systemd/system/$u.service ]]; then dm=$u.service; break; fi
        done
    fi
    [[ -n $dm ]] || return 0
    target=$(systemctl get-default 2>/dev/null || true)
    if systemctl is-active --quiet "$dm" 2>/dev/null; then
        NV_DESKTOP=1; NV_DESKTOP_WHY="$dm is running"
    elif [[ $target == graphical.target ]]; then
        NV_DESKTOP=1; NV_DESKTOP_WHY="$dm is installed and the computer boots to the graphical target"
    fi
    return 0
}

# nv_site_port FILE prints the HTTPS port the panel's Nginx site listens on, whatever the way it listens ("listen 8443 ssl;",
# "listen [::]:8443 ssl;", "listen 127.0.0.1:8443 ssl;", "listen [::1]:8443 ssl;"), or nothing.
nv_site_port() {
    sed -nE 's/^[[:space:]]*listen[[:space:]]+((127\.0\.0\.1|\[::1\]|\[::\]):)?([0-9]+)[[:space:]]+ssl.*/\3/p' "$1" 2>/dev/null | head -1
}

# nv_site_local_only FILE succeeds when every HTTPS listen line of the site is on the loopback address.
nv_site_local_only() {
    [[ -r $1 ]] || return 1
    grep -qE '^[[:space:]]*listen[[:space:]]+(127\.0\.0\.1|\[::1\]):[0-9]+[[:space:]]+ssl' "$1" || return 1
    ! grep -E '^[[:space:]]*listen[[:space:]]' "$1" | grep -E '[[:space:]]ssl' | grep -qvE 'listen[[:space:]]+(127\.0\.0\.1|\[::1\]):'
}

# nv_lan_ips prints the computer's local IPv4 addresses, best first: the
# address of the route to the outside (the interface in use), then the
# private (RFC 1918) addresses of physical interfaces, then the others.
# Virtual interfaces (Docker, bridges, VMs, tunnels, VPNs) and link-local
# addresses are left out. Nothing is printed when there is no address.
nv_lan_ips() {
    local ip_bin=${NV_IP:-ip} line ifc addr seen=" " via
    local -a first=() private=() other=()
    via=$("$ip_bin" -4 route get 1.1.1.1 2>/dev/null | awk '{for (i=1;i<NF;i++) if ($i=="src") {print $(i+1); exit}}' || true)
    while read -r line; do
        ifc=$(awk '{print $2}' <<<"$line")
        addr=$(awk '{print $4}' <<<"$line"); addr=${addr%%/*}
        [[ $addr =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]] || continue
        case $ifc in lo|docker*|br-*|veth*|virbr*|vmnet*|vboxnet*|tun*|tap*|wg*|tailscale*|zt*|lxc*|lxd*|podman*|cni*|flannel*|cali*|kube*|dummy*) continue ;; esac
        [[ $addr == 127.* || $addr == 169.254.* ]] && continue
        [[ $seen == *" $addr "* ]] && continue
        seen+="$addr "
        if [[ $addr == "$via" ]]; then first+=("$addr")
        elif [[ $addr =~ ^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.) ]]; then private+=("$addr")
        else other+=("$addr"); fi
    done < <("$ip_bin" -4 -o addr show scope global 2>/dev/null || true)
    printf '%s\n' "${first[@]}" "${private[@]}" "${other[@]}" | sed '/^$/d'
}

# nv_lan_ip prints the one address to show people: the first of nv_lan_ips.
nv_lan_ip() { nv_lan_ips | head -1; }

# nv_panel_url SCHEME PORT prints the panel's address on this computer:
# SCHEME://LOCAL-IP:PORT/, or with no network SCHEME://127.0.0.1:PORT/.
nv_panel_url() {
    local scheme=$1 port=$2 ip
    ip=$(nv_lan_ip)
    printf '%s://%s:%s/\n' "$scheme" "${ip:-127.0.0.1}" "$port"
}

# nv_repair_desktop undoes what an earlier NimVor release applied to a
# desktop and the graphical session cannot live with: the process cap for
# every account (UID 1000 and up) of "Shell Fork Bomb Protection", which a
# desktop session (the shell, the browser, the sound and file services)
# exceeds, so signing in fails. The file is kept as .disabled-by-nimvor; the
# change takes effect at the next sign-in. Prints what it did; returns 0 when
# there was nothing to do.
nv_repair_desktop() {
    local f=${NV_FORKBOMB_FILE:-/etc/security/limits.d/90-nimvor-forkbomb.conf}
    [[ ${NV_DESKTOP:-0} -eq 1 && -f $f ]] || return 0
    grep -q '^# Managed by NimVor' "$f" 2>/dev/null || return 0
    mv -f "$f" "$f.disabled-by-nimvor" 2>/dev/null || return 0
    printf '%s\n' "Removed NimVor's process cap for accounts ($f): a graphical session needs more processes than it allows. Kept as $f.disabled-by-nimvor; sign out and in (or reboot) for it to take effect."
}
