#!/usr/bin/env bash
#
# Upgrade/rollback test: builds a fake installation of the previous version
# in a temp dir (systemctl and runuser are shims that run the real agent
# and a PHP panel server), then checks that
#   1. a failing migration rolls back to the old files and database,
#   2. a good upgrade migrates, restarts and passes health checks,
#   3. --rollback restores the previous version.

set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
T="$(mktemp -d)"
PORT="${UPGRADE_PORT:-18190}"
cleanup() { [[ -f $T/pids ]] && xargs -r kill 2>/dev/null <"$T/pids" || true; pkill -f "$T/" 2>/dev/null || true; rm -rf "$T"; }
trap cleanup EXIT
fail() { echo "FAIL: $*" >&2; tail -20 "$T/log" 2>/dev/null >&2 || true; exit 1; }
pass() { echo "  ok  $*"; }

export NIMVOR_TEST=1 NIMVOR_PREFIX="$T/opt/nimvor" NIMVOR_CONF_DIR="$T/etc/nimvor" NIMVOR_BIN="$T/bin/nimvor-agent" \
    NIMVOR_UNIT_DIR="$T/units" NIMVOR_LIB_DIR="$T/lib" NIMVOR_BACKUP_ROOT="$T/backups" NIMVOR_AGENT_SOCKET="$T/run/agent.sock" \
    NIMVOR_PANEL_USER="$(id -un)" NIMVOR_REBUILD=0
mkdir -p "$T"/{opt/nimvor,etc/nimvor,bin,units,backups,run,var,shims}

# Source trees: "old" and "new". By default "old" is this tree without its
# newest migration (labelled 0.4.0). With UPGRADE_FROM=<git ref>, "old" is
# that release's code, filled with realistic data (fixtures/populate.php)
# that must survive the upgrade (fixtures/verify.php).
copy_tree() { mkdir -p "$1"; (cd "$ROOT" && tar --exclude=.git --exclude=.dev --exclude=dist -cf - .) | tar -C "$1" -xf -; }
copy_tree "$T/new"
mkdir -p "$T/new/dist"
(cd "$ROOT/agent" && go build -o "$T/new/dist/nimvor-agent" ./cmd/nimvor-agent)
LAST=$(ls "$T/new/panel/database/migrations" | sort | tail -1)

if [[ -n ${UPGRADE_FROM:-} ]]; then
    mkdir -p "$T/old"
    git -C "$ROOT" archive "$UPGRADE_FROM" | tar -x -C "$T/old"
    (cd "$T/old/panel" && composer install --no-dev --no-interaction --no-progress -q)
    (cd "$T/old/agent" && go build -o "$T/bin/nimvor-agent" ./cmd/nimvor-agent)
    cp -a "$T/old/panel" "$T/opt/nimvor/panel"
    cp "$T/old/VERSION" "$T/opt/nimvor/panel/VERSION"
    OLDV=$(cat "$T/old/VERSION")
else
    cp -a "$T/new/panel" "$T/opt/nimvor/panel"
    rm "$T/opt/nimvor/panel/database/migrations/$LAST"
    echo "0.4.0" > "$T/opt/nimvor/panel/VERSION"
    cp "$T/new/dist/nimvor-agent" "$T/bin/nimvor-agent"
    OLDV=0.4.0
fi
(umask 077; openssl rand -hex 32 > "$T/etc/nimvor/agent.token"; openssl rand -base64 32 > "$T/etc/nimvor/panel.key")
cat > "$T/etc/nimvor/agent.json" <<JSON
{"socket_path":"$T/run/agent.sock","socket_group":"","token_file":"$T/etc/nimvor/agent.token","root_dir":"$ROOT/agent/tests/fixtures/ubuntu-host","metrics_interval":"1s"}
JSON
cat > "$T/etc/nimvor/panel.php" <<PHP
<?php return ['database'=>['path'=>'$T/var/nimvor.sqlite'],'log'=>['file'=>'$T/var/panel.log'],
'session'=>['path'=>'$T/var','secure_cookie'=>false],'agent'=>['socket'=>'$T/run/agent.sock','token_file'=>'$T/etc/nimvor/agent.token'],
'security'=>['key_file'=>'$T/etc/nimvor/panel.key']];
PHP
echo "ExecStart=/usr/bin/php -S 127.0.0.1:$PORT -t $T/opt/nimvor/panel/public $T/opt/nimvor/panel/public/router.php" > "$T/units/nimvor-panel.service"

