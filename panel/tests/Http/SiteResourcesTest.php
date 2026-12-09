<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\ArraySession;
use NimVor\Services\ApiTokenService;
use NimVor\Services\SiteResourceService;
use NimVor\Tests\Support\HttpTestCase;

/** Website resource monitoring: what is recorded, what is not, how it is aggregated and who may see it. */
final class SiteResourcesTest extends HttpTestCase
{
    private Connection $db;
    private int $shop;
    private int $blog;
    private int $adminId;
    private const T0 = 1_800_000_000; // a multiple of 3600

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->seedUser('admin', 'admin');
        $cust = $this->seedUser('cust', 'customer');
        $other = $this->seedUser('other', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        foreach ([['shop.test', $cust], ['blog.test', $other]] as [$d, $o]) {
            $this->db->run("INSERT INTO websites (server_id, domain, kind, php_version, root, document_root, system_user, owner_id, status, created_at, updated_at) VALUES (1, ?, 'php', '8.3', ?, ?, ?, ?, 'active', 'x', 'x')", [$d, '/h/' . $d, '/h/' . $d . '/p', 'u' . $o, $o]);
        }
        $this->shop = (int) $this->db->scalar("SELECT id FROM websites WHERE domain = 'shop.test'");
        $this->blog = (int) $this->db->scalar("SELECT id FROM websites WHERE domain = 'blog.test'");
        $this->db->run('UPDATE websites SET php_settings = ? WHERE id = ?', ['{"max_children":4}', $this->shop]);
    }

    private function svc(): SiteResourceService
    {
        return $this->app->container->get(SiteResourceService::class);
    }

    /** @param list<array<string, mixed>> $sites @param list<array<string, mixed>> $accounts */
    private function answer(float $interval, array $sites, array $accounts = []): void
    {
        $this->agent->succeed('sites.metrics', ['taken_at' => 0, 'interval_seconds' => $interval, 'cgroup_v2' => true, 'sites' => $sites, 'accounts' => $accounts]);
    }

    /** @return array<string, mixed> */
    private static function php(int $workers, int $mem, float $cpu, int $rb = 0, int $wb = 0): array
    {
        return ['workers' => $workers, 'memory_bytes' => $mem, 'memory_kind' => 'pss', 'cpu_seconds' => $cpu, 'read_bytes' => $rb, 'write_bytes' => $wb, 'workers_exited' => 0, 'workers_started' => 0];
    }

    /** @return array<string, mixed> */
    private static function web(int $req, int $s4, int $s5, int $bytes): array
    {
        return ['requests' => $req, 'status_2xx' => $req - $s4 - $s5, 'status_3xx' => 0, 'status_4xx' => $s4, 'status_5xx' => $s5, 'bytes_sent' => $bytes];
    }

    /** @param array<string, int> $o @return array<string, mixed> */
    private static function slice(array $o = []): array
    {
        return ['account' => 'acct1', 'users' => ['u1'], 'limits' => ['cpu_percent' => 100, 'memory_mb' => 512, 'tasks_max' => 100],
            'usage' => ['active' => true, 'memory_bytes' => 100 << 20, 'tasks' => 10, 'cpu_usage_usec' => 1_000_000, 'cpu_throttled_usec' => 0, 'cpu_nr_throttled' => 0, 'memory_high_events' => 0, 'memory_max_events' => 0, 'oom_kills' => 0,
                'memory_peak_known' => true, 'memory_peak_bytes' => 200 << 20, 'io_read_bytes' => 0, 'io_write_bytes' => 0, 'io_read_ops' => 0, 'io_write_ops' => 0] + [] ] + [];
    }

    public function testTheFirstSampleStartsCountersAndRatesFollow(): void
    {
        $this->answer(0, [['domain' => 'shop.test', 'user' => 'u1', 'account' => 'acct1', 'php' => self::php(3, 90 << 20, 0)]]);
        $this->svc()->collect(self::T0);
        $row = $this->db->fetch('SELECT * FROM site_metric_samples WHERE website_id = ?', [$this->shop]);
        self::assertSame(3, (int) $row['workers']);
        self::assertSame(90 << 20, (int) $row['mem_bytes']);
        foreach (['cpu_s', 'read_b', 'write_b', 'req', 's4', 's5', 'bytes_sent'] as $c) {
            self::assertNull($row[$c], $c . ' has no rate on the first sample: NULL, not zero');
        }
        $this->answer(60, [['domain' => 'shop.test', 'user' => 'u1', 'account' => 'acct1', 'php' => self::php(2, 80 << 20, 6.0, 6000, 12000), 'web' => self::web(120, 10, 2, 600000)]]);
        $this->svc()->collect(self::T0 + 60);
        $row = $this->db->fetch('SELECT * FROM site_metric_samples WHERE website_id = ? ORDER BY taken_at DESC LIMIT 1', [$this->shop]);
        self::assertEquals([6.0, 6000, 12000, 120, 10, 2, 600000], [$row['cpu_s'], $row['read_b'], $row['write_b'], $row['req'], $row['s4'], $row['s5'], $row['bytes_sent']]);
    }

    public function testASiteWithNothingMeasuredGetsNoRowAndForeignDomainsAreIgnored(): void
    {
        $this->answer(60, [['domain' => 'shop.test'], ['domain' => 'unknown.test', 'php' => self::php(1, 1, 1)]]);
        $this->svc()->collect(self::T0);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM site_metric_samples'));
    }

    public function testAnOldAgentIsHandledGracefully(): void
    {
        $this->agent->fail('sites.metrics', 400, 'unknown_action', 'Unknown action sites.metrics');
        $lines = $this->svc()->collect(self::T0);
        self::assertStringContainsString('not collected', implode(' ', $lines));
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM site_metric_samples'));
    }

    public function testSeriesAggregatesFromRealSamples(): void
    {
        foreach ([[0, 0.0], [60, 6.0], [120, 3.0]] as [$dt, $cpu]) {
            $this->answer($dt === 0 ? 0 : 60, [['domain' => 'shop.test', 'account' => 'a', 'php' => self::php(2, 100 << 20, $cpu, 1000, 2000), 'web' => $dt === 0 ? null : self::web(60, 6, 0, 30000)]]);
            $this->svc()->collect(self::T0 + $dt);
        }
        $pts = $this->svc()->series($this->shop, '1h', self::T0 + 130);
        self::assertNotEmpty($pts);
        $sum = static fn (string $k): float => array_sum(array_map(static fn (array $p): float => (float) ($p[$k] ?? 0), $pts));
        // 9 CPU seconds over 120 s of measured interval = 7.5% of a core (the first sample has no rate and is not counted as 0).
        $cpuSeconds = $sum('cpu_seconds');
        self::assertEqualsWithDelta(9.0, $cpuSeconds, 0.01);
        $withCpu = array_values(array_filter($pts, static fn (array $p): bool => $p['cpu'] !== null));
        self::assertEqualsWithDelta(7.5, array_sum(array_column($withCpu, 'cpu')) / count($withCpu), 1.0);
        $first = $pts[0];
        self::assertNull($first['rpm'], 'no requests were measured in the first sample: a gap');
        self::assertSame(100 << 20, $first['mem']);
        $last = end($pts);
        self::assertEqualsWithDelta(60.0, (float) $last['rpm'], 0.5, '60 requests in 60 s of log = 60 per minute');
        self::assertEqualsWithDelta(500.0, (float) $last['bw_out'], 1.0);
        self::assertEqualsWithDelta(6.0, (float) $last['e4'], 0.1);
    }

