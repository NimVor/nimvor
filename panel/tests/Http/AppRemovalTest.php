<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** Removing an installed application: backup first, typed confirmation, files to the trash, database dropped, one site only. */
final class AppRemovalTest extends HttpTestCase
{
    private int $siteId;
    private int $otherSite;
    private int $installId;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $this->login('admin');
        $users = $this->app->container->get(UserRepository::class);
        $sites = $this->app->container->get(WebsiteService::class);
        $this->db = $this->app->container->get(Connection::class);
        $this->siteId = $sites->create(['domain' => 'shop.test', 'kind' => 'php', 'php_version' => '8.3'], (array) $users->find($admin));
        $this->otherSite = $sites->create(['domain' => 'blog.test', 'kind' => 'php', 'php_version' => '8.3'], (array) $users->find($admin));
        $this->db->run("INSERT INTO databases (server_id, website_id, name, created_at) VALUES (1, ?, 'shop_wp', ?)", [$this->siteId, gmdate('c')]);
        $dbId = (int) $this->db->scalar("SELECT id FROM databases WHERE name = 'shop_wp'");
        $this->db->run("INSERT INTO app_installs (website_id, app, path, database_id, status, version, created_at) VALUES (?, 'wordpress', 'public_html', ?, 'succeeded', '6.5', ?)", [$this->siteId, $dbId, gmdate('c')]);
        $this->installId = (int) $this->db->scalar('SELECT MAX(id) FROM app_installs');
        $this->agent->succeed('backup.create', ['job_id' => 'bbbbbbbbbbbbbbbb']);
        $this->agent->succeed('files.list', [['name' => 'index.php', 'type' => 'file'], ['name' => 'wp-content', 'type' => 'dir']]);
        $this->agent->succeed('files.delete', ['deleted' => 2, 'trashed' => true]);
        foreach (['db.drop', 'db.user_drop'] as $a) {
            $this->agent->succeed($a, ['ok' => true]);
        }
    }

    private function remove(int $site, int $install, string $confirm): void
    {
        $this->post('/sites/' . $site . '/apps/installs/' . $install . '/remove', ['confirm' => $confirm]);
    }

    private function installStatus(): string
    {
        return (string) $this->db->scalar('SELECT status FROM app_installs WHERE id = ?', [$this->installId]);
    }

    public function testNothingHappensWithoutTheTypedWebsiteName(): void
    {
        $this->remove($this->siteId, $this->installId, 'wrong');
        self::assertStringContainsString('Type the website name', (string) $this->flash('error'));
        self::assertSame('succeeded', $this->installStatus());
        self::assertSame(0, $this->calls('backup.create'));
    }

    public function testABackupIsTakenFirstAndNothingIsDeletedBeforeItFinishes(): void
    {
        $this->remove($this->siteId, $this->installId, 'shop.test');
        self::assertSame('removing', $this->installStatus());
        self::assertSame(1, $this->calls('backup.create'));
        $this->agent->succeed('jobs.get', ['status' => 'running']);
        $this->request('GET', '/sites/' . $this->siteId . '/apps');
        self::assertSame('removing', $this->installStatus());
        self::assertSame(0, $this->calls('files.delete'), 'nothing is deleted while the backup runs');
        self::assertSame(0, $this->calls('db.drop'));
    }

    public function testAFailedBackupCancelsTheRemoval(): void
    {
        $this->remove($this->siteId, $this->installId, 'shop.test');
        $this->agent->succeed('jobs.get', ['status' => 'failed', 'error' => 'disk full']);
        $this->request('GET', '/sites/' . $this->siteId . '/apps');
        self::assertSame('succeeded', $this->installStatus());
        self::assertStringContainsString('Nothing was removed', (string) $this->db->scalar('SELECT error FROM app_installs WHERE id = ?', [$this->installId]));
        self::assertSame(0, $this->calls('files.delete'));
        self::assertSame(0, $this->calls('db.drop'));
    }

    public function testAfterTheBackupTheFilesGoToTheTrashAndTheDatabaseIsDropped(): void
    {
        $this->remove($this->siteId, $this->installId, 'shop.test');
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->request('GET', '/sites/' . $this->siteId . '/apps');
        self::assertSame('removed', $this->installStatus());
        $del = $this->lastCall('files.delete');
        self::assertSame(['public_html/index.php', 'public_html/wp-content'], $del['paths']);
        self::assertArrayNotHasKey('permanent', $del, 'trashed, never permanent');
        self::assertSame('shop_wp', $this->lastCall('db.drop')['name']);
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM databases WHERE name = 'shop_wp'"));
        self::assertGreaterThan(0, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'app.remove_result'"));
        // A removed installation is not offered for removal again.
        $this->remove($this->siteId, $this->installId, 'shop.test');
        self::assertSame(1, $this->calls('backup.create'));
    }

    public function testAnInstallationOfAnotherWebsiteCannotBeRemovedThroughThisOne(): void
    {
        $this->remove($this->otherSite, $this->installId, 'blog.test');
        self::assertSame('succeeded', $this->installStatus());
        self::assertSame(0, $this->calls('backup.create'));
    }
}
