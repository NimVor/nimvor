<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Tests\Support\SiteTestCase;

/**
 * The public statistics add the opt-in telemetry installations to the old installer reports. No installer sends the old report any more,
 * so before this a new installation never changed the numbers (reported after installing on a new server).
 */
final class PublicStatsTest extends SiteTestCase
{
    private function telemetryInstall(string $uuid, string $version, string $os, string $osVersion, string $arch, string $registered = 'UTC_TIMESTAMP()', string $status = 'active'): void
    {
        $db = $this->app->db;
        $db->run("INSERT INTO telemetry_installations (installation_uuid, token_hash, token_confirmed, status, schema_version, nimvor_version, agent_version, registered_at, last_seen) VALUES (?, ?, 1, ?, 1, ?, '', {$registered}, UTC_TIMESTAMP())", [$uuid, str_repeat('a', 64), $status, $version]);
        $id = (int) $db->scalar('SELECT id FROM telemetry_installations WHERE installation_uuid = ?', [$uuid]);
        $db->run("INSERT INTO telemetry_os_inventory (installation_id, event_id, captured_at, os_id, os_version, os_family, arch) VALUES (?, ?, UTC_TIMESTAMP(), ?, ?, 'debian', ?)", [$id, $uuid, $os, $osVersion, $arch]);
    }

    private function oldReport(string $id, string $version): void
    {
        $this->app->installs->record($id, $version, 'ubuntu', '24.04', 'amd64');
    }

    public function testAnOptedInInstallationIsCountedOnTheStatisticsPage(): void
    {
        $before = $this->get('/resources/stats');
        self::assertSame(200, $before->status);
        $this->telemetryInstall('11111111-1111-4111-8111-111111111111', '2.15.4', 'almalinux', '9.5', 'x86_64');
        $this->app->cache->delete('stats:public');
        $s = $this->app->stats->public();
        self::assertSame(1, $s['totals']['total'], 'the registered installation is counted');
        self::assertSame(1, $s['totals']['new_30']);
        self::assertSame(1, $s['totals']['active_30']);
        self::assertNotNull($s['totals']['latest'], 'when the last report came in');
        self::assertSame(['2.15.4' => 1], $s['versions']);
        self::assertSame(['almalinux 9.5' => 1], $s['systems']);
        self::assertSame(['amd64' => 1], $s['arch'], 'x86_64 is the same processor as amd64');
        self::assertSame(1, array_sum($s['months']));
        self::assertStringContainsString('2.15.4', $this->get('/resources/stats')->body);
    }

    public function testOldReportsAndNewInstallationsAreAddedNotReplaced(): void
    {
        $this->oldReport('a1b2c3d4e5f60718293a4b5c6d7e8f90', '2.1.0');
        $this->telemetryInstall('22222222-2222-4222-8222-222222222222', '2.15.4', 'ubuntu', '24.04', 'x86_64');
        $this->telemetryInstall('33333333-3333-4333-8333-333333333333', '2.15.3', 'ubuntu', '24.04', 'aarch64');
        $this->app->cache->delete('stats:public');
        $s = $this->app->stats->public();
        self::assertSame(3, $s['totals']['total']);
        self::assertNotNull($s['totals']['latest']);
        self::assertSame(3, array_sum($s['versions']));
        self::assertSame(3, $s['systems']['ubuntu 24.04'], 'the same system from both sources is one row');
        self::assertSame(['amd64' => 2, 'arm64' => 1], $s['arch']);
    }

    public function testAnInstallationThatUnregisteredIsNotCounted(): void
    {
        $this->telemetryInstall('44444444-4444-4444-8444-444444444444', '2.15.4', 'ubuntu', '24.04', 'x86_64', 'UTC_TIMESTAMP()', 'unregistered');
        $this->app->cache->delete('stats:public');
        self::assertSame(0, $this->app->stats->public()['totals']['total'], 'telemetry turned off means the server is no longer counted');
        self::assertNull($this->app->stats->headline());
    }

    public function testTheHomePageHeadlineCountsNewInstallations(): void
    {
        self::assertNull($this->app->stats->headline(), 'nothing yet');
        $this->telemetryInstall('55555555-5555-4555-8555-555555555555', '2.15.4', 'ubuntu', '24.04', 'x86_64');
        $this->app->cache->delete('stats:public');
        self::assertSame(1, $this->app->stats->headline());
    }
}
