<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** Website → Staging: a files-only copy on staging.<domain> and the way back. */
final class StagingTest extends HttpTestCase
{
    private int $siteId;
    private int $adminId;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->db = $this->app->container->get(Connection::class);
        $this->siteId = $this->app->container->get(WebsiteService::class)->create(['domain' => 'shop.test', 'kind' => 'php', 'php_version' => '8.3'], (array) $this->app->container->get(UserRepository::class)->find($this->adminId));
        $this->agent->succeed('sites.clone_files', ['job_id' => 'aaaaaaaaaaaaaaaa']);
    }

    public function testAStagingCopyIsMadeOnASubdomainAndCopiesTheFiles(): void
    {
        self::assertStringContainsString('Make staging copy', $this->request('GET', '/sites/' . $this->siteId . '/staging')->body());
        $this->post('/sites/' . $this->siteId . '/staging');
        $call = $this->lastCall('sites.clone_files');
        self::assertSame('shop.test', $call['source']['domain']);
        self::assertSame('staging.shop.test', $call['target']['domain']);
        self::assertFalse($call['replace'], 'a new copy replaces nothing');
        self::assertSame('aaaaaaaaaaaaaaaa', $this->flash('job'));
        self::assertSame($this->siteId, (int) $this->db->scalar("SELECT parent_id FROM websites WHERE domain = 'staging.shop.test'"));
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'staging.create'"));

        // A second copy is not made.
        $before = $this->calls('sites.clone_files');
        $this->post('/sites/' . $this->siteId . '/staging');
        self::assertSame($before, $this->calls('sites.clone_files'));
        self::assertStringContainsString('staging.shop.test', $this->request('GET', '/sites/' . $this->siteId . '/staging')->body());
    }

    public function testPushingBackNeedsTheLiveNameAndReplacesWithARestorePoint(): void
    {
        $this->post('/sites/' . $this->siteId . '/staging');
        $stagingId = (int) $this->db->scalar("SELECT id FROM websites WHERE domain = 'staging.shop.test'");
        $page = $this->request('GET', '/sites/' . $stagingId . '/staging')->body();
        self::assertStringContainsString('Push to the live website', $page);

        $calls = $this->calls('sites.clone_files');
        $this->post('/sites/' . $stagingId . '/staging/push', ['confirm' => 'wrong.test']);
        self::assertSame($calls, $this->calls('sites.clone_files'), 'nothing is copied without the typed name');

        $this->post('/sites/' . $stagingId . '/staging/push', ['confirm' => 'shop.test']);
        $call = $this->lastCall('sites.clone_files');
        self::assertSame('staging.shop.test', $call['source']['domain']);
        self::assertSame('shop.test', $call['target']['domain']);
        self::assertTrue($call['replace']);
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'staging.push'"));
    }

    public function testAWebsiteWithDatabasesIsNotOfferedAStagingCopy(): void
    {
        $this->db->run("INSERT INTO databases (website_id, name, created_at) VALUES (?, 'shop_db', '2026-01-01')", [$this->siteId]);
        self::assertStringContainsString('has databases', $this->request('GET', '/sites/' . $this->siteId . '/staging')->body());
        $this->post('/sites/' . $this->siteId . '/staging');
        self::assertSame(0, $this->calls('sites.clone_files'));
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM websites WHERE domain = 'staging.shop.test'"), 'no website is created for a refused copy');
    }

    public function testAnotherCustomersWebsiteCannotBeCopied(): void
    {
        $this->seedUser('mallory', 'customer');
        $this->login('mallory');
        $this->post('/sites/' . $this->siteId . '/staging');
        self::assertSame(0, $this->calls('sites.clone_files'));
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM websites WHERE domain = 'staging.shop.test'"));
    }

    public function testWhenTheAgentRefusesNoEmptyStagingWebsiteIsLeftBehind(): void
    {
        $this->agent->succeed('sites.delete', ['removed' => true]);
        $this->agent->fail('sites.clone_files', 422, 'failed', 'This website keeps database settings in its files (wp-config.php), so a files-only copy would keep using the live database.');
        $this->post('/sites/' . $this->siteId . '/staging');
        self::assertStringContainsString('database settings', (string) $this->flash('error'));
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM websites WHERE domain = 'staging.shop.test'"));
    }
}
