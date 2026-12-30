#!/usr/bin/env bash
#
# Validation of a preview operating system on a real virtual machine (run as
# root, on a server NimVor was installed on with --profile=full):
#   preview-validation.sh data          create a website, database, certificate, mailbox,
#                                       containers and backups through the installed panel
#   preview-validation.sh check LABEL   check that all of it works (after an update, a reboot)
#   preview-validation.sh restore       damage the data, restore the backups, verify
# Every item is recorded as PASS or FAIL in /root/preview-report.tsv; a failure does not
# stop the run, so one report shows everything.

set -uo pipefail
export NIMVOR_TESTING=1
P=http://127.0.0.1:8090
REPORT=/root/preview-report.tsv
STATE=/root/preview-state
PASSWORD="preview-Check-4521"
DOMAIN=shop.preview.test
MAILDOMAIN=mail.preview.test
MAILPASS="Preview-Mailbox-4521"
J=$(mktemp -d)
CLI=(runuser -u nimvor -- env NIMVOR_CONFIG=/etc/nimvor/panel.php php /opt/nimvor/panel/bin/nimvor)
mkdir -p "$STATE"

record() { printf '%s\t%s\t%s\n' "$1" "$2" "$3" >> "$REPORT"; echo "$1  [$2] $3"; }
no_failed_units() {
    local u failed
    failed=$(systemctl --failed --no-legend --plain | awk '{print $1}')
    for u in $failed; do echo "== $u"; journalctl -u "$u" --no-pager -n 12 -o cat; done
    # Debian 13 also runs freshclam once at boot, which can hold the daemon's log.
    [[ $failed == *freshclam* ]] && journalctl -u clamav-freshclam-once.service --no-pager -n 12 -o short-precise
    [[ -z $failed ]]
}
# What the server says when something fails.
diagnose() {
    case $1 in
    containers|backup)
        grep -o 'class="alert[^>]*>.\{0,300\}' "$J/page" | head -3
        docker ps -a 2>&1 | head; docker volume ls 2>&1; journalctl -u nimvor-agent -o cat --no-pager | grep '"kind":"volume' | tail -3
        journalctl -u nimvor-agent --no-pager -n 30 -o cat 2>&1 | grep -iv '"level":"DEBUG"' | tail -20 ;;
    email) ss -ltnp | grep -E ':(25|587|993) '; journalctl -u dovecot -u postfix@- --no-pager -n 15 -o cat ;;
    *) ;;
    esac
}
# check AREA "description" command...
check() {
    local area=$1 what=$2; shift 2
    if "$@" >"$J/check.log" 2>&1; then record PASS "$area" "$what"; else record FAIL "$area" "$what"; tail -40 "$J/check.log"; diagnose "$area"; fi
}
waitfor() { local t=$1; shift; for _ in $(seq 1 "$t"); do "$@" >/dev/null 2>&1 && return 0; sleep 1; done; "$@"; }

token() { grep -o 'name="_token" value="[^"]*"' "$1" | head -1 | sed 's/.*value="//;s/"$//'; }
get() { curl --noproxy '*' -sS -b "$J/c" -c "$J/c" -o "$J/page" -w '%{http_code}' "$P$1"; }
# post PAGE_WITH_FORM PATH field=value... (prints the redirect target)
post() {
    local from=$1 path=$2; shift 2
    get "$from" >/dev/null
    local args=(--data-urlencode "_token=$(token "$J/page")") kv
    for kv in "$@"; do args+=(--data-urlencode "$kv"); done
    curl --noproxy '*' -sS -b "$J/c" -c "$J/c" -o "$J/post" -w '%{redirect_url}' "${args[@]}" "$P$path"
}
signin() {
    rm -f "$J/c"
    printf '%s\n' "$PASSWORD" | "${CLI[@]}" user:password admin >/dev/null
    [[ $(post /login /login username=admin "password=$PASSWORD") == */ ]] || return 1
    get /setup >/dev/null; [[ $(get /) == 200 ]]
}
db() { php -r '$d = new PDO("sqlite:/var/lib/nimvor/nimvor.sqlite"); echo (string) $d->query($argv[1])->fetchColumn();' "$1"; }