# Shims: runuser drops "-u USER --"; systemctl runs the real processes.
cat > "$T/shims/runuser" <<'SH'
#!/usr/bin/env bash
while [[ $1 != -- ]]; do shift; done; shift; exec "$@"
SH
cat > "$T/shims/systemctl" <<SH
#!/usr/bin/env bash
T=$T
start() {
  case "\$1" in
    nimvor-agent.service) "\$NIMVOR_BIN" -config "\$T/etc/nimvor/agent.json" >>"\$T/agent.log" 2>&1 & echo \$! > "\$T/agent.pid"; echo \$! >> "\$T/pids" ;;
    nimvor-panel.service) NIMVOR_CONFIG=\$T/etc/nimvor/panel.php php -S 127.0.0.1:$PORT -t "\$T/opt/nimvor/panel/public" "\$T/opt/nimvor/panel/public/router.php" >>"\$T/php.log" 2>&1 & echo \$! > "\$T/panel.pid"; echo \$! >> "\$T/pids" ;;
  esac
}
stop() { case "\$1" in nimvor-agent.service) f=agent ;; nimvor-panel.service) f=panel ;; *) return 0 ;; esac; [[ -f \$T/\$f.pid ]] && kill "\$(cat \$T/\$f.pid)" 2>/dev/null; rm -f "\$T/\$f.pid"; sleep 0.3; }
cmd=\$1; shift
[[ \$cmd == is-active ]] && { [[ \$1 == --quiet ]] && shift; f=\${1%%.service}; f=\${f#nimvor-}; [[ -f \$T/\$f.pid ]] && kill -0 "\$(cat \$T/\$f.pid)" 2>/dev/null; exit; }
for u in "\$@"; do case \$cmd in stop) stop "\$u" ;; start) start "\$u" ;; restart) stop "\$u"; start "\$u" ;; esac; done
exit 0
SH
chmod +x "$T/shims/"*
export PATH="$T/shims:$PATH"

cli() { NIMVOR_CONFIG="$T/etc/nimvor/panel.php" php "$T/opt/nimvor/panel/bin/nimvor" "$@"; }
cli migrate >/dev/null
systemctl start nimvor-agent.service nimvor-panel.service
sleep 1
tables() { php -r '$p = new PDO("sqlite:" . $argv[1]); echo implode(",", $p->query("SELECT name FROM sqlite_master WHERE type=\"table\" ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));' "$T/var/nimvor.sqlite"; }
OLD_TABLES=$(tables)
echo "correct-horse-staple-42" | cli user:create keep keep@example.test >/dev/null
USERS=$(cli users:count)
if [[ -n ${UPGRADE_FROM:-} ]]; then
    NIMVOR_CONFIG="$T/etc/nimvor/panel.php" php "$ROOT/tests/integration/fixtures/populate.php" "$T/opt/nimvor/panel" "$T/state.json" >/dev/null || fail "fixture data"
    USERS=$(cli users:count)
    OLD_TABLES=$(tables)
fi
pass "old version $OLDV installed and running ($USERS users)"

# 1. A broken migration must roll everything back.
copy_tree "$T/broken"; cp "$T/new/dist/nimvor-agent" "$T/broken/dist/" 2>/dev/null || { mkdir -p "$T/broken/dist"; cp "$T/new/dist/nimvor-agent" "$T/broken/dist/"; }
echo '<?php return ["CREATE TABLE should_not_exist (x INTEGER)", "THIS IS NOT SQL"];' > "$T/broken/panel/database/migrations/9999_broken.php"
if "$T/broken/installer/upgrade.sh" --yes >"$T/log" 2>&1; then fail "a failing upgrade reported success"; fi
grep -q "NimVor $OLDV was restored" "$T/log" || fail "no rollback message"
[[ $(cat "$T/opt/nimvor/panel/VERSION") == "$OLDV" ]] || fail "old files not restored"
[[ $(tables) == "$OLD_TABLES" ]] || fail "database not restored: $(tables)"
[[ $(cli users:count) == "$USERS" ]] || fail "user data lost"
curl -fsS "http://127.0.0.1:$PORT/healthz" >/dev/null || fail "old panel not running after rollback"
pass "failed upgrade rolled back files and database, panel healthy"