    public function testHourlyRollupsAndRetention(): void
    {
        foreach ([0, 60, 120] as $dt) {
            $this->answer($dt === 0 ? 0 : 60, [['domain' => 'shop.test', 'php' => self::php(2, 100 << 20, 6.0), 'web' => self::web(60, 0, 0, 1000)]]);
            $this->svc()->collect(self::T0 + $dt);
        }
        $h = $this->db->fetch('SELECT * FROM site_metric_hourly WHERE website_id = ?', [$this->shop]);
        self::assertSame(self::T0, (int) $h['bucket']);
        self::assertEqualsWithDelta(12.0, (float) $h['cpu_s'], 0.001);
        self::assertEqualsWithDelta(120.0, (float) $h['secs_php'], 0.001);
        self::assertSame(120, (int) $h['req']);
        $pts = $this->svc()->series($this->shop, '7d', self::T0 + 3600);
        self::assertEqualsWithDelta(10.0, (float) end($pts)['cpu'], 0.01, '12 CPU seconds over 120 s measured');
        // Retention: raw samples go after resource_raw_days, roll-ups after resource_hourly_days.
        $this->svc()->prune(self::T0 + 4 * 86400);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM site_metric_samples'));
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM site_metric_hourly'));
        $this->svc()->prune(self::T0 + 100 * 86400);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM site_metric_hourly'));
    }

    public function testFaultsAreLimitsActuallyHitAndWarningsAreThresholds(): void
    {
        $sites = [['domain' => 'shop.test', 'account' => 'acct1', 'php' => self::php(1, 1 << 20, 0)]];
        $a = self::slice();
        $this->answer(0, $sites, [$a]);
        $this->svc()->collect(self::T0);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM site_resource_events'), 'a quiet account records nothing');

        // 60 s later: the kernel throttled CPU, the memory limit was reached twice, a process was killed; memory is at 95% of its limit.
        $a['usage'] = ['cpu_usage_usec' => 61_000_000, 'cpu_throttled_usec' => 2_000_000, 'cpu_nr_throttled' => 15, 'memory_max_events' => 2, 'oom_kills' => 1, 'memory_bytes' => 490 << 20, 'tasks' => 10] + $a['usage'];
        $this->answer(60, $sites, [$a]);
        $this->svc()->collect(self::T0 + 60);
        $ev = $this->db->fetchAll('SELECT kind, severity, occurrences FROM site_resource_events ORDER BY kind');
        $by = array_column($ev, 'severity', 'kind');
        self::assertSame('fault', $by['cpu_throttled']);
        self::assertSame('fault', $by['memory_limit']);
        self::assertSame('fault', $by['oom_kill']);
        self::assertSame('warning', $by['memory_near_limit'], 'crossing 90% is a warning, nothing was cut off');
        self::assertSame('warning', $by['cpu_near_limit'] ?? 'warning');

        // The same fault again within 15 minutes is the same event.
        $a['usage'] = ['cpu_usage_usec' => 62_000_000, 'cpu_nr_throttled' => 20] + $a['usage'];
        $this->answer(60, $sites, [$a]);
        $this->svc()->collect(self::T0 + 120);
        self::assertSame(2, (int) $this->db->scalar("SELECT occurrences FROM site_resource_events WHERE kind = 'cpu_throttled'"));

        // A counter that went backwards (the slice was recreated) yields no deltas and no fault.
        $before = (int) $this->db->scalar('SELECT COUNT(*) FROM site_resource_events');
        $a['usage'] = ['cpu_usage_usec' => 1000, 'cpu_nr_throttled' => 1, 'memory_bytes' => 10 << 20] + $a['usage'];
        $this->answer(60, $sites, [$a]);
        $this->svc()->collect(self::T0 + 180);
        self::assertSame($before, (int) $this->db->scalar('SELECT COUNT(*) FROM site_resource_events'));
        $last = $this->db->fetch('SELECT * FROM account_metric_samples ORDER BY id DESC LIMIT 1');
        self::assertNull($last['nr_throttled']);

        // An account without a slice (no limits) records nothing.
        $none = ['account' => 'acct9', 'users' => [], 'limits' => [], 'usage' => ['active' => false]];
        $this->answer(60, $sites, [$none]);
        $this->svc()->collect(self::T0 + 240);
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM account_metric_samples WHERE account = 'acct9'"));
    }

    public function testTheRankingSortsFiltersAndIsScopedToTheOwner(): void
    {
        foreach ([0, 60] as $dt) {
            $this->answer($dt === 0 ? 0 : 60, [
                ['domain' => 'shop.test', 'account' => 'acct1', 'php' => self::php(2, 300 << 20, $dt === 0 ? 0 : 30.0, 0, 5000), 'web' => $dt === 0 ? null : self::web(100, 5, 3, 900000)],
                ['domain' => 'blog.test', 'account' => 'acct2', 'php' => self::php(1, 50 << 20, $dt === 0 ? 0 : 3.0), 'web' => $dt === 0 ? null : self::web(1000, 0, 0, 100)],
            ]);
            $this->svc()->collect(self::T0 + $dt);
        }
        $admin = ['id' => $this->adminId, 'role_scope' => 'all'];
        $r = $this->svc()->ranking($admin, '24h', 'cpu', [], 100, self::T0 + 3600);
        self::assertSame(['shop.test', 'blog.test'], array_column($r, 'domain'));
        self::assertEqualsWithDelta(50.0, (float) $r[0]['cpu'], 0.1);
        self::assertSame(['blog.test', 'shop.test'], array_column($this->svc()->ranking($admin, '24h', 'requests', [], 100, self::T0 + 3600), 'domain'));
        self::assertSame(['shop.test', 'blog.test'], array_column($this->svc()->ranking($admin, '24h', 'errors', [], 100, self::T0 + 3600), 'domain'));
        self::assertSame(['blog.test'], array_column($this->svc()->ranking($admin, '24h', 'cpu', ['q' => 'blo'], 100, self::T0 + 3600), 'domain'));
        self::assertSame(['shop.test', 'blog.test'], array_column($this->svc()->ranking($admin, '1h', 'memory', [], 100, self::T0 + 600), 'domain'));
        self::assertSame([], $this->svc()->ranking($admin, '24h', 'cpu', ['faults' => true], 100, self::T0 + 3600), 'no faults were recorded');
        // The owner of one website sees only that website.
        $custId = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'cust'");
        $mine = $this->svc()->ranking(['id' => $custId, 'role_scope' => 'own'], '24h', 'cpu', [], 100, self::T0 + 3600);
        self::assertSame(['shop.test'], array_column($mine, 'domain'));
        // An unknown sort key falls back to CPU instead of reaching the SQL.
        self::assertCount(2, $this->svc()->ranking($admin, '24h', "cpu; DROP TABLE websites", [], 100, self::T0 + 3600));
    }

