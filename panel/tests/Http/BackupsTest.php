<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use DateTimeImmutable;
use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\BackupScheduler;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

final class BackupsTest extends HttpTestCase
{
    private int $siteId;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->siteId = $this->app->container->get(WebsiteService::class)->create(['domain' => 'shop.test', 'kind' => 'static'], (array) $this->app->container->get(UserRepository::class)->find($admin));
        $this->db = $this->app->container->get(Connection::class);
        $this->db->run("INSERT INTO databases (website_id, name, created_at) VALUES (?, 'shop_db', '2026-01-01')", [$this->siteId]);
        $this->agent->succeed('backup.create', ['job_id' => 'cccccccccccccccc']);
        $this->agent->succeed('backup.key_info', ['exists' => true, 'key_id' => 'abcd', 'path' => '/var/lib/nimvor-agent/backup.key']);
    }

    private function completeJob(): void
    {
        $this->agent->succeed('jobs.get', ['id' => 'cccccccccccccccc', 'status' => 'succeeded', 'result' => [
            'id' => '20260901T030000Z-a1b2c3', 'kind' => 'site', 'domain' => 'shop.test', 'encrypted' => true, 'local' => true, 'size' => 2048,
            'files' => [['name' => 'files.tar.gz.enc', 'kind' => 'files', 'size' => 1024, 'sha256' => 'x'], ['name' => 'db-shop_db.sql.gz.enc', 'kind' => 'database', 'database' => 'shop_db', 'size' => 1024, 'sha256' => 'y']],
        ]]);
    }

    public function testBackupRestoreDownloadDelete(): void
    {
        $base = '/sites/' . $this->siteId . '/backups';
        $this->post($base, ['files' => '1', 'databases' => '1', 'encrypt' => '1']);
        $call = $this->lastCall('backup.create');
        self::assertSame(['shop_db'], $call['databases']);
        self::assertTrue($call['encrypt']);
        self::assertSame('shop.test', $call['meta']['website']['domain']);
        self::assertSame('cccccccccccccccc', $this->flash('job'));

        $this->agent->succeed('jobs.get', ['id' => 'cccccccccccccccc', 'status' => 'running']);
        self::assertStringContainsString('running', $this->request('GET', $base)->body());
        $this->completeJob();
        $page = $this->request('GET', $base)->body();
        self::assertStringContainsString('completed', $page);
        self::assertSame('20260901T030000Z-a1b2c3', $this->db->scalar('SELECT backup_id FROM backups'));
        $id = (int) $this->db->scalar('SELECT id FROM backups');

        // Restore needs the typed domain and only offers parts in the backup.
        $this->agent->succeed('backup.restore', ['job_id' => 'dddddddddddddddd']);
        $this->post($base . '/' . $id . '/restore', ['restore_files' => '1', 'confirm_domain' => 'wrong']);
        self::assertSame(0, $this->calls('backup.restore'));
        $this->post($base . '/' . $id . '/restore', ['restore_databases' => ['other_db'], 'confirm_domain' => 'shop.test']);
        self::assertSame(0, $this->calls('backup.restore'));
        $this->post($base . '/' . $id . '/restore', ['restore_files' => '1', 'restore_databases' => ['shop_db'], 'confirm_domain' => 'shop.test']);
        $r = $this->lastCall('backup.restore');
        self::assertSame(['shop_db' => 'shop_db'], $r['databases']);
        self::assertTrue($r['safety_backup']);

        $this->agent->succeed('backup.download', ['data' => base64_encode('ENCRYPTED'), 'size' => 9, 'eof' => true]);
        $res = $this->request('GET', $base . '/' . $id . '/download', [], [], '', ['file' => 'files.tar.gz.enc']);
        self::assertSame(200, $res->status());
        self::assertStringContainsString('attachment', (string) $res->header('Content-Disposition'));
        $res = $this->request('GET', $base . '/' . $id . '/download', [], [], '', ['file' => '../../etc/shadow']);
        self::assertSame(303, $res->status());

        $this->agent->succeed('backup.delete', ['deleted' => 'x']);
        $this->post($base . '/' . $id . '/delete');
        self::assertSame('20260901T030000Z-a1b2c3', $this->lastCall('backup.delete')['id']);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM backups'));
    }

    public function testStorageSecretsAreEncryptedAndCustomersCannotUseThem(): void
    {
        $this->agent->succeed('backup.remote_test', ['ok' => true, 'objects' => 0]);
        $this->post('/backups/storages', ['name' => 'Offsite', 'endpoint' => 'https://s3.example.com', 'bucket' => 'my-backups', 'region' => 'eu-central-1', 'access_key' => 'AKIA1', 'secret_key' => 'super-secret-key-value']);
        self::assertSame('super-secret-key-value', $this->lastCall('backup.remote_test')['remote']['secret_key']);
        self::assertStringNotContainsString('super-secret-key-value', (string) json_encode($this->db->fetchAll('SELECT * FROM backup_storages')));
        self::assertStringNotContainsString('super-secret-key-value', (string) json_encode($this->db->fetchAll('SELECT * FROM audit_logs')));
        $page = $this->request('GET', '/backups')->body();
        self::assertStringContainsString('Offsite', $page);
        self::assertStringNotContainsString('super-secret', $page);
        $storage = (int) $this->db->scalar('SELECT id FROM backup_storages');

        $this->post('/sites/' . $this->siteId . '/backups', ['files' => '1', 'storage_id' => (string) $storage, 'keep_local' => '0']);
        self::assertSame('super-secret-key-value', $this->lastCall('backup.create')['remote']['secret_key']);
        self::assertFalse($this->lastCall('backup.create')['keep_local']);

        // A customer who owns a website cannot send its backups to the admin's storage.
        $cust = $this->seedUser('cust', 'customer');
        $this->db->run('UPDATE websites SET owner_id = ? WHERE id = ?', [$cust, $this->siteId]);
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('cust');
        $this->post('/sites/' . $this->siteId . '/backups', ['files' => '1', 'storage_id' => (string) $storage]);
        self::assertArrayNotHasKey('remote', $this->lastCall('backup.create'));
        $this->post('/backups/storages/' . $storage . '/delete');
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM backup_storages'));
        $this->agent->succeed('backup.server', ['job_id' => 'eeeeeeeeeeeeeeee']);
        $this->post('/backups/server');
        self::assertSame(0, $this->calls('backup.server'));
    }

    /**
     * Backup storage is server-wide: customers and resellers hold
     * backups.manage for their own websites but cannot add a destination,
     * so they cannot make the agent connect to an address of their choice
     * (internal hosts, metadata services).
     */
    public function testCustomersAndResellersCannotAddStorage(): void
    {
        foreach (['customer', 'reseller'] as $role) {
            $this->seedUser('u' . $role, $role);
            $this->session = new \NimVor\Http\Session\ArraySession();
            $this->app = $this->makeApp();
            $this->login('u' . $role);
            $this->post('/backups/storages', ['name' => 'Internal', 'type' => 'sftp', 'host' => '10.0.0.5', 'username' => 'u1', 'password' => 'pw-internal-1']);
            $this->post('/backups/storages', ['name' => 'Meta', 'endpoint' => 'https://169.254.169.254', 'bucket' => 'latest', 'region' => 'us-east-1', 'access_key' => 'a', 'secret_key' => 'b']);
            $this->post('/backups/storages/confirm', ['trust' => '1']);
            $this->request('GET', '/backups/storages/google/callback?state=x&code=y');
            self::assertSame(0, $this->calls('backup.remote_test'), $role);
            self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM backup_storages'), $role);
        }
    }

    public function testSftpStorageAsksToTrustTheHostKey(): void
    {
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
        $this->agent->succeed('backup.remote_test', ['ok' => true, 'host_key' => $key, 'fingerprint' => 'SHA256:abcdefFINGERPRINT']);
        $res = $this->post('/backups/storages', ['name' => 'Box', 'type' => 'sftp', 'host' => 'backup.example.com', 'username' => 'u1', 'password' => 'sftp-secret-pass', 'prefix' => 'web1']);
        self::assertSame('/backups/storages/confirm', $res->header('Location'));
        $remote = $this->lastCall('backup.remote_test')['remote'];
        self::assertSame(['sftp', 'backup.example.com', 'u1', 'sftp-secret-pass', 'web1'], [$remote['type'], $remote['host'], $remote['username'], $remote['password'], $remote['prefix']]);
        self::assertArrayNotHasKey('host_key', $remote);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM backup_storages'));
        // The pending credentials are sealed in the session.
        self::assertStringNotContainsString('sftp-secret-pass', (string) json_encode($this->session->get('backup_storage_pending')));

        $page = $this->request('GET', '/backups/storages/confirm')->body();
        self::assertStringContainsString('SHA256:abcdefFINGERPRINT', $page);
        self::assertStringContainsString('ssh_host_ed25519_key.pub', $page);

        $this->post('/backups/storages/confirm', ['trust' => '1']);
        self::assertSame($key, $this->lastCall('backup.remote_test')['remote']['host_key'], 'tested again with the key pinned');
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM backup_storages WHERE kind = 'sftp'"));
        self::assertStringContainsString('sftp://u1@backup.example.com', $this->request('GET', '/backups')->body());
        $this->post('/sites/' . $this->siteId . '/backups', ['files' => '1', 'storage_id' => (string) $this->db->scalar('SELECT id FROM backup_storages')]);
        self::assertSame($key, $this->lastCall('backup.create')['remote']['host_key']);
        // The confirmation cannot be replayed.
        $this->post('/backups/storages/confirm', ['trust' => '1']);
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM backup_storages'));
    }

    public function testCancelledTrustSavesNothing(): void
    {
        $this->agent->succeed('backup.remote_test', ['ok' => true, 'tls_pin' => 'sha256//' . str_repeat('A', 43) . '=', 'tls_subject' => 'CN=ftp.example.com']);
        $this->post('/backups/storages', ['name' => 'Ftp', 'type' => 'ftp', 'host' => 'ftp.example.com', 'username' => 'u1', 'password' => 'pw']);
        self::assertSame('explicit', $this->lastCall('backup.remote_test')['remote']['tls']);
        self::assertStringContainsString('CN=ftp.example.com', $this->request('GET', '/backups/storages/confirm')->body());
        $this->post('/backups/storages/confirm', ['cancel' => '1']);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM backup_storages'));
        self::assertNull($this->session->get('backup_storage_pending'));
    }

    public function testStorageValidationPerType(): void
    {
        $this->agent->succeed('backup.remote_test', ['ok' => true]);
        $this->post('/backups/storages', ['name' => 'Disk', 'type' => 'local', 'path' => '/etc/nimvor']);
        self::assertArrayHasKey('path', (array) $this->flash('errors'));
        $this->post('/backups/storages', ['name' => 'Box', 'type' => 'sftp', 'host' => 'bad host', 'username' => 'u', 'private_key' => 'secret-key-material']);
        self::assertArrayHasKey('host', (array) $this->flash('errors'));
        self::assertArrayNotHasKey('private_key', (array) $this->flash('old'), 'secrets are not flashed back');
        $this->post('/backups/storages', ['name' => 'Box', 'type' => 'ftp', 'host' => 'ftp.example.com', 'username' => 'u']);
        self::assertArrayHasKey('password', (array) $this->flash('errors'));
        self::assertSame(0, $this->calls('backup.remote_test'));

        // A local folder with no trust step is saved straight away.
        $this->post('/backups/storages', ['name' => 'Disk', 'type' => 'local', 'path' => '/mnt/backup/nimvor/']);
        self::assertSame('/mnt/backup/nimvor', $this->lastCall('backup.remote_test')['remote']['path']);
        self::assertSame('local', $this->db->scalar('SELECT kind FROM backup_storages'));
    }

    public function testGoogleDriveOAuth(): void
    {
        $oauth = new class () extends \NimVor\Services\OAuthClient {
            /** @var list<array<string, string>> */
            public array $forms = [];
            public function token(array $form): array
            {
                $this->forms[] = $form;
                return ['access_token' => 'at', 'refresh_token' => 'refresh-token-value'];
            }
        };
        $this->app->container->instance(\NimVor\Services\OAuthClient::class, $oauth);
        $input = ['name' => 'Drive', 'type' => 'gdrive', 'client_id' => 'cid.apps.googleusercontent.com', 'client_secret' => 'client-secret-value'];

        // Google only redirects to https.
        $this->post('/backups/storages', $input);
        self::assertStringContainsString('HTTPS', (string) $this->flash('error'));

        $this->app->container->get(\NimVor\Services\SettingsService::class)->update(['panel_url' => 'https://panel.example.com'], null);
        $res = $this->post('/backups/storages', $input);
        $loc = (string) $res->header('Location');
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $loc);
        parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
        self::assertSame(['cid.apps.googleusercontent.com', 'https://panel.example.com/backups/storages/google/callback', 'offline', 'https://www.googleapis.com/auth/drive.file'], [$q['client_id'], $q['redirect_uri'], $q['access_type'], $q['scope']]);
        self::assertStringNotContainsString('client-secret-value', $loc);

        // A forged callback (wrong state) is refused and ends the attempt.
        $this->request('GET', '/backups/storages/google/callback', query: ['state' => 'forged', 'code' => 'c']);
        self::assertStringContainsString('state', (string) $this->flash('error'));
        self::assertSame([], $oauth->forms);

        $res = $this->post('/backups/storages', $input);
        parse_str((string) parse_url((string) $res->header('Location'), PHP_URL_QUERY), $q);
        $this->agent->succeed('backup.remote_test', ['ok' => true, 'folder_id' => 'folder123']);
        $this->request('GET', '/backups/storages/google/callback', query: ['state' => $q['state'], 'code' => 'auth-code']);
        self::assertSame('auth-code', $oauth->forms[0]['code']);
        self::assertSame('client-secret-value', $oauth->forms[0]['client_secret']);
        self::assertSame('refresh-token-value', $this->lastCall('backup.remote_test')['remote']['refresh_token']);
        self::assertSame('gdrive', $this->db->scalar('SELECT kind FROM backup_storages'));
        $id = (int) $this->db->scalar('SELECT id FROM backup_storages');
        $this->post('/sites/' . $this->siteId . '/backups', ['files' => '1', 'storage_id' => (string) $id]);
        $remote = $this->lastCall('backup.create')['remote'];
        self::assertSame(['folder123', 'refresh-token-value'], [$remote['folder_id'], $remote['refresh_token']]);
        self::assertStringNotContainsString('refresh-token-value', (string) json_encode($this->db->fetchAll('SELECT * FROM backup_storages')));
    }

    /** Recovery onto a new server: backups found in a storage become restorable here. */
    public function testFindBackupsInStorage(): void
    {
        $this->agent->succeed('backup.remote_test', ['ok' => true, 'objects' => 0]);
        $this->post('/backups/storages', ['name' => 'Offsite', 'endpoint' => 'https://s3.example.com', 'bucket' => 'my-backups', 'region' => 'eu-central-1', 'access_key' => 'AKIA1', 'secret_key' => 'super-secret-key-value']);
        $storage = (int) $this->db->scalar('SELECT id FROM backup_storages');
        $manifest = fn (string $id, string $kind, string $domain): array => [
            'id' => $id, 'kind' => $kind, 'domain' => $domain, 'created_at' => '2026-08-01T03:00:00Z', 'encrypted' => true, 'local' => false, 'size' => 2048, 'meta' => ['x' => 1],
            'files' => [['name' => 'files.tar.gz.enc', 'kind' => 'files', 'size' => 2048, 'sha256' => 'x']], 'remote' => ['key' => 'sites/' . $domain . '/' . $id],
        ];
        $this->agent->succeed('backup.remote_import', ['backups' => [
            ['id' => '20260801T030000Z-aaaaaa', 'kind' => 'site', 'domain' => 'shop.test', 'manifest' => $manifest('20260801T030000Z-aaaaaa', 'site', 'shop.test')],
            ['id' => '20260801T030000Z-bbbbbb', 'kind' => 'server', 'domain' => '', 'manifest' => $manifest('20260801T030000Z-bbbbbb', 'server', '')],
            ['id' => '20260801T030000Z-cccccc', 'kind' => 'site', 'domain' => 'gone.test', 'manifest' => $manifest('20260801T030000Z-cccccc', 'site', 'gone.test')],
            ['id' => '20260801T030000Z-dddddd', 'kind' => 'site', 'domain' => 'shop.test', 'skipped' => 'not encrypted: only encrypted backups are imported'],
        ]]);

        // Customers cannot search a storage.
        $cust = $this->seedUser('cust', 'customer');
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('cust');
        $this->post('/backups/storages/' . $storage . '/scan');
        self::assertSame(0, $this->calls('backup.remote_import'));
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('admin');

        $this->post('/backups/storages/' . $storage . '/scan');
        self::assertSame('super-secret-key-value', $this->lastCall('backup.remote_import')['remote']['secret_key']);
        $flash = (string) $this->flash('success');
        self::assertStringContainsString('2 backup(s) added, 0 already known', $flash);
        self::assertStringContainsString('Create these websites first, then search again: gone.test', $flash);
        self::assertStringContainsString('not encrypted', $flash);
        $rows = $this->db->fetchAll('SELECT kind, domain, website_id, storage_id, local, encrypted, status, manifest FROM backups ORDER BY backup_id');
        self::assertCount(2, $rows);
        self::assertSame(['site', 'shop.test', $this->siteId, $storage, 0, 1, 'completed'], [$rows[0]['kind'], $rows[0]['domain'], (int) $rows[0]['website_id'], (int) $rows[0]['storage_id'], (int) $rows[0]['local'], (int) $rows[0]['encrypted'], $rows[0]['status']]);
        self::assertSame('server', $rows[1]['kind']);
        self::assertArrayNotHasKey('meta', json_decode((string) $rows[0]['manifest'], true));
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'backup.storage_scan'"));

        // The imported backup restores from the storage.
        $id = (int) $this->db->scalar("SELECT id FROM backups WHERE kind = 'site'");
        $this->agent->succeed('backup.restore', ['job_id' => 'dddddddddddddddd']);
        $this->post('/sites/' . $this->siteId . '/backups/' . $id . '/restore', ['restore_files' => '1', 'confirm_domain' => 'shop.test']);
        self::assertSame('super-secret-key-value', $this->lastCall('backup.restore')['remote']['secret_key']);

        // Searching again adds nothing.
        $this->post('/backups/storages/' . $storage . '/scan');
        self::assertStringContainsString('0 backup(s) added, 2 already known', (string) $this->flash('success'));
        self::assertSame(2, (int) $this->db->scalar('SELECT COUNT(*) FROM backups'));
    }

    /** Server backups hold private keys: never unencrypted, even when kept only here. */
    public function testServerBackupsAreAlwaysEncrypted(): void
    {
        $page = $this->request('GET', '/backups')->body();
        self::assertStringContainsString('Always encrypted (AES-256)', $page);
        self::assertStringNotContainsString('id="sv-enc"', $page);
        self::assertStringNotContainsString('id="s-enc"', $page);

        $this->agent->succeed('backup.server', ['job_id' => 'eeeeeeeeeeeeeeee']);
        $this->post('/backups/server', ['encrypt' => '0', 'label' => 'crafted']);
        self::assertTrue($this->lastCall('backup.server')['encrypt']);
        self::assertSame(1, (int) $this->db->scalar("SELECT encrypted FROM backups WHERE kind = 'server' ORDER BY id DESC LIMIT 1"));

        $this->post('/backups/schedules', ['frequency' => 'daily', 'hour' => '3', 'retention' => '7', 'encrypt' => '0']);
        self::assertSame(1, (int) $this->db->scalar("SELECT encrypt FROM backup_schedules WHERE kind = 'server' ORDER BY id DESC LIMIT 1"));

        // Website backups keep the choice.
        self::assertStringContainsString('id="b-enc"', $this->request('GET', '/sites/' . $this->siteId . '/backups')->body());
    }

    public function testServerRestore(): void
    {
        $this->db->run("INSERT INTO backups (server_id, kind, backup_id, status, local, created_at) VALUES (1, 'server', '20260901T120000Z-abcdef', 'completed', 1, '2026-09-01')");
        $id = (int) $this->db->scalar("SELECT id FROM backups WHERE kind = 'server'");
        self::assertStringContainsString('Extract for review only', $this->request('GET', '/backups')->body());
        $this->agent->succeed('backup.server_restore', ['job_id' => 'ffffffffffffffff']);

        $this->post('/backups/server/' . $id . '/restore', ['components' => ['nginx']]);
        self::assertStringContainsString('restore', (string) $this->flash('error'));
        self::assertSame(0, $this->calls('backup.server_restore'));

        $this->post('/backups/server/' . $id . '/restore', ['components' => ['nginx', 'ssh', 'php'], 'confirm' => 'restore']);
        $call = $this->lastCall('backup.server_restore');
        self::assertSame(['nginx', 'php'], $call['components'], 'only restorable components are passed');
        self::assertTrue($call['confirm']);
        self::assertFalse($call['extract_only']);

        $this->post('/backups/server/' . $id . '/restore', ['extract_only' => '1']);
        self::assertTrue($this->lastCall('backup.server_restore')['extract_only']);
        self::assertSame([], $this->lastCall('backup.server_restore')['components']);
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'backup.server_extract'"));
    }

    public function testSchedulerDueAndRetention(): void
    {
        $s = ['frequency' => 'daily', 'hour' => 3, 'weekday' => 0, 'enabled' => 1, 'last_run_at' => null, 'created_at' => '2026-09-01T10:00:00+00:00'];
        $tz = new \DateTimeZone('UTC');
        self::assertFalse(BackupScheduler::isDue($s, new DateTimeImmutable('2026-09-02T02:59:00', $tz)), 'waits for the first slot');
        self::assertTrue(BackupScheduler::isDue($s, new DateTimeImmutable('2026-09-02T03:01:00', $tz)));
        self::assertFalse(BackupScheduler::isDue(['last_run_at' => '2026-09-02T03:01:00+00:00'] + $s, new DateTimeImmutable('2026-09-02T20:00:00', $tz)));
        $w = ['frequency' => 'weekly', 'weekday' => 1] + $s; // Mondays
        self::assertSame('2026-09-07 03:00', BackupScheduler::lastSlot($w, new DateTimeImmutable('2026-09-10T12:00:00', $tz))->format('Y-m-d H:i'));

        $this->post('/sites/' . $this->siteId . '/backup-schedules', ['frequency' => 'daily', 'hour' => '3', 'retention' => '2', 'include_files' => '1', 'include_databases' => '0']);
        $sched = (int) $this->db->scalar('SELECT id FROM backup_schedules');
        self::assertGreaterThan(0, $sched);
        $this->db->run("UPDATE backup_schedules SET created_at = '2026-01-01T00:00:00+00:00'");
        $this->completeJob();
        $scheduler = $this->app->container->get(BackupScheduler::class);
        $scheduler->run(new DateTimeImmutable('2026-09-02T03:05:00', $tz));
        self::assertSame([], $this->lastCall('backup.create')['databases']);
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM backups WHERE schedule_id = ?', [$sched]));
        $scheduler->run(new DateTimeImmutable('2026-09-02T03:10:00', $tz));
        self::assertSame(1, $this->calls('backup.create'), 'runs once per slot');

        // Retention keeps the newest two completed backups.
        foreach (['a', 'b', 'c'] as $i => $x) {
            $this->db->run("INSERT INTO backups (website_id, schedule_id, kind, domain, backup_id, status, created_at) VALUES (?, ?, 'site', 'shop.test', ?, 'completed', ?)", [$this->siteId, $sched, "2026090{$i}T030000Z-00000{$x}", '2026-09-0' . ($i + 3)]);
        }
        $this->agent->succeed('backup.delete', ['deleted' => 'x']);
        $scheduler->prune();
        self::assertSame(2, (int) $this->db->scalar("SELECT COUNT(*) FROM backups WHERE schedule_id = ? AND status = 'completed'", [$sched]));
        self::assertSame(2, $this->calls('backup.delete'));
    }

    /** Backups started by hand are deleted after the configured days; scheduled and recent ones stay. */
    public function testManualBackupsExpireAfterConfiguredDays(): void
    {
        $this->db->run("INSERT INTO backups (website_id, schedule_id, kind, domain, backup_id, status, created_at) VALUES (?, NULL, 'site', 'shop.test', '20200101T030000Z-aaaaaa', 'completed', ?)", [$this->siteId, gmdate('c', time() - 40 * 86400)]);
        $this->db->run("INSERT INTO backups (website_id, schedule_id, kind, domain, backup_id, status, created_at) VALUES (?, NULL, 'site', 'shop.test', '20200102T030000Z-bbbbbb', 'completed', ?)", [$this->siteId, gmdate('c', time() - 2 * 86400)]);
        $this->agent->succeed('backup.delete', ['deleted' => 'x']);
        $scheduler = $this->app->container->get(BackupScheduler::class);
        $scheduler->prune();
        self::assertSame(0, $this->calls('backup.delete'), 'off by default: nothing is deleted');
        $this->app->container->get(\NimVor\Services\SettingsService::class)->update(['manual_backup_retention_days' => '30'], null);
        $scheduler->prune();
        self::assertSame(1, $this->calls('backup.delete'));
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM backups WHERE backup_id = '20200102T030000Z-bbbbbb'"));
    }

    public function testEveryWebsiteScheduleBacksUpEachWebsiteAFewAtATime(): void
    {
        $tz = new \DateTimeZone('UTC');
        $admin = (array) $this->app->container->get(UserRepository::class)->find((int) $this->db->scalar("SELECT id FROM users WHERE username = 'admin'"));
        foreach (['blog.test', 'docs.test'] as $d) {
            $this->app->container->get(WebsiteService::class)->create(['domain' => $d, 'kind' => 'static'], $admin);
        }
        $this->post('/backups/schedules', ['scope' => 'all_sites', 'frequency' => 'daily', 'hour' => '3', 'retention' => '2', 'include_files' => '1', 'include_databases' => '1']);
        $sched = (int) $this->db->scalar('SELECT id FROM backup_schedules WHERE all_sites = 1');
        self::assertGreaterThan(0, $sched);
        self::assertSame('site', $this->db->scalar('SELECT kind FROM backup_schedules WHERE id = ?', [$sched]));
        self::assertStringContainsString('every website', $this->request('GET', '/backups')->body());
        $this->db->run("UPDATE backup_schedules SET created_at = '2026-01-01T00:00:00+00:00'");
        $this->agent->succeed('jobs.get', ['id' => 'cccccccccccccccc', 'status' => 'running']);
        $scheduler = $this->app->container->get(BackupScheduler::class);

        $scheduler->run(new DateTimeImmutable('2026-09-02T03:05:00', $tz));
        self::assertSame(BackupScheduler::ALL_SITES_PARALLEL, $this->calls('backup.create'), 'a few websites at a time');
        $scheduler->run(new DateTimeImmutable('2026-09-02T03:10:00', $tz));
        self::assertSame(2, $this->calls('backup.create'), 'waits while they run');
        $this->completeJob();
        $scheduler->run(new DateTimeImmutable('2026-09-02T03:15:00', $tz));
        self::assertSame(3, $this->calls('backup.create'), 'the next website once one finished');
        $scheduler->run(new DateTimeImmutable('2026-09-02T03:20:00', $tz));
        self::assertSame(3, $this->calls('backup.create'), 'each website once per round');
        self::assertSame(3, (int) $this->db->scalar('SELECT COUNT(DISTINCT website_id) FROM backups WHERE schedule_id = ?', [$sched]));
        self::assertSame('3 website(s) backed up', $this->db->scalar('SELECT last_status FROM backup_schedules WHERE id = ?', [$sched]));
        $scheduler->run(new DateTimeImmutable('2026-09-02T03:25:00', $tz));
        self::assertSame(3, $this->calls('backup.create'));

        // Retention per website: two kept for each.
        foreach (['a', 'b'] as $i => $x) {
            $this->db->run("INSERT INTO backups (website_id, schedule_id, kind, domain, backup_id, status, created_at) VALUES (?, ?, 'site', 'shop.test', ?, 'completed', ?)", [$this->siteId, $sched, "2026090{$i}T030000Z-00000{$x}", '2026-09-0' . ($i + 3)]);
        }
        $this->agent->succeed('backup.delete', ['deleted' => 'x']);
        $scheduler->prune();
        self::assertSame(1, $this->calls('backup.delete'), 'only the oldest of the website with three');
        self::assertSame(2, (int) $this->db->scalar("SELECT COUNT(*) FROM backups WHERE schedule_id = ? AND website_id = ? AND status = 'completed'", [$sched, $this->siteId]));
        self::assertSame(4, (int) $this->db->scalar("SELECT COUNT(*) FROM backups WHERE schedule_id = ? AND status = 'completed'", [$sched]));

        // Removed like a server schedule.
        $this->post('/backups/schedules/' . $sched . '/delete');
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM backup_schedules WHERE id = ?', [$sched]));
    }

    public function testRestoreDrillReadsTheBackupAndRecordsWhatItFound(): void
    {
        $base = '/sites/' . $this->siteId . '/backups';
        $this->post($base, ['files' => '1', 'databases' => '1', 'encrypt' => '1']);
        $this->completeJob();
        $this->request('GET', $base);
        $id = (int) $this->db->scalar('SELECT id FROM backups');

        $this->agent->succeed('backup.drill', ['job_id' => 'eeeeeeeeeeeeeeee']);
        $this->post($base . '/' . $id . '/verify', []);
        $call = $this->lastCall('backup.drill');
        self::assertSame(['domain' => 'shop.test', 'id' => '20260901T030000Z-a1b2c3'], $call);
        self::assertSame('eeeeeeeeeeeeeeee', $this->flash('job'));
        $this->agent->succeed('jobs.get', ['id' => 'eeeeeeeeeeeeeeee', 'status' => 'running']);
        self::assertStringContainsString('checking', $this->request('GET', $base)->body());

        // A second start while it runs is refused.
        $this->post($base . '/' . $id . '/verify', []);
        self::assertSame(1, $this->calls('backup.drill'));

        // Passed.
        $this->agent->succeed('jobs.get', ['id' => 'eeeeeeeeeeeeeeee', 'status' => 'succeeded', 'result' => ['ok' => true, 'parts' => [['name' => 'files.tar.gz.enc', 'ok' => true, 'detail' => 'x'], ['name' => 'db', 'ok' => true, 'detail' => 'y']]]]);
        self::assertStringContainsString('checked', $this->request('GET', $base)->body());
        self::assertSame(1, (int) $this->db->scalar('SELECT verify_ok FROM backups'));

        // Run again: a damaged part is reported.
        $this->post($base . '/' . $id . '/verify', []);
        $this->agent->succeed('jobs.get', ['id' => 'eeeeeeeeeeeeeeee', 'status' => 'succeeded', 'result' => ['ok' => false, 'parts' => [['name' => 'db-shop_db.sql.gz.enc', 'ok' => false, 'detail' => 'the dump has no completion marker: it was cut short']]]]);
        $page = $this->request('GET', $base)->body();
        self::assertStringContainsString('check failed', $page);
        self::assertStringContainsString('cut short', $page);
        self::assertSame(0, (int) $this->db->scalar('SELECT verify_ok FROM backups'));
    }
}
