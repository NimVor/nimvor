# NimVor: installation profiles and the panel's Nginx site, as the installer writes it.
# Sourced by install.sh (and by tests/integration/profiles.sh); it only prints and computes: it changes nothing on
# the machine. Needs lib/desktop.sh (nv_lan_ips, NV_DESKTOP).

NV_PROFILES=(desktop-dev local-server lan-server public-server custom)

# nv_profile_valid NAME
nv_profile_valid() { local p; for p in "${NV_PROFILES[@]}"; do [[ $1 == "$p" ]] && return 0; done; return 1; }

# nv_profile_title NAME / nv_profile_text NAME: what a profile is, in words.
nv_profile_title() {
    case $1 in
        desktop-dev)   echo "Desktop / laptop developer" ;;
        local-server)  echo "Local development server" ;;
        lan-server)    echo "LAN server" ;;
        public-server) echo "VPS / dedicated public server" ;;
        custom)        echo "Custom" ;;
    esac
}
nv_profile_text() {
    case $1 in
        desktop-dev)   echo "For the computer you work on. No hosting profile, no change to the system, panel reachable from this computer only (https://localhost). Add the local network later under Server → Network access." ;;
        local-server)  echo "For a development machine or virtual machine. The web stack (Nginx, PHP, MariaDB) without mail or DNS; panel reachable from this machine only until you choose otherwise." ;;
        lan-server)    echo "For a server on your own network. Hosting profile as on any server; panel over HTTPS for this machine and the local network only (Nginx guard and a firewall rule for that network)." ;;
        public-server) echo "For a VPS or dedicated server on the internet. Hosting profile as on any server; the panel stays on 127.0.0.1 (SSH tunnel) unless you add --public-https." ;;
        custom)        echo "Nothing is preset: only the options you give are used." ;;
    esac
}

# nv_profile_list prints every profile and what it does.
nv_profile_list() {
    local p
    for p in "${NV_PROFILES[@]}"; do
        printf '  %-14s %s\n                 %s\n' "$p" "$(nv_profile_title "$p")" "$(nv_profile_text "$p")"
    done
}

# nv_is_private_ip ADDR: RFC 1918 or the shared carrier-NAT range (100.64.0.0/10): not reachable from the internet.
nv_is_private_ip() {
    [[ $1 =~ ^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.) ]]
}

# nv_net_of ADDR PREFIX prints the network address in CIDR form (192.168.1.57 24 → 192.168.1.0/24).
nv_net_of() {
    local a=$1 p=$2 o1 o2 o3 o4 n mask
    [[ $p =~ ^[0-9]+$ ]] && (( p >= 8 && p <= 32 )) || return 1
    IFS=. read -r o1 o2 o3 o4 <<<"$a"
    [[ $o1$o2$o3$o4 =~ ^[0-9]+$ ]] || return 1
    n=$(( (o1 << 24) | (o2 << 16) | (o3 << 8) | o4 ))
    mask=$(( (0xFFFFFFFF << (32 - p)) & 0xFFFFFFFF ))
    n=$(( n & mask ))
    printf '%d.%d.%d.%d/%d\n' $(( (n >> 24) & 255 )) $(( (n >> 16) & 255 )) $(( (n >> 8) & 255 )) $(( n & 255 )) "$p"
}