webip() { hostname -I | awk '{print $1}'; }
site_http() { curl --noproxy '*' -fsS -m 10 -H "Host: $DOMAIN" "http://$(webip)/index.php" | grep -q '^preview-ok-'; }
site_https() { curl --noproxy '*' -kfsS -m 10 --resolve "$DOMAIN:443:$(webip)" "https://$DOMAIN/index.php" | grep -q '^preview-ok-'; }
db_row() { [[ $(mysql -N -e "SELECT v FROM \`$(cat "$STATE/db")\`.t") == before-backup ]]; }
mail_send() {
    python3 - "$MAILDOMAIN" "$1" <<'PY'
import smtplib, sys
from email.message import EmailMessage
m = EmailMessage(); m['From'] = 'ci@example.org'; m['To'] = 'info@' + sys.argv[1]; m['Subject'] = sys.argv[2]
m.set_content('preview validation')
with smtplib.SMTP('127.0.0.1', 25, timeout=30) as s: s.send_message(m)
PY
}
mail_has() {
    python3 - "$MAILDOMAIN" "$MAILPASS" "$1" <<'PY'
import imaplib, ssl, sys
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
m = imaplib.IMAP4_SSL('127.0.0.1', 993, ssl_context=ctx, timeout=30)
m.login('info@' + sys.argv[1], sys.argv[2]); m.select('INBOX')
ok, data = m.search(None, 'SUBJECT', '"%s"' % sys.argv[3])
sys.exit(0 if data[0] else 1)
PY
}
mail_roundtrip() { mail_send "$1" && waitfor 90 mail_has "$1"; }
vault_container() { docker ps --filter label=com.docker.compose.project=vault --format '{{.Names}}' | head -1; }
vault_up() { curl --noproxy '*' -fsS -m 10 http://127.0.0.1:20800/alive; }
vault_marker() { [[ $(docker exec "$(vault_container)" cat /data/nimvor-marker) == before-backup ]]; }
podman_up() { curl --noproxy '*' -fsS -m 10 http://127.0.0.1:20801/; }

active() { systemctl is-active --quiet "$1"; }
# Long work runs as a job in the agent, which logs how each one ended.
job_done() { journalctl -u nimvor-agent -o cat --no-pager | grep -q "\"msg\":\"job finished\".*\"kind\":\"$1\".*\"status\":\"succeeded\""; }
restored() { journalctl -u nimvor-agent -o cat --no-pager | grep -q "\"target\":\"volume:$1\",\"status\":\"succeeded\""; }
runtime_installed() {
    journalctl -u nimvor-agent -o cat --no-pager | grep -q "\"target\":\"container_runtime:$1\",\"status\":\"succeeded\"" && "$1" info
}

cmd_data() {
    local site dbname domain_id
    check panel "sign in to the installed panel" signin

    post /websites/new /websites/new "domain=$DOMAIN" kind=php "php_version=8.4" aliases= redirects= client_max_body_mb=64 >/dev/null
    site=$(db "SELECT id FROM websites WHERE domain = '$DOMAIN'")
    echo "$site" > "$STATE/site"
    check web "create a PHP website" test -n "$site"
    waitfor 30 test -d "/home/nimvor/$DOMAIN/public_html"
    echo '<?php echo "preview-ok-" . PHP_VERSION;' > "/home/nimvor/$DOMAIN/public_html/index.php"
    chown --reference="/home/nimvor/$DOMAIN/public_html" "/home/nimvor/$DOMAIN/public_html/index.php"
    check web "serve it over HTTP with Nginx and PHP-FPM 8.4" waitfor 30 site_http

    post /databases /databases name=shopdb "website_id=$site" create_user=1 >/dev/null
    dbname=$(mysql -N -e 'SHOW DATABASES' | grep -E '(^|_)shopdb$' | head -1)
    echo "$dbname" > "$STATE/db"
    check database "create a MariaDB database through the panel" test -n "$dbname"
    check database "write and read a row" sh -c "mysql -e \"CREATE TABLE \\\`$dbname\\\`.t (v VARCHAR(20)); INSERT INTO \\\`$dbname\\\`.t VALUES ('before-backup')\""

    openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=$DOMAIN" -addext "subjectAltName=DNS:$DOMAIN" -keyout "$J/key.pem" -out "$J/cert.pem" 2>/dev/null
    post "/sites/$site/ssl" "/sites/$site/ssl/custom" "certificate=$(cat "$J/cert.pem")" "private_key=$(cat "$J/key.pem")" chain= >/dev/null
    check ssl "install an uploaded (self-signed) certificate, HTTPS served" waitfor 30 site_https

    post /mail /mail/domains "domain=$MAILDOMAIN" >/dev/null
    domain_id=$(db "SELECT id FROM mail_domains WHERE domain = '$MAILDOMAIN'")
    check email "add a mail domain" test -n "$domain_id"
    post "/mail/domains/$domain_id" "/mail/domains/$domain_id/mailboxes" local=info "password=$MAILPASS" quota_mb=100 >/dev/null
    check email "create a mailbox; deliver over SMTP and read over IMAP" mail_roundtrip first-message

    post /containers /containers/runtime/install engine=docker >/dev/null
    check containers "install Docker with Compose from the panel" waitfor 900 runtime_installed docker
    local to
    to=$(post /containers/templates/vaultwarden /containers/templates/vaultwarden name=vault f_WEB_PORT=20800 f_DOMAIN=http://localhost f_SIGNUPS_ALLOWED=true f_ADMIN_TOKEN=previewAdminToken4521)
    get "${to#"$P"}" >/dev/null # the panel's message, printed if the deployment fails
    check containers "deploy a catalog application (Vaultwarden, Compose)" waitfor 600 vault_up
    check containers "write into the application's volume" sh -c "docker exec '$(vault_container)' sh -c 'echo before-backup > /data/nimvor-marker'"
    # An administrator's application is backed up volume by volume (Containers → Volumes).
    local app volume
    app=$(db "SELECT id FROM compose_apps WHERE name = 'vault'")
    echo "$app" > "$STATE/app"
    volume=$(docker volume ls -q --filter label=com.docker.compose.project=vault | head -1)
    echo "$volume" > "$STATE/volume"
    post "/containers/compose/$app" "/containers/compose/$app/stop" >/dev/null
    post /containers/volumes /containers/volumes/backup runtime=docker "name=$volume" >/dev/null
    check backup "back up the container application's volume" waitfor 300 job_done volume.backup
    find /var/lib/nimvor-containers/backups -type f -name '*.tar.gz' -printf '%f\n' | head -1 > "$STATE/appfile"
    post "/containers/compose/$app" "/containers/compose/$app/start" >/dev/null
    check containers "stop and start the application from the panel" waitfor 180 vault_up

    post /containers /containers/runtime/install engine=podman >/dev/null
    check containers "install Podman from the panel" waitfor 900 runtime_installed podman
    post /containers/create /containers/create runtime=podman name=web image=docker.io/library/nginx:1.27-alpine ports=20801:80 restart=always >/dev/null
    check containers "run a single container with Podman" waitfor 600 podman_up

    post "/sites/$site/backups" "/sites/$site/backups" files=1 databases=1 encrypt=1 keep_local=1 label=preview >/dev/null
    check backup "encrypted website backup (files and database)" waitfor 180 sh -c "curl --noproxy '*' -sS -b '$J/c' '$P/sites/$site/backups' | grep -q '/sites/$site/backups/[0-9]*/restore'"
}

cmd_check() {
    local label=$1 s
    check "$label" "panel health and agent" sh -c "curl --noproxy '*' -fsS $P/healthz"
    check "$label" "agent answers the panel" "${CLI[@]}" agent:check
    check "$label" "sign in" signin
    check "$label" "dashboard shows the Debian preview warning" sh -c "curl --noproxy '*' -sS -b '$J/c' $P/ | grep -q 'is a preview system for NimVor'"
    for s in nginx mariadb php8.4-fpm redis-server memcached postfix dovecot named nimvor-ftpd fail2ban nimvor-agent nimvor-panel; do
        check "$label" "service $s is running" waitfor 60 active "$s"
    done
    check "$label" "firewall is on" sh -c "ufw status | grep -q '^Status: active'"
    check "$label" "Redis answers" sh -c "redis-cli ping | grep -q PONG || redis-cli ping 2>&1 | grep -q NOAUTH"
    check "$label" "website over HTTP" waitfor 30 site_http
    check "$label" "website over HTTPS" waitfor 30 site_https
    check "$label" "database row" db_row
    check "$label" "old mail still readable over IMAP" waitfor 30 mail_has first-message
    check "$label" "new mail delivered" mail_roundtrip "after-$label"
    check "$label" "Vaultwarden (Docker Compose) is serving" waitfor 180 vault_up
    check "$label" "its volume data is there" vault_marker
    check "$label" "Podman container is serving" waitfor 120 podman_up
    # Debian's timer runs it twice an hour, so run it now rather than leave the next check to chance.
    check "$label" "Debian's Roundcube cleanup does not fail" systemctl start roundcube-gc.service
    check "$label" "no failed systemd units" no_failed_units
}

cmd_restore() {
    local site app backup
    site=$(cat "$STATE/site"); app=$(cat "$STATE/app")
    signin
    backup=$(curl --noproxy '*' -sS -b "$J/c" "$P/sites/$site/backups" | grep -o "/sites/$site/backups/[0-9]*/restore" | head -1 | sed 's#.*/backups/##;s#/restore##')
    rm -f "/home/nimvor/$DOMAIN/public_html/index.php"
    mysql -e "UPDATE \`$(cat "$STATE/db")\`.t SET v = 'damaged'"
    post "/sites/$site/backups" "/sites/$site/backups/$backup/restore" restore_files=1 "restore_databases[]=$(cat "$STATE/db")" "confirm_domain=$DOMAIN" >/dev/null
    check backup "restore the website's files (backup made before the update)" waitfor 180 site_http
    check backup "restore its database" waitfor 90 db_row
    docker exec "$(vault_container)" sh -c 'echo damaged > /data/nimvor-marker'
    local file volume image
    file=$(cat "$STATE/appfile"); volume=$(cat "$STATE/volume")
    image=$(docker inspect -f '{{.Config.Image}}' "$(vault_container)")
    post "/containers/compose/$app" "/containers/compose/$app/stop" >/dev/null
    post /containers/volumes /containers/volumes/restore runtime=docker "file=$file" "volume=$volume" overwrite=1 >/dev/null
    check backup "restore into the application's own volume" waitfor 90 job_done volume.restore
    post /containers/volumes /containers/volumes/restore runtime=docker "file=$file" volume=vault-restored >/dev/null
    # Wait for the job: "docker run -v" on a volume that does not exist yet would create it under the restore.
    waitfor 120 restored vault-restored || true
    check backup "restore into a new volume and read the data back" waitfor 180 sh -c "[ \"\$(docker run --rm -v vault-restored:/d:ro --entrypoint cat '$image' /d/nimvor-marker)\" = before-backup ]"
    post "/containers/compose/$app" "/containers/compose/$app/start" >/dev/null
    check backup "the application starts again after the restore" waitfor 180 vault_up
}

case ${1:-} in
data) cmd_data ;;
check) cmd_check "${2:?label}" ;;
restore) cmd_restore ;;
*) sed -n '3,12p' "$0"; exit 2 ;;
esac
