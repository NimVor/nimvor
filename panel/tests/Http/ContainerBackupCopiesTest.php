<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Services\BackupService;
use NimVor\Tests\Support\HttpTestCase;

final class ContainerBackupCopiesTest extends HttpTestCase
{
    private const JOB = 'a1b2c3d4e5f60718';
    private const FILE = '20260101-000000-abcd-manual.tar.gz';

    private int $ann;
    private int $storage;
    private int $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->ann = $this->seedUser('ann', 'customer');
        $this->seedUser('bob', 'customer');
        $now = gmdate('c');
        $this->db()->run("INSERT INTO feature_lists (name, created_at, updated_at) VALUES ('apps', ?, ?)", [$now, $now]);
        $list = $this->db()->lastInsertId();
        $this->db()->run("INSERT INTO feature_list_enabled (list_id, feature) VALUES (?, 'containers'), (?, 'type_proxy')", [$list, $list]);
        $this->db()->run("INSERT INTO plans (name, feature_list_id, max_containers, container_memory_mb, container_backup_mb, created_at, updated_at) VALUES ('p', ?, 6, 4096, 500, ?, ?)", [$list, $now, $now]);
        $this->plan = $this->db()->lastInsertId();
        $this->db()->run('UPDATE users SET plan_id = ? WHERE id = ?', [$this->plan, $this->ann]);
        $this->db()->run("INSERT INTO container_catalog (slug, customer_enabled, cpu_percent, memory_mb, updated_at) VALUES ('wordpress', 1, 50, 512, ?)", [$now]);
        $this->storage = $this->app->container->get(BackupService::class)->insertStorage('Offsite', ['type' => 's3', 'endpoint' => 'https://s3.example.com', 'region' => 'auto', 'bucket' => 'backups', 'access_key' => 'AKIA', 'secret_key' => 'very-secret-value', 'prefix' => 'srv1']);
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->agent->succeed('compose.status', ['services' => []]);
        $this->agent->succeed('compose.logs', ['log' => '']);
        $this->agent->succeed('backup.key_info', ['exists' => true, 'key_id' => 'abcd1234']);
        foreach (['compose.backup', 'compose.backup_push', 'compose.restore', 'compose.recover'] as $action) {
            $this->agent->succeed($action, ['job_id' => self::JOB]);
        }
        $this->agent->succeed('compose.backup_remove', ['removed' => self::FILE]);
        $this->agent->succeed('compose.backups', ['backups' => [['app' => 'u-x', 'file' => self::FILE, 'at' => '2026-01-01 00:00:00', 'kind' => 'manual', 'bytes' => 2097152, 'copies' => [['id' => '1', 'name' => 'Offsite', 'error' => 'upload: refused']]]]]);
    }

    private function db(): Connection
    {
        return $this->app->container->get(Connection::class);
    }

    /** @return array<string, mixed> */
    private function application(): array
    {
        $now = gmdate('c');
        $this->db()->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, deployed, template, version, containers, cpu_percent, memory_mb, ports, created_at, updated_at) VALUES (1, ?, 'u-wp', '', 'ready', 1, 'wordpress', '', 2, 100, 1024, ',20000,', ?, ?)", [$this->ann, $now, $now]);
        return (array) $this->db()->fetch("SELECT * FROM compose_apps WHERE name = 'u-wp'");
    }

    private function choose(array $policy = []): void
    {
        $this->login('admin');
        $this->post('/containers/backup-destinations', ['use' => [$this->storage => '1'], 'keep' => [$this->storage => '7']] + $policy);
        $this->login('ann');
    }

    public function testBackupsAreSentToTheChosenStoragesAndSecretsStayPrivate(): void
    {
        $row = $this->application();
        $url = "/my-containers/{$row['id']}/backups";
        $this->login('ann');
        self::assertSame(403, $this->request('GET', '/containers/backup-destinations')->status());
        self::assertSame(403, $this->request('GET', '/containers/recovery')->status());
        $this->post($url);
        self::assertSame([], $this->lastCall('compose.backup')['targets'], 'nothing is chosen yet');

        $this->login('admin');
        $page = $this->request('GET', '/containers/backup-destinations')->body();
        self::assertStringContainsString('Offsite', $page);
        self::assertStringNotContainsString('very-secret-value', $page);
        $this->post('/containers/backup-destinations', ['use' => [999 => '1'], 'keep' => [999 => '7']]);
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_backup_destinations'));

        $this->choose();
        try {
            $this->app->container->get(BackupService::class)->deleteStorage($this->storage);
            self::fail('a storage that receives copies was deleted');
        } catch (\NimVor\Support\UserFacingException) {
        }
        $this->db()->run("UPDATE compose_apps SET status = 'ready'");
        $this->post($url);
        $sent = $this->lastCall('compose.backup');
        self::assertSame([(string) $this->storage, 7, 'very-secret-value'], [$sent['targets'][0]['id'], $sent['targets'][0]['keep'], $sent['targets'][0]['remote']['secret_key']]);
        self::assertSame(['wordpress', '2', ',20000,'], [$sent['meta']['template'], $sent['meta']['containers'], $sent['meta']['ports']]);
        self::assertStringNotContainsString('very-secret-value', (string) json_encode($this->db()->fetchAll('SELECT * FROM audit_logs')));

        $this->db()->run("UPDATE compose_apps SET status = 'ready'");
        $body = $this->request('GET', $url)->body();
        self::assertStringContainsString('Offsite failed', $body);
        self::assertStringNotContainsString('upload: refused', $body, 'the reason is for the administrator');
        self::assertStringNotContainsString('/backups/download', $body, 'downloading is off unless allowed');
        self::assertSame(404, $this->request('GET', "$url/download?file=" . self::FILE)->status());
        $this->post("$url/copy", ['file' => self::FILE]);
        self::assertSame(self::FILE, $this->lastCall('compose.backup_push')['file']);
    }

    public function testRestoreFromStorageAndTheDeletePolicy(): void
    {
        $row = $this->application();
        $url = "/my-containers/{$row['id']}/backups";
        $this->choose(['delete' => '1', 'download' => '1']);
        $this->agent->succeed('compose.backups', ['backups' => []]);
        $this->agent->succeed('compose.remote_backups', ['backups' => [['app' => 'u-wp', 'file' => self::FILE, 'at' => '2026-01-01 00:00:00', 'bytes' => 1048576]]]);
        self::assertStringNotContainsString('Replace the current data', $this->request('GET', $url)->body());
        self::assertSame(0, $this->calls('compose.remote_backups'), 'storage is asked only when wanted');
        $body = $this->request('GET', $url, query: ['remote' => '1'])->body();
        self::assertStringContainsString('name="storage_id" value="' . $this->storage . '"', $body);
        self::assertSame((string) $this->ann, $this->lastCall('compose.remote_backups')['tenant_owner']);

        $this->post("$url/restore", ['file' => self::FILE, 'storage_id' => '999', 'confirm' => '1']);
        self::assertSame(0, $this->calls('compose.restore'));
        $this->post("$url/restore", ['file' => self::FILE, 'storage_id' => (string) $this->storage, 'confirm' => '1']);
        self::assertSame((string) $this->storage, $this->lastCall('compose.restore')['targets'][0]['id']);

        $this->db()->run("UPDATE compose_apps SET status = 'ready'");
        $this->post("$url/remove", ['file' => self::FILE]);
        self::assertSame((string) $this->storage, $this->lastCall('compose.backup_remove')['targets'][0]['id']);
        $this->choose();
        $this->post("$url/remove", ['file' => self::FILE]);
        self::assertSame(1, $this->calls('compose.backup_remove'), 'the administrator turned deleting off');
    }

    public function testAnAdministratorRecoversAnApplicationThisServerDoesNotHave(): void
    {
        $this->choose();
        $this->agent->succeed('compose.remote_backups', ['backups' => [['app' => 'u-old', 'file' => self::FILE, 'at' => '2026-01-01 00:00:00', 'bytes' => 1048576, 'owner' => (string) $this->ann, 'meta' => ['template' => 'wordpress', 'containers' => '2', 'ports' => ',20000,', 'backup_schedule' => 'daily', 'backup_keep' => '5']]], 'unreadable' => 1]);
        $this->login('admin');
        $body = $this->request('GET', '/containers/recovery', query: ['storage' => (string) $this->storage])->body();
        self::assertStringContainsString('u-old', $body);
        self::assertStringContainsString('cannot be read', $body);
        $post = ['storage' => (string) $this->storage, 'app' => 'u-old', 'file' => self::FILE];
        $this->post('/containers/recovery', $post + ['owner' => '999']);
        self::assertSame(0, $this->calls('compose.recover'));
        $this->post('/containers/recovery', $post + ['owner' => (string) $this->ann]);
        $sent = $this->lastCall('compose.recover');
        self::assertSame(['u-old', (string) $this->ann, ['cpu_percent' => 50, 'memory_mb' => 512]], [$sent['name'], $sent['owner'], $sent['limits']]);
        $row = (array) $this->db()->fetch("SELECT * FROM compose_apps WHERE name = 'u-old'");
        self::assertSame(['1024', 'daily', '5', ',20000,'], array_map('strval', [$row['memory_mb'], $row['backup_schedule'], $row['backup_keep'], $row['ports']]));
        $this->post('/containers/recovery', $post + ['owner' => (string) $this->ann]);
        self::assertSame(1, $this->calls('compose.recover'), 'it is on this server now');
    }
}
