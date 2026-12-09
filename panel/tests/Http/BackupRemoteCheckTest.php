<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\BackupService;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** Checking the copy of a backup that is stored off the server: by hand, on a schedule, and what a failure shows. */
final class BackupRemoteCheckTest extends HttpTestCase
{
    private int $siteId;
    private int $storage;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->siteId = $this->app->container->get(WebsiteService::class)->create(['domain' => 'shop.test', 'kind' => 'static'], (array) $this->app->container->get(UserRepository::class)->find($admin));
        $this->db = $this->app->container->get(Connection::class);
        $this->agent->succeed('backup.remote_test', ['ok' => true, 'objects' => 0]);
        $this->agent->succeed('backup.key_info', ['exists' => true, 'key_id' => 'abcd', 'path' => '/k']);
        $this->post('/backups/storages', ['name' => 'Offsite', 'endpoint' => 'https://s3.example.com', 'bucket' => 'my-backups', 'region' => 'eu-central-1', 'access_key' => 'AKIA1', 'secret_key' => 'super-secret-key-value']);
        $this->storage = (int) $this->db->scalar('SELECT id FROM backup_storages');
        $this->agent->succeed('backup.create', ['job_id' => 'cccccccccccccccc']);
        $this->post('/sites/' . $this->siteId . '/backups', ['files' => '1', 'storage_id' => (string) $this->storage, 'keep_local' => '1']);
        $this->agent->succeed('jobs.get', ['id' => 'cccccccccccccccc', 'status' => 'succeeded', 'result' => [
            'id' => '20260901T030000Z-a1b2c3', 'kind' => 'site', 'domain' => 'shop.test', 'encrypted' => false, 'local' => true, 'size' => 2048,
            'files' => [['name' => 'files.tar.gz', 'kind' => 'files', 'size' => 1024, 'sha256' => 'x']],
        ]]);
        $this->app->container->get(BackupService::class)->refresh();
    }

    private function backupId(): int
    {
        return (int) $this->db->scalar("SELECT id FROM backups WHERE status = 'completed' LIMIT 1");
    }

    public function testTheOffServerCopyIsCheckedAndTheResultShown(): void
    {
        $page = $this->request('GET', '/sites/' . $this->siteId . '/backups')->body();
        self::assertStringContainsString('Check off-server copy', $page);

        $this->agent->succeed('backup.drill', ['job_id' => 'dddddddddddddddd']);
        $this->post('/sites/' . $this->siteId . '/backups/' . $this->backupId() . '/verify', ['remote' => '1']);
        $call = $this->lastCall('backup.drill');
        self::assertTrue($call['remote_only']);
        self::assertSame('super-secret-key-value', $call['remote']['secret_key']);
        $this->agent->succeed('jobs.get', ['id' => 'dddddddddddddddd', 'status' => 'running']);
        self::assertStringContainsString('checking the off-server copy', $this->request('GET', '/sites/' . $this->siteId . '/backups')->body());

        $this->agent->succeed('jobs.get', ['id' => 'dddddddddddddddd', 'status' => 'succeeded', 'result' => ['ok' => false, 'parts' => [['name' => 'files.tar.gz', 'ok' => false, 'detail' => 'checksum differs']]]]);
        $this->app->container->get(BackupService::class)->refresh();
        $page = $this->request('GET', '/sites/' . $this->siteId . '/backups')->body();
        self::assertStringContainsString('off-server copy failed its check', $page);
        self::assertStringContainsString('checksum differs', $page);
        self::assertSame(0, (int) $this->db->scalar('SELECT verify_job <> \'\' FROM backups LIMIT 1'), 'the check of the local copy is separate');

        // An ordinary check does not ask for the remote copy only.
        $this->agent->succeed('backup.drill', ['job_id' => 'eeeeeeeeeeeeeeee']);
        $this->post('/sites/' . $this->siteId . '/backups/' . $this->backupId() . '/verify', []);
        self::assertArrayNotHasKey('remote_only', $this->lastCall('backup.drill'));
    }

    public function testTheSchedulerChecksTheOffServerCopyAndFailuresAreReported(): void
    {
        $svc = $this->app->container->get(BackupService::class);
        $this->agent->succeed('backup.drill', ['job_id' => 'dddddddddddddddd']);
        self::assertCount(1, $svc->startDueRemoteChecks());
        self::assertTrue($this->lastCall('backup.drill')['remote_only']);
        self::assertSame([], $svc->startDueRemoteChecks(), 'a check that is running is not started again');

        $this->agent->succeed('jobs.get', ['id' => 'dddddddddddddddd', 'status' => 'succeeded', 'result' => ['ok' => true, 'parts' => [['name' => 'files.tar.gz', 'ok' => true, 'detail' => 'ok']]]]);
        $svc->refresh();
        self::assertSame([], $svc->failedRemoteChecks());
        self::assertSame([], $svc->startDueRemoteChecks(), 'checked lately: not again for a week');

        $this->db->run('UPDATE backups SET remote_verified_at = ? WHERE id = ?', [gmdate('c', time() - 8 * 86400), $this->backupId()]);
        self::assertCount(1, $svc->startDueRemoteChecks(), 'checked more than a week ago');

        $this->agent->succeed('jobs.get', ['id' => 'dddddddddddddddd', 'status' => 'failed', 'error' => 'download of files.tar.gz failed: AccessDenied']);
        $svc->refresh();
        $failed = $svc->failedRemoteChecks();
        self::assertCount(1, $failed);
        self::assertStringContainsString('AccessDenied', (string) $failed[0]['remote_verify_detail']);
    }
}
