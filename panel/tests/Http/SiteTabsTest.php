<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;
use NimVor\View\SiteMenu;
use NimVor\View\View;

/** Pages that belong together are tabs of one menu entry: Security, Settings, Cache manager. */
final class SiteTabsTest extends HttpTestCase
{
    private int $siteId;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->db = $this->app->container->get(Connection::class);
        $this->siteId = $this->app->container->get(WebsiteService::class)->create(['domain' => 'shop.test', 'kind' => 'php', 'php_version' => '8.3'], (array) $this->app->container->get(UserRepository::class)->find($admin));
    }

    private function base(): string
    {
        return '/sites/' . $this->siteId;
    }

    /** @return list<string> the tab labels of the strip on a page, in order */
    private function tabs(string $path): array
    {
        $body = $this->request('GET', $this->base() . $path)->body();
        self::assertSame(1, preg_match('#<div class="nim-subtabs mb-3"[^>]*>(.*?)</div>#s', $body, $m), 'no tab strip on ' . $path);
        preg_match_all('#<a href="[^"]+"[^>]*>([^<]+)</a>#', $m[1], $l);
        return array_map('html_entity_decode', $l[1]);
    }

    public function testSecurityPagesAreTabsOfOneEntryAndSecurityHeadersJoinedThem(): void
    {
        $want = ['Security', 'Web firewall', 'Traffic protection', 'IP, browser & URL lists', 'Country restrictions', 'Security headers'];
        foreach (['/security', '/firewall', '/traffic', '/access-lists', '/countries', '/web-policy'] as $page) {
            self::assertSame($want, $this->tabs($page), $page);
        }
        $view = $this->app->container->get(View::class);
        $site = (array) $this->app->container->get(\NimVor\Repositories\WebsiteRepository::class)->find(1, $this->siteId, null);
        $menu = array_column(SiteMenu::items($view, $site), 'label');
        self::assertContains('Security', $menu);
        foreach (['Web firewall', 'Traffic protection', 'IP, browser & URL lists', 'Country restrictions', 'Security headers', 'Manual settings', 'Memcached', 'Redis browser', 'Cache settings'] as $gone) {
            self::assertNotContains($gone, $menu, $gone . ' is a tab, not a menu entry');
        }
        // The pages still resolve, so links and tiles that name them keep working.
        self::assertNotNull(SiteMenu::url($view, $site, 'firewall'));
        self::assertSame('security', SiteMenu::leaderOf('countries'));
    }

    public function testSettingsAndManualSettingsAreTwoTabs(): void
    {
        self::assertSame(['Settings', 'Manual settings'], $this->tabs('/settings'));
        self::assertSame(['Settings', 'Manual settings'], $this->tabs('/advanced'));
    }

    public function testCacheManagerHasRedisMemcachedAndCacheSettingsTabs(): void
    {
        $this->agent->succeed('redis.info', ['info' => ['tcp_port' => '6380'], 'acl_users' => ['default']]);
        $this->agent->succeed('memcached.status', ['installed' => true, 'active' => true, 'config' => ['port' => 11211]]);
        $want = ['Redis', 'Memcached', 'Cache settings'];
        self::assertSame($want, $this->tabs('/cache'));
        self::assertSame($want, $this->tabs('/memcached'));
        self::assertSame($want, $this->tabs('/cache-settings'));

        $redis = $this->request('GET', $this->base() . '/cache')->body();
        foreach (['127.0.0.1', '6380', 'Create my Redis user', 'Open Redis browser', 'href="' . $this->base() . '/redis"'] as $s) {
            self::assertStringContainsString($s, $redis, $s);
        }
        $memcached = $this->request('GET', $this->base() . '/memcached')->body();
        foreach (['127.0.0.1', '11211', 'None (local connections only)'] as $s) {
            self::assertStringContainsString($s, $memcached, $s);
        }
        // The old separate Redis and Memcached cards are gone from the website's dashboard.
        $dash = $this->request('GET', $this->base())->body();
        self::assertStringNotContainsString('data-nim-tile="redis"', $dash);
        self::assertStringNotContainsString('data-nim-tile="memcached"', $dash);
        self::assertStringContainsString('data-nim-tile="cache manager"', $dash);
    }

    public function testTheWebsiteOwnerGetsTheirOwnRedisUserAndSeesItsPasswordOnce(): void
    {
        $this->agent->succeed('redis.info', ['info' => ['tcp_port' => '6379'], 'acl_users' => ['default']]);
        $this->agent->succeed('redis.acl_set', ['ok' => true]);
        $this->post($this->base() . '/cache/redis-credentials');
        $call = $this->lastCall('redis.acl_set');
        self::assertSame(strtolower((string) $this->db->scalar('SELECT system_user FROM websites WHERE id = ?', [$this->siteId])), $call['user']);
        self::assertStringEndsWith(':', $call['prefix']);
        $secret = (array) $this->flash('secret');
        self::assertSame($call['password'], $secret['password']);
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'redis.acl_set'"));
        self::assertStringNotContainsString($call['password'], (string) json_encode($this->db->fetchAll('SELECT * FROM audit_logs')));
    }

    public function testAnotherCustomerCannotCreateRedisCredentialsForThisWebsite(): void
    {
        $this->seedUser('mallory', 'customer');
        $this->login('mallory');
        $this->agent->succeed('redis.acl_set', ['ok' => true]);
        $this->post($this->base() . '/cache/redis-credentials');
        self::assertSame(0, $this->calls('redis.acl_set'));
    }
}