# A server that once ran the earlier remote-fetch build has the fetched_files table without this release's migration
# recorded for it (the earlier build created it as 0070): make the old database look like that, so the upgrade below
# meets a table that already exists. It once stopped a real update at the database step.
php -r '$p = new PDO("sqlite:" . $argv[1]); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $m = require $argv[2];
    $has = (bool) $p->query("SELECT 1 FROM sqlite_master WHERE name = \"fetched_files\"")->fetchColumn();
    if (!$has) { $p->exec($m[0]); }
    $p->exec("DELETE FROM migrations WHERE name = \"0112_fetched_files\"");
    echo $p->query("SELECT COUNT(*) FROM sqlite_master WHERE name = \"fetched_files\"")->fetchColumn();' "$T/var/nimvor.sqlite" "$ROOT/panel/database/migrations/0112_fetched_files.php" | grep -qx 1 || fail "could not prepare the legacy fetched_files state"
pass "old database made to look like a server that once ran the earlier remote-fetch build (table present, migration not recorded)"
# 2. A good upgrade. It first asks the running agent for running jobs.
if "$T/new/installer/upgrade.sh" --yes --wait=soon >"$T/log" 2>&1; then fail "an invalid --wait was accepted"; fi
"$T/new/installer/upgrade.sh" --yes >"$T/log" 2>&1 || { cat "$T/log" >&2; fail "upgrade failed"; }
grep -q "no job is running" "$T/log" || { cat "$T/log"; fail "the upgrade did not check for running jobs"; }
grep -q "backup complete and verified" "$T/log" || { cat "$T/log"; fail "the upgrade backup was not verified"; }
[[ $(cat "$T/opt/nimvor/panel/VERSION") == $(cat "$ROOT/VERSION") ]] || fail "new version not installed"
if [[ -z ${UPGRADE_FROM:-} ]]; then
    # The newest migration is recorded as applied (it may only add a column, so no new table can be looked for).
    php -r '$p = new PDO("sqlite:" . $argv[1]); exit((int) $p->query("SELECT COUNT(*) FROM migrations WHERE name = " . $p->quote($argv[2]))->fetchColumn() === 1 ? 0 : 1);' "$T/var/nimvor.sqlite" "${LAST%.php}" || fail "new migration not applied"
