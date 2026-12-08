<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Services\FleetService;
use NimVor\Tests\Support\HttpTestCase;

/** The fleet overview: every server at a glance, from what the scheduler recorded. */
final class FleetOverviewTest extends HttpTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('cust', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        $now = time();
        $this->db->run("INSERT INTO servers (id, name, kind, url, token_enc, fingerprint, status, last_seen_at, agent_version, created_at) VALUES (2, 'web2', 'remote', 'https://203.0.113.10:8443', 'x', 'sha256//x', 'online', ?, ?, ?)", [gmdate('c'), $this->version(), gmdate('c')]);
        $this->db->run("INSERT INTO servers (id, name, kind, url, token_enc, fingerprint, status, last_error, agent_version, created_at) VALUES (3, 'db1', 'remote', 'https://203.0.113.11:8443', 'x', 'sha256//y', 'timeout', 'The agent did not answer in time.', '', ?)", [gmdate('c')]);
        foreach ([[1, 20.0, 40.0, 55.0], [2, 90.0, 70.0, 95.0]] as [$id, $cpu, $mem, $disk]) {
            for ($h = 0; $h < 5; $h++) {
                $this->db->run('INSERT INTO metric_samples (server_id, taken_at, cpu, mem, disk, load1, rx_bps, tx_bps, svc_up, svc_total) VALUES (?, ?, ?, ?, ?, ?, 0, 0, 7, 8)', [$id, $now - $h * 3600 - ($h === 0 ? 30 : 0), $cpu, $mem, $disk, 1.25]);
            }
        }
        $this->db->run("INSERT INTO alerts (server_id, rule, subject, severity, message, first_seen, last_seen) VALUES (2, 'disk', '/', 'critical', 'Disk / is 95% full.', ?, ?)", [gmdate('c'), gmdate('c')]);
        $this->db->run("INSERT INTO alerts (server_id, rule, subject, severity, message, first_seen, last_seen, resolved_at) VALUES (1, 'load', '', 'warning', 'old', ?, ?, ?)", [gmdate('c'), gmdate('c'), gmdate('c')]);
    }

    private function version(): string
    {
        return (string) $this->app->container->get(\NimVor\Core\Config::class)->get('app.version');
    }

    public function testEveryServerIsListedWithItsFiguresAndProblems(): void
    {
        $this->login('admin');
        $body = $this->request('GET', '/servers/overview')->body();
        foreach (['web2', 'db1', 'Disk / is 95% full.', 'timed out', 'The agent does not answer', '2 need attention'] as $want) {
            self::assertStringContainsString($want, $body, $want);
        }
        self::assertStringContainsString('1 critical', $body);
        self::assertStringNotContainsString('>old<', $body, 'a resolved alert is not shown');
        self::assertStringContainsString('<polyline', $body, 'the CPU history');
        self::assertStringContainsString('/servers/overview', $this->request('GET', '/servers')->body(), 'linked from All servers');
    }

    public function testTheNumbersAreAggregatedFromTheFreshServersOnly(): void
    {
        $f = $this->app->container->get(FleetService::class)->overview();
        self::assertSame(3, $f['totals']['servers']);
        self::assertSame(2, $f['totals']['online'], 'the local server and web2');
        self::assertSame(1, $f['totals']['critical']);
        self::assertSame(55.0, $f['totals']['cpu'], 'the average of 20 and 90');
        $db1 = array_values(array_filter($f['servers'], static fn (array $s): bool => $s['name'] === 'db1'))[0];
        self::assertFalse($db1['online']);
        self::assertNull($db1['cpu']);
        // A server that stopped reporting is flagged and kept out of the average.
        $this->db->run('UPDATE metric_samples SET taken_at = taken_at - 7200 WHERE server_id = 2');
        $f = $this->app->container->get(FleetService::class)->overview();
        $web2 = array_values(array_filter($f['servers'], static fn (array $s): bool => $s['name'] === 'web2'))[0];
        self::assertFalse($web2['fresh']);
        self::assertStringContainsString('No metrics for', implode(' ', $web2['problems']));
        self::assertSame(20.0, $f['totals']['cpu']);
    }

    public function testCheckAllAsksOnlyTheRemoteServersAndRecordsTheirState(): void
    {
        $this->login('admin');
        $this->post('/servers/overview/check');
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'server.check_all'"));
        self::assertNotSame('', (string) $this->flash('error') . (string) $this->flash('success'));
    }

    public function testOnlyAdministratorsWhoManageServersSeeIt(): void
    {
        $this->login('cust');
        self::assertContains($this->request('GET', '/servers/overview')->status(), [302, 303, 403]);
        self::assertStringNotContainsString('web2', $this->request('GET', '/servers/overview')->body());
        $this->post('/servers/overview/check');
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'server.check_all'"));
    }

    public function testASparklineIsAPolylineInsideItsBox(): void
    {
        self::assertSame('', FleetService::sparkline([50.0]));
        self::assertSame('', FleetService::sparkline([null, null, 3.0]));
        $pts = FleetService::sparkline([0.0, 100.0], 120, 28);
        self::assertSame('1,27 119,1', $pts);
        self::assertSame('1,27 60,14 119,1', FleetService::sparkline([0.0, 50.0, 100.0], 120, 28));
        self::assertSame('1,27 119,1', FleetService::sparkline([0.0, null, 100.0], 120, 28), 'a gap is skipped, not drawn as zero');
    }
}