    private function switchTo(string $who): void
    {
        $this->session = new ArraySession();
        $this->app = $this->makeApp();
        $this->login($who);
    }

    public function testAccountsAddUpTheirWebsitesAndKeepOthersApart(): void
    {
        $cust = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'cust'");
        $other = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'other'");
        $this->db->run("INSERT INTO websites (server_id, domain, kind, php_version, root, document_root, system_user, owner_id, status, created_at, updated_at) VALUES (1, 'shop2.test', 'php', '8.3', '/h/s2', '/h/s2/p', 'u', ?, 'active', 'x', 'x')", [$cust]);
        $acct = 'acct' . $cust;
        $sites = [
            ['domain' => 'shop.test', 'account' => $acct, 'php' => self::php(1, 100 << 20, 0), 'web' => self::web(0, 0, 0, 0)],
            ['domain' => 'shop2.test', 'account' => $acct, 'php' => self::php(1, 50 << 20, 0), 'web' => self::web(0, 0, 0, 0)],
            ['domain' => 'blog.test', 'account' => 'acct' . $other, 'php' => self::php(1, 10 << 20, 0), 'web' => self::web(0, 0, 0, 0)],
        ];
        $this->answer(0, $sites);
        $this->svc()->collect(self::T0);
        $sites = [
            ['domain' => 'shop.test', 'account' => $acct, 'php' => self::php(1, 100 << 20, 6.0), 'web' => self::web(30, 1, 2, 300)],
            ['domain' => 'shop2.test', 'account' => $acct, 'php' => self::php(1, 50 << 20, 3.0), 'web' => self::web(10, 0, 0, 100)],
            ['domain' => 'blog.test', 'account' => 'acct' . $other, 'php' => self::php(1, 10 << 20, 1.0), 'web' => self::web(5, 0, 0, 50)],
        ];
        $this->answer(60, $sites);
        $this->svc()->collect(self::T0 + 60);

        $rows = $this->svc()->accounts(['role' => 'admin', 'id' => $this->adminId], '1h', 'cpu', [], 100, self::T0 + 120);
        self::assertCount(2, $rows);
        self::assertSame('cust', $rows[0]['username'], 'the account that used the most CPU first');
        self::assertSame(2, $rows[0]['websites']);
        self::assertEqualsWithDelta(15.0, $rows[0]['cpu'], 0.2, '(6 + 3) s of CPU over 60 s');
        self::assertSame(40, $rows[0]['requests']);
        self::assertSame(3, $rows[0]['errors']);
        self::assertSame(150 << 20, $rows[0]['mem_max'], 'memory adds up across the account');
        self::assertFalse($rows[0]['has_slice']);

        $mine = $this->svc()->ranking(['role_scope' => 'all'], '1h', 'cpu', ['owner' => $cust], 100, self::T0 + 120);
        self::assertEqualsCanonicalizing(['shop.test', 'shop2.test'], array_column($mine, 'domain'), 'an account page lists only its own websites');

        $series = $this->svc()->accountTotals($cust, '1h', self::T0 + 120);
        self::assertNotEmpty($series);
        $last = end($series);
        self::assertEqualsWithDelta(15.0, $last['cpu'], 0.2);
        self::assertEqualsWithDelta(40.0, $last['rpm'], 0.5, 'both websites share one pass, so their wall time is counted once');
    }

    public function testAccountPagesAreProtectedPerOwner(): void
    {
        $cust = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'cust'");
        $other = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'other'");
        $this->answer(60, [['domain' => 'shop.test', 'account' => 'acct' . $cust, 'php' => self::php(2, 100 << 20, 3.0), 'web' => self::web(10, 0, 0, 10)],
                           ['domain' => 'blog.test', 'account' => 'acct' . $other, 'php' => self::php(1, 10 << 20, 1.0), 'web' => self::web(1, 0, 0, 1)]]);
        $this->svc()->collect(time());
        $this->switchTo('cust');
        $list = $this->request('GET', '/resources/accounts');
        self::assertSame(200, $list->status());
        self::assertStringContainsString('cust', $list->body());
        self::assertStringNotContainsString('/resources/accounts/' . $other, $list->body(), 'another customer is not listed');
        $page = $this->request('GET', '/resources/accounts/' . $cust);
        self::assertSame(200, $page->status());
        foreach (['data-metric="site_cpu"', 'Websites of this account', 'Faults and warnings'] as $want) {
            self::assertStringContainsString($want, $page->body(), $want);
        }
        self::assertSame(404, $this->request('GET', '/resources/accounts/' . $other)->status());
        self::assertSame(404, $this->request('GET', '/resources/accounts/' . $other . '/series')->status());
        $json = json_decode($this->request('GET', '/resources/accounts/' . $cust . '/series', [], [], '', ['range' => '1h'])->body(), true);
        self::assertTrue($json['success']);
    }

    public function testFaultsOfAnAccountAreCountedOnceNotPerWebsite(): void
    {
        $cust = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'cust'");
        $this->db->run("INSERT INTO websites (server_id, domain, kind, php_version, root, document_root, system_user, owner_id, status, created_at, updated_at) VALUES (1, 'shop2.test', 'php', '8.3', '/h/s2', '/h/s2/p', 'u', ?, 'active', 'x', 'x')", [$cust]);
        $acct = 'acct' . $cust;
        $sites = [['domain' => 'shop.test', 'account' => $acct, 'php' => self::php(1, 1 << 20, 0)], ['domain' => 'shop2.test', 'account' => $acct, 'php' => self::php(1, 1 << 20, 0)]];
        $a = ['account' => $acct] + self::slice();
        $this->answer(0, $sites, [$a]);
        $this->svc()->collect(self::T0);
        $a['usage'] = ['cpu_usage_usec' => 61_000_000, 'cpu_throttled_usec' => 2_000_000, 'cpu_nr_throttled' => 15] + $a['usage'];
        $this->answer(60, $sites, [$a]);
        $this->svc()->collect(self::T0 + 60);
        $rows = $this->svc()->accounts(['role' => 'admin', 'id' => $this->adminId], '1h', 'faults', [], 100, self::T0 + 120);
        self::assertSame(1, $rows[0]['faults'], 'one throttling event of the account, not two');
        self::assertTrue($rows[0]['has_slice']);
        self::assertSame(100, $rows[0]['cpu_limit']);
        self::assertCount(1, $this->svc()->accounts(['role' => 'admin', 'id' => $this->adminId], '1h', 'cpu', ['faults' => true], 100, self::T0 + 120));
    }

