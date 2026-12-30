# NimVor: overrides for two of Debian's own units, which otherwise fail on a server NimVor set up.
# Sourced by install.sh and upgrade.sh, on Debian only. Writing them before the packages are installed is harmless,
# so ClamAV or webmail added later from the panel is covered too.

# nv_debian_unit_overrides UNIT_DIR
nv_debian_unit_overrides() {
    local dir=$1
    # NimVor's webmail has its own Roundcube configuration. Debian's half-hourly cleanup reads the package's, which
    # then names no database, and fails; skip it until someone configures that one.
    install -d -m 0755 "$dir/roundcube-gc.service.d" "$dir/clamav-freshclam.service.d"
    cat > "$dir/roundcube-gc.service.d/nimvor.conf" <<'UNIT'
[Service]
ExecCondition=/bin/grep -q "dbtype='[a-z]" /etc/roundcube/debian-db.php
UNIT
    # At boot the updater and the one-off update start together, and the second cannot lock the log file.
    cat > "$dir/clamav-freshclam.service.d/nimvor.conf" <<'UNIT'
[Unit]
After=clamav-freshclam-once.service
UNIT
    chmod 0644 "$dir/roundcube-gc.service.d/nimvor.conf" "$dir/clamav-freshclam.service.d/nimvor.conf"
}
