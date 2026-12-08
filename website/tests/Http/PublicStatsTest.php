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

    public function testARegistrationThatNeverUsedItsTokenIsNotAnInstallation(): void
    {
        // Registering needs no proof of a real server: only a registration that later used its token (its first heartbeat) counts.
        $this->telemetryInstall('44444444-4444-4444-8444-444444444444', '2.15.4', 'ubuntu', '24.04', 'x86_64');
        $this->app->db->run('UPDATE telemetry_installations SET token_confirmed = 0');
        $this->app->cache->delete('stats:public');
        $s = $this->app->stats->public();
        self::assertSame(0, $s['totals']['total'], 'an unconfirmed registration is not counted');
        self::assertSame([], $s['versions']);
        self::assertSame(0, array_sum($s['months']));
        $t = $this->app->telemetry->totals(30);
        self::assertSame(1, $t['unconfirmed'], 'the administrator still sees how many there are');
        self::assertSame(0, $t['active']);
        // confirmed: counted
        $this->app->db->run('UPDATE telemetry_installations SET token_confirmed = 1');
        $this->app->cache->delete('stats:public');
        self::assertSame(1, $this->app->stats->public()['totals']['total']);
    }

    public function testUnconfirmedRegistrationsAreDeletedAfterTwoWeeksButConfirmedOnesStay(): void
    {
        $this->telemetryInstall('55555555-5555-4555-8555-555555555555', '2.15.4', 'ubuntu', '24.04', 'x86_64');
        $this->telemetryInstall('66666666-6666-4666-8666-666666666666', '2.15.4', 'ubuntu', '24.04', 'x86_64');
        $this->telemetryInstall('77777777-7777-4777-8777-777777777777', '2.15.4', 'ubuntu', '24.04', 'x86_64');
        $db = $this->app->db;
        $db->run("UPDATE telemetry_installations SET token_confirmed = 0, registered_at = UTC_TIMESTAMP() - INTERVAL 20 DAY WHERE installation_uuid = '55555555-5555-4555-8555-555555555555'");
        $db->run("UPDATE telemetry_installations SET token_confirmed = 0, registered_at = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE installation_uuid = '66666666-6666-4666-8666-666666666666'");
        $out = $this->app->telemetry->purge();
        self::assertSame(1, $out['unconfirmed'], 'only the old unconfirmed registration goes');
        self::assertSame(2, (int) $db->scalar('SELECT COUNT(*) FROM telemetry_installations'), 'a recent one may still confirm, a confirmed one is kept');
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