    public function testPagesAreProtectedPerOwner(): void
    {
        $this->answer(60, [['domain' => 'shop.test', 'account' => 'acct1', 'php' => self::php(2, 100 << 20, 3.0), 'web' => self::web(10, 0, 0, 10)]]);
        $this->svc()->collect(time());
        $this->switchTo('cust');
        $page = $this->request('GET', '/sites/' . $this->shop . '/resources');
        self::assertSame(200, $page->status());
        foreach (['Resource usage', 'data-metric="site_cpu"', 'What is measured, and what is not', 'Faults and warnings', 'data-fixed-range="24h"'] as $want) {
            self::assertStringContainsString($want, $page->body(), $want);
        }
        self::assertSame(404, $this->request('GET', '/sites/' . $this->blog . '/resources')->status(), 'another customer\'s website');
        self::assertSame(404, $this->request('GET', '/sites/' . $this->blog . '/resources/series')->status());
        $series = json_decode($this->request('GET', '/sites/' . $this->shop . '/resources/series', [], [], '', ['range' => '1h'])->body(), true);
        self::assertTrue($series['success']);
        self::assertSame('1h', $series['range']);
        self::assertNotEmpty($series['points']);
        $rank = $this->request('GET', '/resources')->body();
        self::assertStringContainsString('shop.test', $rank);
        self::assertStringNotContainsString('blog.test', $rank, 'a customer sees only their own websites in the ranking');
    }

