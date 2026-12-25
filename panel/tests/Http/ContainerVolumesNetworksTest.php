<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ContainerVolumesNetworksTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('op', 'operator');
        $this->seedUser('cust', 'customer');
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    private function runtimes(): void
    {
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true], ['engine' => 'podman', 'name' => 'Podman', 'reachable' => true]]]);
    }

    public function testOnlyPeopleWithTheContainersPermissionUseThem(): void
    {
        $this->runtimes();
        foreach (['op', 'cust'] as $who) {
            $this->login($who);
            foreach (['/containers/volumes', '/containers/networks'] as $p) {
                self::assertContains($this->request('GET', $p)->status(), [302, 403], "$who $p");
            }
            foreach (['volumes/create', 'volumes/remove', 'volumes/backup', 'volumes/restore', 'volumes/backup/delete', 'networks/create', 'networks/remove', 'networks/connect', 'networks/disconnect'] as $p) {
                self::assertContains($this->post("/containers/$p", ['runtime' => 'docker', 'name' => 'x', 'file' => 'x'])->status(), [302, 403], "$who $p");
            }
        }
        foreach (['volume.create', 'volume.remove', 'volume.backup', 'volume.restore', 'network.create', 'network.connect', 'network.remove', 'volume.list', 'network.list'] as $a) {
            self::assertNull($this->lastCallOrNull($a), $a);
        }
    }

    public function testVolumesPageListsVolumesAndBackupsAndEscapes(): void
    {
        $this->login('admin');
        $this->runtimes();
        $this->agent->succeed('volume.list', ['volumes' => [['name' => 'data1', 'used_by' => ['web1'], 'backups' => 2, 'created' => '2026-09-01T12:00:00Z'], ['name' => 'old', 'used_by' => [], 'backups' => 0]]]);
        $this->agent->succeed('volume.backups', ['backups' => [['file' => 'data1--20260901-120000.tar.gz', 'volume' => 'data1', 'at' => '2026-09-01 12:00:00', 'size_mb' => 1.2]]]);
        $page = $this->request('GET', '/containers/volumes')->body();
        foreach (['data1', 'web1', 'no NimVor container', 'Back up', '2026-09-01 12:00:00', 'data1-restored', 'overwrite if it exists', 'type the name'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        // A volume in use cannot be deleted from the page; one that is free can.
        self::assertSame(1, substr_count($page, 'name="confirm_name"'));
        self::assertStringNotContainsString('style=', substr($page, (int) strpos($page, 'Volumes</h')));
    }

    public function testRemovingAVolumeNeedsItsNameTyped(): void
    {
        $this->login('admin');
        $this->agent->succeed('volume.remove', ['removed' => 'old']);
        $this->post('/containers/volumes/remove', ['runtime' => 'docker', 'name' => 'old', 'confirm_name' => 'oops']);
        self::assertStringContainsString('type its name', (string) $this->flash('error'));
        self::assertNull($this->lastCallOrNull('volume.remove'));
        $this->post('/containers/volumes/remove', ['runtime' => 'docker', 'name' => 'old', 'confirm_name' => 'old']);
        self::assertSame(['engine' => 'docker', 'name' => 'old'], $this->lastCall('volume.remove'));
        self::assertStringContainsString('Its backups were kept', (string) $this->flash('success'));
    }

    public function testCreateBackupRestoreAndDeleteBackupCallTheAgent(): void
    {
        $this->login('admin');
        $this->agent->succeed('volume.create', ['name' => 'data1']);
        $this->post('/containers/volumes/create', ['runtime' => 'podman', 'name' => 'data1']);
        self::assertSame(['engine' => 'podman', 'name' => 'data1'], $this->lastCall('volume.create'));
        $this->agent->succeed('volume.backup', ['job_id' => '0123456789abcdef']);
        $this->post('/containers/volumes/backup', ['runtime' => 'docker', 'name' => 'data1']);
        self::assertSame(['engine' => 'docker', 'name' => 'data1'], $this->lastCall('volume.backup'));
        $this->agent->succeed('volume.restore', ['job_id' => 'fedcba9876543210']);
        $this->post('/containers/volumes/restore', ['runtime' => 'docker', 'file' => 'data1--20260901-120000.tar.gz', 'volume' => 'copy']);
        $c = $this->lastCall('volume.restore');
        self::assertFalse($c['overwrite']);
        self::assertSame('copy', $c['volume']);
        $this->post('/containers/volumes/restore', ['runtime' => 'docker', 'file' => 'data1--20260901-120000.tar.gz', 'volume' => 'data1', 'overwrite' => '1']);
        self::assertTrue($this->lastCall('volume.restore')['overwrite']);
        $this->agent->succeed('volume.backup_remove', ['removed' => 'x']);
        $this->post('/containers/volumes/backup/delete', ['runtime' => 'docker', 'file' => 'data1--20260901-120000.tar.gz']);
        self::assertSame('data1--20260901-120000.tar.gz', $this->lastCall('volume.backup_remove')['file']);
        $db = $this->app->container->get(\NimVor\Database\Connection::class);
        self::assertGreaterThanOrEqual(5, (int) $db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'volume.%'"));
    }

    public function testBadRuntimesAndEmptyNamesNeverReachTheAgent(): void
    {
        $this->login('admin');
        foreach (['volumes/create', 'volumes/backup', 'volumes/restore', 'networks/create', 'networks/remove'] as $p) {
            $this->post("/containers/$p", ['runtime' => 'lxd', 'name' => 'x', 'file' => 'x', 'volume' => 'x']);
            $this->post("/containers/$p", ['runtime' => 'docker', 'name' => '', 'file' => '', 'volume' => '']);
        }
        $this->post('/containers/networks/explode', ['runtime' => 'docker', 'name' => 'n', 'container' => 'c']);
        foreach (['volume.create', 'volume.backup', 'volume.restore', 'network.create', 'network.remove', 'network.connect'] as $a) {
            self::assertNull($this->lastCallOrNull($a), $a);
        }
    }

    public function testNetworksPageMarksWhoOwnsWhatAndOffersOnlyAllowedActions(): void
    {
        $this->login('admin');
        $this->runtimes();
        $this->agent->succeed('network.list', ['networks' => [
            ['name' => 'appnet', 'managed' => true, 'builtin' => false, 'internal' => true, 'subnets' => ['10.77.0.0/24'], 'containers' => [['name' => 'web1', 'ip' => '10.77.0.2']]],
            ['name' => 'spare', 'managed' => true, 'builtin' => false, 'internal' => false, 'subnets' => [], 'containers' => []],
            ['name' => 'bridge', 'managed' => false, 'builtin' => true, 'internal' => false, 'subnets' => ['172.17.0.0/16'], 'containers' => []],
            ['name' => 'compose_default', 'managed' => false, 'builtin' => false, 'internal' => false, 'subnets' => [], 'containers' => []],
        ]]);
        $this->agent->succeed('container.list', ['containers' => [['name' => 'web1'], ['name' => 'db1']]]);
        $page = $this->request('GET', '/containers/networks')->body();
        foreach (['appnet', 'internal', '10.77.0.0/24', 'web1', 'disconnect', 'built in', 'other', 'db1'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        // Only the empty NimVor network can be removed; the built-in and foreign ones have no buttons.
        self::assertSame(1, substr_count($page, 'Remove the network'));
        self::assertStringContainsString('Remove the network spare', $page);
        self::assertSame(2, substr_count($page, '>Connect<'));
    }

    public function testNetworkActionsCallTheAgentAndShowRefusals(): void
    {
        $this->login('admin');
        $this->agent->succeed('network.create', ['name' => 'appnet']);
        $this->post('/containers/networks/create', ['runtime' => 'docker', 'name' => 'appnet', 'subnet' => '10.77.0.0/24', 'internal' => '1']);
        self::assertSame(['engine' => 'docker', 'name' => 'appnet', 'subnet' => '10.77.0.0/24', 'internal' => true], $this->lastCall('network.create'));
        $this->agent->succeed('network.connect', ['name' => 'appnet']);
        $this->post('/containers/networks/connect', ['runtime' => 'docker', 'name' => 'appnet', 'container' => 'web1']);
        self::assertSame('web1', $this->lastCall('network.connect')['container']);
        $this->agent->succeed('network.disconnect', ['name' => 'appnet']);
        $this->post('/containers/networks/disconnect', ['runtime' => 'docker', 'name' => 'appnet', 'container' => 'web1']);
        self::assertStringContainsString('disconnected from appnet', (string) $this->flash('success'));
        $this->agent->fail('network.remove', 409, 'conflict', 'Containers are still attached to this network: web1. Disconnect them first.');
        $this->post('/containers/networks/remove', ['runtime' => 'docker', 'name' => 'appnet']);
        self::assertStringContainsString('still attached', (string) $this->flash('error'));
    }

    public function testNoRuntimePointsToTheRuntimePage(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'installed' => false, 'reachable' => false]]]);
        foreach (['/containers/volumes', '/containers/networks'] as $p) {
            self::assertStringContainsString('Install or start Docker or Podman', $this->request('GET', $p)->body(), $p);
        }
    }
}