# nv_lan_subnet prints the private network of the address in use (the first of nv_lan_ips), or nothing.
nv_lan_subnet() {
    local ip_bin=${NV_IP:-ip} addr line a pfx
    addr=$(nv_lan_ip)
    [[ -n $addr ]] && nv_is_private_ip "$addr" || return 0
    while read -r line; do
        a=$(awk '{print $4}' <<<"$line")
        [[ ${a%%/*} == "$addr" ]] || continue
        pfx=${a##*/}
        nv_net_of "$addr" "$pfx"
        return 0
    done < <("$ip_bin" -4 -o addr show scope global 2>/dev/null || true)
}

# nv_suggest_profile prints "NAME|reason": what the environment looks like, never a decision.
#   a desktop session               → desktop-dev
#   only private addresses (or none) → local-server
#   a public address                → public-server, which is only ever a suggestion: the installer never selects it by
#                                      itself (it must be typed or passed as --install-profile=public-server)
nv_suggest_profile() {
    local ip
    if [[ ${NV_DESKTOP:-0} -eq 1 ]]; then
        echo "desktop-dev|somebody signs in on this computer's screen (${NV_DESKTOP_WHY:-a desktop})"
        return 0
    fi
    for ip in $(nv_lan_ips); do
        if ! nv_is_private_ip "$ip"; then
            echo "public-server|this computer has a public address ($ip)"
            return 0
        fi
    done
    if [[ -n $(nv_lan_ips) ]]; then
        echo "local-server|this computer has only private addresses ($(nv_lan_ips | head -1))"
    else
        echo "local-server|this computer has no network address"
    fi
}

# nv_lan_guard_geo SUBNET / nv_lan_guard_if INDENT: the same text NimVor's own network mode writes, so that Server →
# Network access recognises and can change what the installer wrote.
nv_lan_guard_geo() {
    printf '# nimvor-netmode: lan %s\ngeo $nimvor_panel_lan {\n    default 0;\n    127.0.0.0/8 1;\n    ::1/128 1;\n    %s 1;\n}\n\n' "$1" "$1"
}
nv_lan_guard_if() {
    printf '%s# nimvor-netmode: only the LAN\n%sif ($nimvor_panel_lan = 0) { return 403; }\n' "$1" "$1"
}

# nv_render_panel_site: the panel's Nginx site, from the variables
#   BIND (all|localhost|lan), PORT_HTTPS, PORT_PANEL, PORT_TERMINAL, CERT, KEY, IPV6 (1|0), SUBNET (for lan)
# BIND=all is byte for byte what installers before profiles wrote.
nv_render_panel_site() {
    local listen6="" l1 l2 geo="" guard=""
    case ${BIND:-all} in
        localhost)
            l1="    listen 127.0.0.1:${PORT_HTTPS} ssl;"
            l2=""
            [[ ${IPV6:-0} -eq 1 ]] && l2="    listen [::1]:${PORT_HTTPS} ssl;"
            ;;
        lan|all)
            l1="    listen ${PORT_HTTPS} ssl;"
            [[ ${IPV6:-0} -eq 1 ]] && l2="    listen [::]:${PORT_HTTPS} ssl;" || l2=""
            if [[ $BIND == lan ]]; then
                [[ -n ${SUBNET:-} ]] || return 1
                geo=$(nv_lan_guard_geo "$SUBNET")$'\n'
                guard=$(nv_lan_guard_if "    ")
            fi
            ;;
        *) return 1 ;;
    esac
    # An empty second listen line stays an empty line, as before.
    printf '# Managed by NimVor (install.sh --public-https): the panel over HTTPS.\n'
    [[ -z $geo ]] || printf '%s\n\n' "${geo%$'\n'}"
    printf 'server {\n%s\n' "$l1"
    # Only "all" keeps the empty line earlier installers left where the IPv6 line is missing.
    if [[ -n $l2 || ${BIND:-all} == all ]]; then printf '%s\n' "$l2"; fi
    [[ -z $guard ]] || printf '%s\n' "$guard"
    cat <<NGINX
    server_name _;
    ssl_certificate     ${CERT};
    ssl_certificate_key ${KEY};
    ssl_protocols TLSv1.2 TLSv1.3;
    error_page 497 =301 https://\$http_host\$request_uri;
    client_max_body_size 256m;
    # Database tools (phpMyAdmin, Adminer), when an administrator installed them: NimVor's agent writes the
    # snippet. A glob, so this works with the folder empty or missing.
    include /etc/nginx/nimvor-dbtools.d/*.conf;
    # Radio streams (Icecast, SHOUTcast): the agent writes one location per stream, so players on this HTTPS address
    # can play them. A glob, so this works with the folder empty or missing.
    include /etc/nginx/nimvor-streams.d/*.conf;
    # Web terminal: WebSockets to the agent's loopback listener
    # (terminal_listen in agent.json).
    location = /terminal/ws {
        proxy_pass http://127.0.0.1:${PORT_TERMINAL};
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$http_host;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_buffering off;
        proxy_read_timeout 1h;
        proxy_send_timeout 1h;
    }
    location / {
        proxy_pass http://127.0.0.1:${PORT_PANEL};
        proxy_set_header Host \$http_host;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_read_timeout 300s;
    }
}
NGINX
}

# nv_site_bind FILE prints how an existing panel site listens: "localhost", "lan SUBNET" or "all". A reinstall keeps it:
# it must never widen (or narrow) who can reach the panel by rewriting the site with a default.
nv_site_bind() {
    local f=$1 sub
    [[ -s $f ]] || { echo all; return 0; }
    sub=$(sed -n 's/^# nimvor-netmode: lan \([^ ]*\)$/\1/p' "$f" | head -1)
    if [[ -n $sub ]]; then echo "lan $sub"; return 0; fi
    if grep -E '^[[:space:]]*listen[[:space:]]' "$f" | grep -vE 'listen[[:space:]]+(127\.0\.0\.1|\[::1\]):' | grep -q ssl; then echo all; return 0; fi
    if grep -qE '^[[:space:]]*listen[[:space:]]+(127\.0\.0\.1|\[::1\]):[0-9]+[[:space:]]+ssl' "$f"; then echo localhost; else echo all; fi
}

# nv_firewall_cmds BIND PORT SUBNET prints the firewall rule to add, as the words of a command, for ufw or firewalld
# (arg 4: ufw|firewalld); nothing for localhost.
nv_firewall_rule() {
    local bind=$1 port=$2 subnet=$3 fw=$4
    case $bind in
        localhost) return 0 ;;
        lan)
            case $fw in
                ufw) printf 'ufw allow from %s to any port %s proto tcp\n' "$subnet" "$port" ;;
                firewalld) printf 'firewall-cmd --permanent --add-rich-rule=rule family="ipv4" source address="%s" port port="%s" protocol="tcp" accept\n' "$subnet" "$port" ;;
            esac ;;
        *)
            case $fw in
                ufw) printf 'ufw allow %s/tcp\n' "$port" ;;
                firewalld) printf 'firewall-cmd --permanent --add-port=%s/tcp\n' "$port" ;;
            esac ;;
    esac
}
