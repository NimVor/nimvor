<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Repositories\UserRepository;
use NimVor\Services\ApiTokenService;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** GET /api/v1/usage/accounts: the figures the panel shows and enforces, for a billing system. */
final class AccountUsageApiTest extends HttpTestCase
{
    private Connection $db;
    private int $admin;
    private int $reseller;
    private int $mine;
    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->app->container->get(Connection::class);
        $this->admin = $this->seedUser('admin', 'admin');
        $this->reseller = $this->seedUser('resell', 'reseller');
        $this->mine = $this->seedUser('mine', 'customer');
        $this->other = $this->seedUser('other', 'customer');
        $this->db->run('UPDATE users SET parent_id = ? WHERE id = ?', [$this->reseller, $this->mine]);
        $this->db->run("INSERT INTO plans (name, disk_quota_mb, bandwidth_mb, max_websites, created_at, updated_at) VALUES ('Small', 100, 5000, 3, 'x', 'x')");
        $plan = (int) $this->db->scalar('SELECT id FROM plans');
        $this->db->run('UPDATE users SET plan_id = ? WHERE id IN (?, ?)', [$plan, $this->mine, $this->other]);
        $this->agent->succeedAny();
        $sites = $this->app->container->get(WebsiteService::class);
        $users = $this->app->container->get(UserRepository::class);
        $site = $sites->create(['domain' => 'mine.test', 'kind' => 'static'], (array) $users->find($this->mine));
        $sites->create(['domain' => 'other.test', 'kind' => 'static'], (array) $users->find($this->other));
        $this->db->run("INSERT OR REPLACE INTO website_usage (website_id, bytes, files, measured_at) VALUES (?, ?, 10, 'x')", [$site, 52 * 1048576]);
    }

    private function api(string $path, int $as, string $ability = 'write'): Response
    {
        $token = $this->app->container->get(ApiTokenService::class)->create($as, ['name' => 't' . bin2hex(random_bytes(2)), 'ability' => $ability, 'all_scopes' => '1', 'expires_days' => 30]);
        [$p, $q] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($q, $query);
        return $this->app->handle(new Request('GET', $p, $query, [], ['REMOTE_ADDR' => '192.0.2.50'], ['authorization' => 'Bearer ' . $token]));
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(Response $r): array
    {
        $out = [];
        foreach ((array) ((array) json_decode($r->body(), true))['data'] as $row) {
            $out[(string) $row['username']] = $row;
        }
        return $out;
    }

    public function testAnAdministratorSeesEveryHostingAccountWithDiskAndBandwidthAgainstThePlan(): void
    {
        $res = $this->api('/api/v1/usage/accounts', $this->admin, 'read');
        self::assertSame(200, $res->status(), $res->body());
        $rows = $this->rows($res);
        self::assertArrayNotHasKey('admin', $rows, 'administrators are not hosting accounts');
        self::assertEqualsCanonicalizing(['mine', 'other', 'resell'], array_keys($rows));
        $u = $rows['mine']['usage'];
        self::assertSame(['used' => 52, 'limit' => 100], $u['disk'], 'disk in MB against the plan');
        self::assertSame(5000, $u['bandwidth']['limit']);
        self::assertSame(0, $u['bandwidth']['used']);
        self::assertSame(['used' => 1, 'limit' => 3], $u['websites']);
        self::assertSame('Small', $rows['mine']['plan_name']);
        self::assertSame(0, $rows['other']['usage']['disk']['used'], 'another account\'s figures are its own');
    }

    public function testOneAccountCanBeAsked(): void
    {
        $rows = $this->rows($this->api('/api/v1/usage/accounts?user_id=' . $this->mine, $this->admin));
        self::assertSame(['mine'], array_keys($rows));
        self::assertSame(404, $this->api('/api/v1/usage/accounts?user_id=9999', $this->admin)->status());
        self::assertSame(404, $this->api('/api/v1/usage/accounts?user_id=' . $this->admin, $this->admin)->status(), 'an administrator is not an account');
    }

    public function testAResellerSeesOnlyTheirOwnCustomers(): void
    {
        $rows = $this->rows($this->api('/api/v1/usage/accounts', $this->reseller));
        self::assertSame(['mine'], array_keys($rows));
        self::assertSame(404, $this->api('/api/v1/usage/accounts?user_id=' . $this->other, $this->reseller)->status(), 'not their customer');
    }

    public function testTheFiguresAreTheOnesThePanelShows(): void
    {
        $shown = $this->app->container->get(\NimVor\Services\PlanLimits::class)->usage($this->mine);
        $api = $this->rows($this->api('/api/v1/usage/accounts', $this->admin))['mine']['usage'];
        foreach ($shown as $row) {
            self::assertSame($row['used'], $api[$row['key']]['used'], $row['key']);
            self::assertSame($row['limit'], $api[$row['key']]['limit'], $row['key']);
        }
    }
}