    public function testTheApiIsReadOnlyAndHonoursTheRange(): void
    {
        $this->answer(60, [['domain' => 'shop.test', 'account' => 'acct1', 'php' => self::php(2, 100 << 20, 3.0)]]);
        $this->svc()->collect(time());
        $token = $this->app->container->get(ApiTokenService::class)->create($this->adminId, ['name' => 'res', 'ability' => 'read', 'all_scopes' => '1', 'expires_days' => 30]);
        $call = fn (string $path): Response => $this->app->handle(new Request('GET', explode('?', $path)[0], (function () use ($path): array { parse_str(explode('?', $path)[1] ?? '', $q); return $q; })(), [], ['REMOTE_ADDR' => '192.0.2.50'], ['authorization' => 'Bearer ' . $token], ''));
        $res = $call('/api/v1/websites/' . $this->shop . '/resources?range=7d');
        self::assertSame(200, $res->status());
        $data = (array) json_decode($res->body(), true)['data'];
        self::assertSame('7d', $data['range']);
        self::assertSame('shop.test', $data['domain']);
        self::assertSame(404, $call('/api/v1/websites/99999/resources')->status());
        $rank = (array) json_decode($call('/api/v1/resources/ranking?sort=memory')->body(), true)['data'];
        self::assertSame('memory', $rank['sort']);
        self::assertNotEmpty($rank['websites']);
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private static function fpm(array $o = []): array
    {
        return $o + ['active' => 1, 'idle' => 2, 'total' => 3, 'queue' => 0, 'max_queue' => 0, 'max_active' => 2, 'start_time' => 1000, 'max_children_reached' => 0, 'slow_requests' => 0, 'accepted' => 30];
    }

    public function testPhpFpmStatusIsRecordedAndSaturationIsAFault(): void
    {
        $site = fn (array $fpm): array => [['domain' => 'shop.test', 'account' => '', 'php' => self::php(3, 90 << 20, 1.0) + ['fpm' => $fpm]]];
        // First sample: instants only, no deltas.
        $this->answer(0, $site(self::fpm(['max_children_reached' => null, 'slow_requests' => null, 'accepted' => null])));
        $this->svc()->collect(self::T0);
        $row = $this->db->fetch('SELECT * FROM site_metric_samples WHERE website_id = ?', [$this->shop]);
        self::assertSame([1, 2, 3, 0, 2], [(int) $row['fpm_active'], (int) $row['fpm_idle'], (int) $row['fpm_total'], (int) $row['fpm_queue'], (int) $row['fpm_max_active']]);
        self::assertNull($row['fpm_hits'], 'no delta on the first sample');
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM site_resource_events'));

        // The pool hit pm.max_children 3 times (limit 4 in the website's settings), 2 requests wait, all 4 workers are busy.
        $this->answer(60, $site(self::fpm(['active' => 4, 'idle' => 0, 'total' => 4, 'queue' => 2, 'max_active' => 4, 'max_children_reached' => 3, 'slow_requests' => 1, 'accepted' => 25])));
        $this->svc()->collect(self::T0 + 60);
        $by = array_column($this->db->fetchAll('SELECT kind, severity, website_id FROM site_resource_events'), 'severity', 'kind');
        self::assertSame('fault', $by['fpm_max_children'], 'the limit was actually hit');
        self::assertSame('warning', $by['fpm_queue']);
        self::assertArrayNotHasKey('fpm_near_limit', $by, 'a hit is already a fault, not also a "nearly" warning');
        self::assertSame($this->shop, (int) $this->db->scalar("SELECT website_id FROM site_resource_events WHERE kind = 'fpm_max_children'"), 'a pool fault belongs to its website, not to an account');
        $row = $this->db->fetch('SELECT * FROM site_metric_samples WHERE website_id = ? ORDER BY taken_at DESC LIMIT 1', [$this->shop]);
        self::assertSame([3, 1, 25], [(int) $row['fpm_hits'], (int) $row['fpm_slow'], (int) $row['fpm_accepted']]);

        // Busy but not yet at the limit: a warning only.
        $this->answer(60, $site(self::fpm(['active' => 4, 'idle' => 0, 'total' => 4, 'max_children_reached' => 0, 'slow_requests' => 0, 'accepted' => 15])));
        $this->svc()->collect(self::T0 + 7200);
        self::assertSame('warning', $this->db->scalar("SELECT severity FROM site_resource_events WHERE kind = 'fpm_near_limit'"));

        // The site page and the ranking see the website's own events; the series carries the new keys.
        $events = $this->svc()->events($this->shop, '24h', 50, self::T0 + 7300);
        self::assertContains('fpm_max_children', array_column($events, 'kind'));
        $admin = ['id' => $this->adminId, 'role_scope' => 'all'];
        $rank = $this->svc()->ranking($admin, '24h', 'faults', [], 100, self::T0 + 7300);
        self::assertSame('shop.test', $rank[0]['domain']);
        self::assertSame(1, $rank[0]['faults']);
        $pts = $this->svc()->series($this->shop, '24h', self::T0 + 7300);
        self::assertSame(4, max(array_column($pts, 'fpm_active_max')));
        self::assertSame(2, max(array_column($pts, 'fpm_queue')));
        $h = $this->db->fetch('SELECT fpm_hits, fpm_active_max FROM site_metric_hourly WHERE website_id = ? AND bucket = ?', [$this->shop, self::T0]);
        self::assertSame([3, 4], [(int) $h['fpm_hits'], (int) $h['fpm_active_max']]);
    }

    public function testASiteWithoutStatusPageHasNullFpmColumns(): void
    {
        $this->answer(60, [['domain' => 'shop.test', 'php' => self::php(3, 90 << 20, 1.0)]]);
        $this->svc()->collect(self::T0);
        $row = $this->db->fetch('SELECT fpm_active, fpm_queue, fpm_hits FROM site_metric_samples');
        self::assertSame([null, null, null], array_values($row));
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM site_resource_events'));
        $pts = $this->svc()->series($this->shop, '1h', self::T0 + 100);
        self::assertNull($pts[0]['fpm_active'], 'a gap, not zero');
    }

    public function testOnlyAdministratorsSeeAndUseTheSwitch(): void
    {
        $this->agent->succeed('sites.fpm_status', ['enabled' => false, 'php_sites' => 2, 'with_status' => 0]);
        $this->agent->succeed('sites.fpm_status_set', ['enabled' => true, 'php_sites' => 2, 'with_status' => 1, 'skipped' => ['hand.test (pool file was changed by hand)']]);
        $this->login('admin');
        $page = $this->request('GET', '/resources/settings')->body();
        foreach (['PHP-FPM status', 'Switch on', 'name="enabled" value="1"', 'data-nim-confirm=', 'Off: the pools publish nothing'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        $this->post('/resources/fpm-status', ['enabled' => '1']);
        self::assertTrue($this->lastCall('sites.fpm_status_set')['enabled']);
        $flash = (string) $this->flash('success');
        self::assertStringContainsString('1 of 2 PHP websites', $flash);
        self::assertStringContainsString('hand.test', $flash, 'pools left alone are named');
        self::assertSame('success', $this->db->scalar("SELECT result FROM audit_logs WHERE action = 'resources.fpm_status'"));

        $this->switchTo('cust');
        self::assertStringNotContainsString('PHP-FPM status', $this->request('GET', '/resources')->body(), 'customers do not see the switch');
        self::assertSame(403, $this->request('GET', '/resources/settings')->status(), 'the Settings tab is for administrators');
        self::assertStringNotContainsString('>Settings<', $this->request('GET', '/resources')->body(), 'and customers are not shown the tab');
        $calls = $this->calls('sites.fpm_status_set');
        self::assertContains($this->post('/resources/fpm-status', ['enabled' => '1'])->status(), [302, 403]);
        self::assertSame($calls, $this->calls('sites.fpm_status_set'), 'a customer cannot change it');
    }

    public function testAnOldAgentHidesTheSwitch(): void
    {
        $this->agent->fail('sites.fpm_status', 400, 'unknown_action', 'Unknown action');
        $this->login('admin');
        self::assertStringNotContainsString('Switch on', $this->request('GET', '/resources/settings')->body());
    }

    public function testResponseTimesAreRecordedAveragedAndRanked(): void
    {
        $timed = fn (int $n, float $sum, float $max, int $slow1, int $slow3): array => self::web(60, 0, 0, 1000) + ['timing' => ['requests' => $n, 'seconds_total' => $sum, 'seconds_max' => $max, 'slow_over_1s' => $slow1, 'slow_over_3s' => $slow3]];
        foreach ([0, 60, 120] as $dt) {
            $this->answer($dt === 0 ? 0 : 60, [
                ['domain' => 'shop.test', 'php' => self::php(1, 1 << 20, 1.0), 'web' => $dt === 0 ? null : $timed(100, 50.0, 4.2, 10, 2)],
                ['domain' => 'blog.test', 'php' => self::php(1, 1 << 20, 1.0), 'web' => $dt === 0 ? null : self::web(60, 0, 0, 1000)],
            ]);
            $this->svc()->collect(self::T0 + $dt);
        }
        $row = $this->db->fetch('SELECT rt_n, rt_sum, rt_max, rt_slow1, rt_slow3 FROM site_metric_samples WHERE website_id = ? ORDER BY taken_at DESC LIMIT 1', [$this->shop]);
        self::assertEquals([100, 50.0, 4.2, 10, 2], array_values($row));
        self::assertNull($this->db->fetch('SELECT rt_n FROM site_metric_samples WHERE website_id = ? ORDER BY taken_at DESC LIMIT 1', [$this->blog])['rt_n'], 'no timing log: NULL, not zero');
        $pts = $this->svc()->series($this->shop, '1h', self::T0 + 130);
        $last = end($pts);
        self::assertEqualsWithDelta(500.0, (float) $last['rt_avg'], 0.1, '50 s over 100 responses = 500 ms');
        self::assertEquals(4200.0, $last['rt_max']);
        self::assertEqualsWithDelta(10.0, (float) $last['rt_slow'], 0.01, '10 of 100 over one second');
        $blogPts = $this->svc()->series($this->blog, '1h', self::T0 + 130);
        self::assertNull(end($blogPts)['rt_avg']);
        $h = $this->db->fetch('SELECT rt_n, rt_max FROM site_metric_hourly WHERE website_id = ? AND bucket = ?', [$this->shop, self::T0]);
        self::assertEquals([200, 4.2], array_values($h));
        $admin = ['id' => $this->adminId, 'role_scope' => 'all'];
        $rank = $this->svc()->ranking($admin, '24h', 'response', [], 100, self::T0 + 3600);
        self::assertSame('shop.test', $rank[0]['domain']);
        self::assertEqualsWithDelta(500.0, (float) $rank[0]['response_ms'], 0.1);
        self::assertNull($rank[1]['response_ms']);
    }

    public function testOnlyAdministratorsSeeAndUseTheResponseTimeSwitch(): void
    {
        $this->agent->succeed('sites.timing', ['enabled' => false, 'sites' => 3, 'with_log' => 0]);
        $this->agent->succeed('sites.timing_set', ['enabled' => true, 'sites' => 3, 'with_log' => 2, 'skipped' => ['hand.test (Nginx file was changed by hand)']]);
        $this->login('admin');
        $page = $this->request('GET', '/resources/settings')->body();
        foreach (['Response times', 'name="enabled" value="1"', 'the access log has no request time'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        $this->post('/resources/timing', ['enabled' => '1']);
        self::assertTrue($this->lastCall('sites.timing_set')['enabled']);
        $flash = (string) $this->flash('success');
        self::assertStringContainsString('2 of 3 websites', $flash);
        self::assertStringContainsString('hand.test', $flash);
        self::assertSame('success', $this->db->scalar("SELECT result FROM audit_logs WHERE action = 'resources.timing'"));
        $this->switchTo('cust');
        $calls = $this->calls('sites.timing_set');
        self::assertContains($this->post('/resources/timing', ['enabled' => '1'])->status(), [302, 403]);
        self::assertSame($calls, $this->calls('sites.timing_set'), 'a customer cannot change it');
        $site = $this->request('GET', '/sites/' . $this->shop . '/resources')->body();
        self::assertStringContainsString('data-metric="site_rt"', $site);
        self::assertStringContainsString('data-metric="site_slow"', $site);
    }

    public function testAnOldAgentHidesTheResponseTimeSwitch(): void
    {
        $this->agent->fail('sites.timing', 400, 'unknown_action', 'Unknown action');
        $this->login('admin');
        self::assertStringNotContainsString('Response times<', $this->request('GET', '/resources/settings')->body());
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private static function liveSlice(array $o = []): array
    {
        return array_replace(['account' => 'acct1', 'users' => ['u1'], 'limits' => ['cpu_percent' => 100, 'memory_mb' => 512, 'tasks_max' => 100],
            'usage' => ['active' => true, 'memory_bytes' => 100 << 20, 'tasks' => 10],
            'rates' => ['cpu_percent' => 40.0, 'throttled_periods' => 0, 'memory_max_events' => 0, 'oom_kills' => 0, 'io_read_bps' => 1000.0, 'io_write_bps' => 3000.0, 'read_iops' => 5.0, 'write_iops' => 7.0]], $o);
    }

    public function testTheLiveViewComputesRatesAndMarksLimitsHitOrNear(): void
    {
        $site = fn (string $d, array $php): array => ['domain' => $d, 'account' => 'acct1', 'php' => $php + self::php(2, 50 << 20, 5.0, 10000, 20000), 'web' => self::web(30, 0, 0, 100)];
        $this->answer(10, [$site('shop.test', self::php(2, 50 << 20, 5.0, 10000, 20000) + ['fpm' => self::fpm(['active' => 4, 'total' => 4])]), $site('blog.test', [])], [self::liveSlice()]);
        $admin = ['id' => $this->adminId, 'role_scope' => 'all'];
        $r = $this->svc()->live($admin);
        self::assertTrue($this->lastCall('sites.metrics')['live'], 'the live view uses its own collector');
        self::assertFalse($r['warming']);
        $by = array_column($r['rows'], null, 'domain');
        $shop = $by['shop.test'];
        self::assertSame(50.0, $shop['cpu'], '5 CPU seconds in 10 s = 50% of a core');
        self::assertSame(50 << 20, $shop['mem']);
        self::assertSame([1000, 2000], [$shop['read_bps'], $shop['write_bps']]);
        self::assertSame(180.0, $shop['rpm'], '30 requests in 10 s = 180 per minute');
        self::assertSame(12, $shop['iops'], 'IOPS are the account\'s');
        self::assertSame(4000, $shop['io_bps']);
        self::assertSame([19.5, 40.0, 40.0], [$shop['acct_mem_pct'], $shop['acct_cpu_pct'], $shop['acct_cpu']]);
        self::assertSame('limit', $shop['status'], 'all 4 PHP workers (the website\'s limit) are busy');
        self::assertContains('all 4 PHP workers are busy', $shop['reasons']);
        self::assertSame(2, $shop['shared'], 'two websites share the slice');
        self::assertNull($by['blog.test']['busy'], 'no PHP-FPM status: busy is not known');
        self::assertSame('ok', $by['blog.test']['status']);

        // CPU throttled in the interval: a fault for every website of the account. 95% of memory: near.
        $this->answer(10, [$site('blog.test', [])], [self::liveSlice(['rates' => ['cpu_percent' => 100.0, 'throttled_periods' => 12, 'memory_max_events' => 0, 'oom_kills' => 0, 'io_read_bps' => 0.0, 'io_write_bps' => 0.0, 'read_iops' => 0.0, 'write_iops' => 0.0]])]);
        $row = $this->svc()->live($admin)['rows'];
        self::assertSame('limit', array_column($row, null, 'domain')['blog.test']['status']);
        self::assertContains('CPU was throttled', array_column($row, null, 'domain')['blog.test']['reasons']);
        $this->answer(10, [$site('blog.test', [])], [self::liveSlice(['usage' => ['active' => true, 'memory_bytes' => 490 << 20, 'tasks' => 10]])]);
        $near = array_column($this->svc()->live($admin)['rows'], null, 'domain')['blog.test'];
        self::assertSame('near', $near['status']);
        self::assertContains('memory at 96% of the limit', $near['reasons']);

        // The first sample after a start has no rates: shown as not measured, and the page says it is warming up.
        $this->answer(0, [$site('blog.test', [])], [self::liveSlice(['rates' => null])]);
        $first = $this->svc()->live($admin);
        self::assertTrue($first['warming']);
        self::assertNull(array_column($first['rows'], null, 'domain')['blog.test']['cpu']);
    }

    public function testTheLivePageAndItsDataAreScopedToTheOwner(): void
    {
        $this->answer(10, [['domain' => 'shop.test', 'account' => 'acct1', 'php' => self::php(1, 1 << 20, 1.0)]], [self::liveSlice()]);
        $this->switchTo('cust');
        $page = $this->request('GET', '/resources/live');
        self::assertSame(200, $page->status());
        foreach (['data-res-live', 'data-res-every', 'Refresh now', 'Pause', 'Until next refresh', 'resources-live.js', 'Current usage'] as $want) {
            self::assertStringContainsString($want, $page->body(), $want);
        }
        $d = json_decode($this->request('GET', '/resources/live/data')->body(), true);
        self::assertTrue($d['success']);
        self::assertSame(['shop.test'], array_column($d['rows'], 'domain'), 'a customer sees only their own website');
        self::assertSame(['shop.test'], $this->lastCall('sites.metrics')['domains'], 'only their domains are even asked for');
        // An agent that does not answer is a clear message, not a broken page.
        $this->agent->fail('sites.metrics', 503, 'unavailable', 'The agent did not answer.');
        $res = $this->request('GET', '/resources/live/data');
        self::assertSame(503, $res->status());
        self::assertFalse(json_decode($res->body(), true)['success']);
    }

    public function testTheFaultsTableCountsFaultsAndWarningsPerResource(): void
    {
        $now = time();
        // Both websites are in acct1 (the slice is shared); the second also has its own PHP-FPM events.
        foreach ([$this->shop, $this->blog] as $wid) {
            $this->db->run("INSERT INTO site_metric_samples (server_id, website_id, taken_at, account, interval_s) VALUES (1, ?, ?, 'acct1', 60)", [$wid, $now]);
        }
        $ev = fn (string $kind, string $sev, int $n, ?int $site = null) => $this->db->run('INSERT INTO site_resource_events (server_id, account, website_id, kind, severity, first_at, last_at, occurrences, detail) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?)', ['acct1', $site, $kind, $sev, $now - 100, $now - 50, $n, 'x']);
        $ev('cpu_throttled', 'fault', 3);
        $ev('memory_near_limit', 'warning', 5);
        $ev('oom_kill', 'fault', 1);
        $ev('fpm_max_children', 'fault', 2, $this->blog);
        $ev('fpm_queue', 'warning', 4, $this->blog);
        $this->db->run("INSERT INTO site_resource_events (server_id, account, website_id, kind, severity, first_at, last_at, occurrences, detail) VALUES (1, 'acct1', NULL, 'cpu_throttled', 'fault', ?, ?, 9, 'old')", [$now - 90 * 86400, $now - 90 * 86400]);
        $admin = ['id' => $this->adminId, 'role_scope' => 'all'];
        $rows = array_column($this->svc()->faults($admin, '7d', [], $now), null, 'domain');
        self::assertSame(['fault' => 3, 'warning' => 0], $rows['shop.test']['cells']['cpu'], 'the old event is outside the period');
        self::assertSame(['fault' => 0, 'warning' => 5], $rows['shop.test']['cells']['memory']);
        self::assertSame(1, $rows['shop.test']['cells']['oom']['fault']);
        self::assertSame([4, 5], [$rows['shop.test']['faults'], $rows['shop.test']['warnings']], 'account events count for each website of the account');
        self::assertSame(['fault' => 2, 'warning' => 4], $rows['blog.test']['cells']['workers'], 'PHP worker events are the website\'s own');
        self::assertSame(0, $rows['shop.test']['cells']['workers']['fault'], 'and not the other website\'s');
        // Filters: faults only, approaching a limit only (warnings and no fault), search.
        self::assertCount(2, $this->svc()->faults($admin, '7d', ['mode' => 'faults'], $now));
        self::assertSame([], $this->svc()->faults($admin, '7d', ['mode' => 'near'], $now), 'both have faults');
        self::assertSame(['shop.test'], array_column($this->svc()->faults($admin, '7d', ['q' => 'sho'], $now), 'domain'));
        self::assertSame([], $this->svc()->faults($admin, '1h', ['mode' => 'faults'], $now + 7200), 'nothing in the last hour');
        // A customer sees only their own website.
        $custId = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'cust'");
        self::assertSame(['shop.test'], array_column($this->svc()->faults(['id' => $custId, 'role_scope' => 'own'], '7d', [], $now), 'domain'));
        // The page.
        $this->login('admin');
        $page = $this->request('GET', '/resources/faults', [], [], '', ['range' => '7d', 'mode' => 'faults'])->body();
        foreach (['Faults and warnings per website', '3 F', '5 W', '2 F', 'shop.test', 'Killed (memory)'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
    }

    public function testChartsCarryTheAccountsLimitsAndThereIsA4HourView(): void
    {
        $this->db->run("INSERT INTO site_metric_samples (server_id, website_id, taken_at, account, interval_s, cpu_s, mem_bytes, workers) VALUES (1, ?, ?, 'acct1', 60, 6, 1048576, 1)", [$this->shop, self::T0]);
        $this->db->run("INSERT INTO account_metric_samples (server_id, account, taken_at, interval_s, mem_limit_mb, cpu_limit_pct) VALUES (1, 'acct1', ?, 60, 512, 150)", [self::T0]);
        $pts = $this->svc()->series($this->shop, '4h', self::T0 + 600);
        self::assertSame('4h', SiteResourceService::range('4h'));
        self::assertNotEmpty($pts);
        self::assertSame([150, 512 << 20], [$pts[0]['cpu_limit'], $pts[0]['mem_limit']], 'the limit line is the account\'s limit');
        // A website whose account has no limits has no limit line.
        $this->db->run("INSERT INTO site_metric_samples (server_id, website_id, taken_at, account, interval_s, cpu_s, workers) VALUES (1, ?, ?, NULL, 60, 6, 1)", [$this->blog, self::T0]);
        self::assertNull($this->svc()->series($this->blog, '4h', self::T0 + 600)[0]['cpu_limit']);
        $this->login('admin');
        self::assertStringContainsString('4 hours', $this->request('GET', '/sites/' . $this->shop . '/resources')->body());
    }

    /** @param list<array<string, mixed>> $users */
    private function userStats(array $users, bool $enabled = true, bool $available = true): void
    {
        $this->agent->succeed('db.user_stats', ['available' => $available, 'enabled' => $enabled, 'users' => $users]);
    }

    public function testDatabaseActivityIsAttributedThroughTheWebsitesOwnDatabaseUsers(): void
    {
        $this->db->run("INSERT INTO database_users (server_id, owner_id, username, host, password_enc, created_at, website_id) VALUES (1, NULL, 'shop_u', 'localhost', '', 'x', ?), (1, NULL, 'orphan_u', 'localhost', '', 'x', NULL)", [$this->shop]);
        $stat = fn (int $q, float $busy, float $cpu, int $rows): array => ['user' => 'shop_u', 'connections' => 3, 'busy_seconds' => $busy, 'cpu_seconds' => $cpu, 'rows_read' => $rows, 'statements' => $q];
        $orphan = ['user' => 'orphan_u', 'statements' => 999, 'busy_seconds' => 99.0, 'cpu_seconds' => 9.0, 'rows_read' => 9, 'connections' => 1];
        $this->answer(0, [['domain' => 'shop.test', 'php' => self::php(1, 1 << 20, 0)]]);
        $this->userStats([$stat(1000, 10.0, 4.0, 5000), $orphan]);
        $this->svc()->collect(self::T0);
        self::assertNull($this->db->scalar('SELECT db_q FROM site_metric_samples WHERE website_id = ?', [$this->shop]), 'the first pass only notes the counters');
        // 60 s later: 600 more statements that ran 6 s in total, 1.5 s of CPU, 2000 rows read.
        $this->answer(60, [['domain' => 'shop.test', 'php' => self::php(1, 1 << 20, 1.0)]]);
        $this->userStats([$stat(1600, 16.0, 5.5, 7000), $orphan]);
        $this->svc()->collect(self::T0 + 60);
        $row = $this->db->fetch('SELECT db_q, db_busy, db_cpu, db_rows FROM site_metric_samples WHERE website_id = ? ORDER BY taken_at DESC LIMIT 1', [$this->shop]);
        self::assertEquals([600, 6.0, 1.5, 2000], array_values($row));
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM site_metric_samples WHERE website_id = ?', [$this->blog]), 'a database user of no website is attributed to none');
        $pts = $this->svc()->series($this->shop, '1h', self::T0 + 70);
        $last = end($pts);
        self::assertEqualsWithDelta(600.0, (float) $last['db_qpm'], 0.1, '600 statements in 60 s');
        self::assertEqualsWithDelta(10.0, (float) $last['db_avg_ms'], 0.01, '6 s over 600 statements');
        self::assertEqualsWithDelta(2.5, (float) $last['db_cpu'], 0.01);
        $rank = $this->svc()->ranking(['id' => $this->adminId, 'role_scope' => 'all'], '24h', 'database', [], 100, self::T0 + 3600);
        self::assertSame(600, $rank[0]['db_queries']);
        self::assertEqualsWithDelta(10.0, (float) $rank[0]['db_avg_ms'], 0.01);
        // The server restarted: the counters went backwards, so this pass adds nothing for the website.
        $this->answer(60, [['domain' => 'shop.test', 'php' => self::php(1, 1 << 20, 1.0)]]);
        $this->userStats([$stat(50, 0.5, 0.2, 100)]);
        $this->svc()->collect(self::T0 + 120);
        self::assertNull($this->db->scalar('SELECT db_q FROM site_metric_samples WHERE website_id = ? ORDER BY taken_at DESC LIMIT 1', [$this->shop]));
        // Statistics off (or MySQL): nothing is recorded.
        $this->userStats([$stat(9999, 1.0, 1.0, 1)], false);
        $this->svc()->collect(self::T0 + 180);
        self::assertNull($this->db->scalar('SELECT db_q FROM site_metric_samples WHERE website_id = ? ORDER BY taken_at DESC LIMIT 1', [$this->shop]));
    }

    public function testTheDatabaseSwitchGoesThroughTheServerSettingsAndIsAdminOnly(): void
    {
        $this->userStats([], false);
        $this->agent->succeed('db.server_settings', ['changed' => ['userstat'], 'applied' => ['userstat'], 'restart_needed' => []]);
        $this->login('admin');
        $page = $this->request('GET', '/resources/settings')->body();
        foreach (['Database activity per website', 'Switch on', 'Off: database activity is not recorded'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        $this->post('/resources/db-stats', ['enabled' => '1']);
        $call = $this->lastCall('db.server_settings');
        self::assertEquals(['userstat' => 'ON'], (array) $call['settings']);
        self::assertFalse($call['restart'], 'no restart: the setting is dynamic');
        self::assertSame('success', $this->db->scalar("SELECT result FROM audit_logs WHERE action = 'resources.dbstats'"));
        $this->switchTo('cust');
        $calls = $this->calls('db.server_settings');
        self::assertContains($this->post('/resources/db-stats', ['enabled' => '1'])->status(), [302, 403]);
        self::assertSame($calls, $this->calls('db.server_settings'));
        // MySQL has no per-user statistics: the switch is not offered.
        $this->userStats([], false, false);
        $this->switchTo('admin');
        self::assertStringNotContainsString('Database activity per website', $this->request('GET', '/resources/settings')->body());
        // The ranking itself no longer carries any switch.
        self::assertStringNotContainsString('Switch on', $this->request('GET', '/resources')->body());
    }

    public function testDiskWaitIsAWarningAndMentionsTheAccountsDiskLimits(): void
    {
        $sites = [['domain' => 'shop.test', 'account' => 'acct1', 'php' => self::php(1, 1 << 20, 0)]];
        $slice = fn (int $stall, array $lim = []): array => ['account' => 'acct1', 'users' => ['u1'], 'limits' => $lim + ['cpu_percent' => 100, 'memory_mb' => 512], 'usage' => ['active' => true, 'memory_bytes' => 1 << 20, 'tasks' => 1, 'cpu_usage_usec' => 1_000_000, 'pressure_known' => true, 'io_stall_usec' => $stall, 'cpu_stall_usec' => 0]];
        $this->answer(0, $sites, [$slice(0)]);
        $this->svc()->collect(self::T0);
        // 60 s later the account waited for the disk 18 s = 30% of the interval, and has a write limit.
        $this->answer(60, $sites, [$slice(18_000_000, ['io_write_mbps' => 10])]);
        $this->svc()->collect(self::T0 + 60);
        $ev = $this->db->fetch("SELECT severity, detail FROM site_resource_events WHERE kind = 'io_pressure'");
        self::assertSame('warning', $ev['severity'], 'disk contention is never called a fault: the kernel keeps no counter for limit throttling');
        self::assertStringContainsString('30%', $ev['detail']);
        self::assertStringContainsString('write 10 MB/s', $ev['detail']);
        self::assertEquals(30.0, $this->db->scalar('SELECT io_stall FROM account_metric_samples ORDER BY id DESC LIMIT 1'));
        // A quiet interval adds no event; a state without stall counters (older version) makes no difference.
        $before = (int) $this->db->scalar('SELECT COUNT(*) FROM site_resource_events');
        $this->answer(60, $sites, [$slice(18_500_000)]);
        $this->svc()->collect(self::T0 + 120);
        self::assertSame($before, (int) $this->db->scalar('SELECT COUNT(*) FROM site_resource_events'));
        $this->db->run("UPDATE account_metric_state SET counters = ? WHERE account = 'acct1'", [json_encode(['cpu' => 1000000, 'thr' => 0, 'nthr' => 0, 'high' => 0, 'max' => 0, 'oom' => 0, 'r' => 0, 'w' => 0, 'rios' => 0, 'wios' => 0])]);
        $this->answer(60, $sites, [$slice(900_000_000)]);
        $this->svc()->collect(self::T0 + 180);
        self::assertSame($before, (int) $this->db->scalar('SELECT COUNT(*) FROM site_resource_events'), 'no spike from a counter that had no previous value');
        // The faults table has a Disk wait column that counts it as a warning.
        $now = time();
        $this->db->run("INSERT INTO site_metric_samples (server_id, website_id, taken_at, account, interval_s) VALUES (1, ?, ?, 'acct1', 60)", [$this->shop, $now]);
        $this->db->run("UPDATE site_resource_events SET last_at = ? WHERE kind = 'io_pressure'", [$now]);
        $rows = array_column($this->svc()->faults(['id' => $this->adminId, 'role_scope' => 'all'], '24h', [], $now + 10), null, 'domain');
        self::assertSame(['fault' => 0, 'warning' => 1], $rows['shop.test']['cells']['io']);
    }

    public function testThePageSaysWhatIsMeasuredAndWhatIsNot(): void
    {
        $this->agent->succeed('sites.fpm_status', ['enabled' => false, 'php_sites' => 1, 'with_status' => 0]);
        $this->agent->succeed('sites.timing', ['enabled' => true, 'sites' => 1, 'with_log' => 1]);
        $this->userStats([], false);
        $this->db->run("INSERT INTO site_metric_samples (server_id, website_id, taken_at, account, interval_s, workers) VALUES (1, ?, ?, NULL, 60, 1)", [$this->shop, time()]);
        $this->switchTo('cust');
        $page = $this->request('GET', '/sites/' . $this->shop . '/resources')->body();
        foreach (['What is measured, and what is not', 'PHP-FPM busy workers and queue:', "the pools' status page is off", 'Response times:', 'from the response-time log', 'no resource limits, so it has no cgroup slice', 'An administrator can switch it on', 'data-metric="site_dbq"', 'data-metric="site_dbt"'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringNotContainsString('Not measured, and why', $page);
    }

    public function testABurstOfServerErrorsOrPhpFatalsNotifiesTheOwnerOncePerHour(): void
    {
        $count = fn (string $kind): int => (int) $this->db->scalar('SELECT COUNT(*) FROM notifications WHERE kind = ? AND website_id = ?', [$kind, $this->shop]);
        $this->answer(0, [['domain' => 'shop.test', 'user' => 'u1', 'account' => 'acct1', 'php' => self::php(1, 1, 0)]]);
        $this->svc()->collect(self::T0);

        // A few errors among many requests is normal.
        $this->answer(60, [['domain' => 'shop.test', 'user' => 'u1', 'account' => 'acct1', 'php' => self::php(1, 1, 1), 'web' => self::web(1000, 5, 20, 1000)]]);
        $this->svc()->collect(self::T0 + 60);
        self::assertSame(0, $count('website.errors'));

        // Many of the requests failing is a burst; a second pass in the same hour adds no second message.
        $burst = ['domain' => 'shop.test', 'user' => 'u1', 'account' => 'acct1', 'php' => self::php(1, 1, 2), 'web' => self::web(100, 0, 40, 1000) + ['php_fatals' => 5]];
        $this->answer(60, [$burst]);
        $this->svc()->collect(self::T0 + 120);
        $this->answer(60, [$burst]);
        $this->svc()->collect(self::T0 + 180);
        self::assertSame(1, $count('website.errors'));
        self::assertSame(1, $count('website.php_fatal'));
        $owner = (int) $this->db->scalar("SELECT owner_id FROM websites WHERE id = ?", [$this->shop]);
        self::assertSame($owner, (int) $this->db->scalar("SELECT owner_id FROM notifications WHERE kind = 'website.errors'"));

        // The next hour is a new message.
        $this->answer(60, [$burst]);
        $this->svc()->collect(self::T0 + 3700);
        self::assertSame(2, $count('website.errors'));
    }
}