fi
grep -q "up to date" <<<"$(cli migrate)" || fail "migrations pending after the upgrade"
php -r '$p = new PDO("sqlite:" . $argv[1]); exit((int) $p->query("SELECT COUNT(*) FROM migrations WHERE name = \"0112_fetched_files\"")->fetchColumn() === 1 && (int) $p->query("SELECT COUNT(*) FROM sqlite_master WHERE name = \"fetched_files\"")->fetchColumn() === 1 ? 0 : 1);' "$T/var/nimvor.sqlite" || fail "the fetched_files migration was not recorded over the existing table"
pass "the upgrade went over an existing fetched_files table"
[[ $(cli users:count) == "$USERS" ]] || fail "user data lost"
if [[ -n ${UPGRADE_FROM:-} ]]; then
    NIMVOR_CONFIG="$T/etc/nimvor/panel.php" php "$ROOT/tests/integration/fixtures/verify.php" "$T/opt/nimvor/panel" "$T/state.json" || fail "fixture data lost in the upgrade"
    TOKEN=$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["token"];' "$T/state.json")
    code=$(curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bearer $TOKEN" "http://127.0.0.1:$PORT/api/v1/me")
    [[ $code == 200 ]] || fail "the API token from $OLDV no longer works (HTTP $code)"
    curl -s -c "$T/cj" "http://127.0.0.1:$PORT/login" -o "$T/login.html"
    csrf=$(grep -o 'name="_token" value="[^"]*"' "$T/login.html" | head -1 | sed 's/.*value="//;s/"$//')
    loc=$(curl -s -b "$T/cj" -c "$T/cj" -o /dev/null -w '%{redirect_url}' --data-urlencode "_token=$csrf" -d username=fx-admin -d password=fixture-Admin-pass-2468 "http://127.0.0.1:$PORT/login")
    [[ $loc == */ ]] || fail "the administrator from $OLDV cannot sign in (redirect '$loc')"
    pass "users, websites, databases, backups, API token, encrypted secrets and audit history from $OLDV are intact"
fi
curl -fsS "http://127.0.0.1:$PORT/healthz" >/dev/null || fail "new panel not answering"
[[ $(ls "$T/backups" | wc -l) -ge 2 ]] || fail "backups missing"
pass "upgrade migrated the database and passed health checks"

# 3. Manual rollback. A backup changed since it was made is refused and
# nothing is touched; the intact one is restored after a warning about
# what the panel loses.
LATEST=$(ls -1d "$T/backups"/*/ | sort | tail -1)
[[ -s $LATEST/SHA256SUMS ]] || fail "the upgrade backup has no checksums"
cp "$LATEST/etc/agent.json" "$T/agent.json.orig"
echo " " >> "$LATEST/etc/agent.json"
if "$T/new/installer/upgrade.sh" --rollback --yes >"$T/log" 2>&1; then fail "a rollback from a changed backup succeeded"; fi
grep -q "does not match its checksums" "$T/log" || { cat "$T/log"; fail "the changed backup was not reported"; }
[[ $(cat "$T/opt/nimvor/panel/VERSION") == $(cat "$ROOT/VERSION") ]] || fail "a refused rollback changed the installation"
curl -fsS "http://127.0.0.1:$PORT/healthz" >/dev/null || fail "panel down after a refused rollback"
cp "$T/agent.json.orig" "$LATEST/etc/agent.json"
pass "a changed upgrade backup is refused before anything is restored"
"$T/new/installer/upgrade.sh" --rollback --yes >"$T/log" 2>&1 || fail "rollback failed"
grep -q "lost from the panel" "$T/log" && grep -q "backup verified" "$T/log" || { cat "$T/log"; fail "rollback did not verify the backup or warn about lost panel changes"; }
[[ $(cat "$T/opt/nimvor/panel/VERSION") == "$OLDV" ]] || fail "rollback did not restore $OLDV"
[[ $(tables) == "$OLD_TABLES" ]] || fail "rollback did not restore the database"
pass "--rollback restored the previous version"
# The restored database is the legacy one prepared above; the old release itself cannot migrate it (that is the bug the
# upgrade went over), so record the migration for the old release's own checks below.
php -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("INSERT OR IGNORE INTO migrations (name, applied_at) VALUES (\"0112_fetched_files\", \"2026-01-01T00:00:00+00:00\")");' "$T/var/nimvor.sqlite"

# 4. --snapshot (what update.sh runs before it pulls): backs up what is installed
# now, and --rollback then undoes whatever happened after it.
"$T/new/installer/upgrade.sh" --snapshot >"$T/log" 2>&1 || { cat "$T/log"; fail "--snapshot failed"; }
grep -q "backup complete and verified" "$T/log" || { cat "$T/log"; fail "the snapshot was not verified"; }
SNAP=$(ls -1d "$T/backups"/*/ | sort | tail -1)
[[ -s $SNAP/SHA256SUMS && -f $SNAP/db.sqlite ]] || fail "the snapshot has no checksums or database"
[[ $(cat "$SNAP/version") == "$OLDV" ]] || fail "the snapshot records $(cat "$SNAP/version"), not $OLDV"
for _ in 1 2 3 4 5 6 7 8 9 10; do curl -fsS "http://127.0.0.1:$PORT/healthz" >/dev/null 2>&1 && break; sleep 0.5; done
curl -fsS "http://127.0.0.1:$PORT/healthz" >/dev/null || fail "panel not running after a snapshot"
echo "late-password-xyz-9876" | cli user:create later later@example.test >/dev/null
echo "9.9.9" > "$T/opt/nimvor/panel/VERSION"
[[ $(cli users:count) == $((USERS + 1)) ]] || fail "test setup: the extra user was not created"
"$T/new/installer/upgrade.sh" --rollback --yes >"$T/log" 2>&1 || { cat "$T/log"; fail "rollback after a snapshot failed"; }
[[ $(cat "$T/opt/nimvor/panel/VERSION") == "$OLDV" ]] || fail "the snapshot rollback did not restore $OLDV"
[[ $(cli users:count) == "$USERS" ]] || fail "the snapshot rollback did not restore the database"
pass "--snapshot, then --rollback, put files and database back as they were"
echo "Upgrade test passed."
