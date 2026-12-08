<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Tests\Support\SiteTestCase;

/**
 * The public statistics are telemetry-confirmed installations and nothing else: an installation that opted in, registered and sent its
 * first heartbeat. A registration alone, a server with telemetry off and the reports of older installers are not in the numbers.
 */
final class PublicStatsTest extends SiteTestCase
{
    /**
     * @param int $confirmedDaysAgo when the first heartbeat arrived (null: never, the registration is pending)
     * @param int $heartbeatDaysAgo when the last heartbeat arrived
     */
    private function telemetryInstall(string $uuid, string $version, string $os, string $osVersion, string $arch, ?int $confirmedDaysAgo = 0, ?int $heartbeatDaysAgo = 0, string $status = 'active'): void
    {
        $db = $this->app->db;
        $confirmed = $confirmedDaysAgo !== null;
        $db->run(
            'INSERT INTO telemetry_installations (installation_uuid, token_hash, token_confirmed, status, schema_version, nimvor_version, agent_version, registered_at, confirmed_at, last_heartbeat_at, last_seen)
             VALUES (?, ?, ?, ?, 1, ?, \'\', UTC_TIMESTAMP() - INTERVAL ? DAY, ?, ?, UTC_TIMESTAMP())',
            [
                $uuid, str_repeat('a', 64), $confirmed ? 1 : 0, $status, $version, ($confirmedDaysAgo ?? 0) + 1,
                $confirmed ? gmdate('Y-m-d H:i:s', time() - $confirmedDaysAgo * 86400) : null,
                $confirmed && $heartbeatDaysAgo !== null ? gmdate('Y-m-d H:i:s', time() - $heartbeatDaysAgo * 86400) : null,
            ]
        );
        $id = (int) $db->scalar('SELECT id FROM telemetry_installations WHERE installation_uuid = ?', [$uuid]);
        $db->run("INSERT INTO telemetry_os_inventory (installation_id, event_id, captured_at, os_id, os_version, os_family, arch) VALUES (?, ?, UTC_TIMESTAMP(), ?, ?, 'debian', ?)", [$id, $uuid, $os, $osVersion, $arch]);
    }

    private function oldReport(string $id, string $version): void
    {
        $this->app->installs->record($id, $version, 'ubuntu', '24.04', 'amd64');
    }

    private function stats(): array
    {
        $this->app->cache->delete('stats:public:v2');
        return $this->app->stats->public();
    }

    public function testAConfirmedInstallationIsCountedAndLabelledAsTelemetryConfirmed(): void
    {
        $this->telemetryInstall('11111111-1111-4111-8111-111111111111', '2.15.4', 'almalinux', '9.5', 'x86_64');
        $s = $this->stats();
        self::assertSame(1, $s['totals']['total']);
        self::assertSame(1, $s['totals']['new_30']);
        self::assertSame(1, $s['totals']['active_30']);
        self::assertNotNull($s['totals']['latest'], 'when the last heartbeat came in');
        self::assertSame(['2.15.4' => 1], $s['versions']);
        self::assertSame(['almalinux 9.5' => 1], $s['systems']);
        self::assertSame(['amd64' => 1], $s['arch'], 'x86_64 is the same processor as amd64');
        self::assertSame(1, array_sum($s['months']));
        $page = $this->get('/resources/stats')->body;
        self::assertStringContainsString('Telemetry-confirmed installations', $page);
        self::assertStringContainsString('lower bound', $page);
        self::assertStringContainsString('2.15.4', $page);
    }

    public function testPendingRegistrationsAreNeverInThePublicNumbers(): void
    {
        $this->telemetryInstall('22222222-2222-4222-8222-222222222222', '2.15.4', 'ubuntu', '24.04', 'x86_64', null);
        $s = $this->stats();
        self::assertSame(['total' => 0, 'active_30' => 0, 'new_30' => 0, 'latest' => null], $s['totals']);
        self::assertSame([], $s['versions']);
        self::assertSame([], $s['systems']);
        self::assertSame(0, array_sum($s['months']));
        self::assertNull($this->app->stats->headline());
        self::assertStringNotContainsString('telemetry-confirmed installation', $this->get('/')->body, 'the home page shows nothing while there is nothing confirmed');
        $t = $this->app->telemetry->totals(30);
        self::assertSame(1, $t['pending'], 'the administrator sees the pending registration, separately');
        self::assertSame(0, $t['confirmed']);
        self::assertSame(0, $t['active']);
    }

    public function testTheActiveWindowIsThirtyDaysOfHeartbeats(): void
    {
        $this->telemetryInstall('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1', '2.15.4', 'ubuntu', '24.04', 'x86_64', 100, 29);
        $this->telemetryInstall('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa2', '2.15.4', 'ubuntu', '24.04', 'x86_64', 100, 31);
        $this->telemetryInstall('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa3', '2.15.4', 'ubuntu', '24.04', 'x86_64', 100, 1);
        $s = $this->stats();
        self::assertSame(3, $s['totals']['total'], 'all three are confirmed installations');
        self::assertSame(2, $s['totals']['active_30'], 'a heartbeat 29 days ago is active, 31 days ago is not');
        self::assertSame(0, $s['totals']['new_30'], 'none was confirmed in the last 30 days');
        // the same window in the administrator's numbers
        self::assertSame(2, $this->app->telemetry->totals(30)['active']);
        self::assertSame(3, $this->app->telemetry->totals(90)['active']);
        self::assertSame(3, $this->app->telemetry->totals(30)['confirmed']);
    }

    public function testNewAndMonthlyNumbersFollowTheFirstHeartbeatNotTheRegistration(): void
    {
        $this->telemetryInstall('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1', '2.15.4', 'ubuntu', '24.04', 'x86_64', 10, 0);
        $this->telemetryInstall('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb2', '2.15.4', 'ubuntu', '24.04', 'x86_64', 40, 0);
        // registered long ago, confirmed only now: it is new
        $this->app->db->run("UPDATE telemetry_installations SET registered_at = UTC_TIMESTAMP() - INTERVAL 200 DAY WHERE installation_uuid = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1'");
        $s = $this->stats();
        self::assertSame(1, $s['totals']['new_30'], 'only the one confirmed within 30 days');
        self::assertSame(2, array_sum($s['months']));
        self::assertSame(1, $s['months'][gmdate('Y-m', time() - 10 * 86400)] ?? $s['months'][gmdate('Y-m')] ?? 0);
    }

    public function testOlderInstallerReportsAreKeptApartAndNeverAddedToTheNumbers(): void
    {
        $this->oldReport('a1b2c3d4e5f60718293a4b5c6d7e8f90', '2.1.0');
        $this->oldReport('a1b2c3d4e5f60718293a4b5c6d7e8f91', '2.1.0');
        $this->telemetryInstall('33333333-3333-4333-8333-333333333333', '2.15.3', 'ubuntu', '24.04', 'aarch64');
        $s = $this->stats();
        self::assertSame(1, $s['totals']['total'], 'only the confirmed installation');
        self::assertSame(2, $s['legacy']);
        self::assertSame(['2.15.3' => 1], $s['versions'], 'the old reports are not in the version list either');
        self::assertSame(['arm64' => 1], $s['arch']);
        $page = $this->get('/resources/stats')->body;
        self::assertStringContainsString('2 such reports are stored; they are not added to the numbers above', $page);
    }

    public function testAnInstallationThatUnregisteredIsNotCounted(): void
    {
        $this->telemetryInstall('44444444-4444-4444-8444-444444444444', '2.15.4', 'ubuntu', '24.04', 'x86_64', 0, 0, 'unregistered');
        self::assertSame(0, $this->stats()['totals']['total'], 'telemetry turned off and unregistered means the server is no longer counted');
        self::assertNull($this->app->stats->headline());
    }

    public function testTheHomePageSaysWhatTheNumberIs(): void
    {
        self::assertNull($this->app->stats->headline(), 'nothing yet');
        $this->telemetryInstall('55555555-5555-4555-8555-555555555555', '2.15.4', 'ubuntu', '24.04', 'x86_64');
        $this->stats();
        self::assertSame(1, $this->app->stats->headline());
        $home = $this->get('/')->body;
        self::assertStringContainsString('telemetry-confirmed installation', $home);
        self::assertStringContainsString('Not the total number of NimVor servers', $home);
        self::assertStringNotContainsString('have installed NimVor', $home, 'the number is not advertised as every installation');
    }
}
