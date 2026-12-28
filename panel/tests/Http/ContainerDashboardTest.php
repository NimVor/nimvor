<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ContainerDashboardTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('cust', 'customer');
        $this->login('admin');
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }

    private function app(string $name, int $suspended = 0): int
    {
        $admin = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'");
        $server = (int) $this->db()->scalar('SELECT id FROM servers ORDER BY id LIMIT 1');
        $this->db()->run("INSERT INTO compose_apps (server_id, owner_user_id, name, status, deployed, suspended, created_at, updated_at) VALUES (?, ?, ?, 'ready', 1, ?, ?, ?)", [$server, $admin, $name, $suspended, gmdate('c'), gmdate('c')]);
        return $this->db()->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function live(string $name): array
    {
        $svc = static fn (string $s): array => ['name' => $s, 'state' => 'running', 'health' => '', 'exit_code' => 0, 'image' => $s . ':1', 'ports' => []];
        return ['name' => $name, 'services' => [$svc('nextcloud'), $svc('db')], 'running' => 2, 'total' => 2, 'env_names' => [], 'owner' => '1'];
    }

    public function testAComposeApplicationIsNotAnEmptyDashboard(): void
    {
        $this->app('nextcloud');
        $this->agent->succeed('compose.list', ['applications' => [$this->live('nextcloud')]]);
        $page = $this->request('GET', '/containers')->body();
        self::assertStringNotContainsString('No containers yet', $page);
        self::assertStringNotContainsString('No applications yet', $page);
        self::assertStringContainsString('2/2 running', $page);
        self::assertStringContainsString('data-app="nextcloud"', $page);

        $all = $this->request('GET', '/containers/all')->body();
        self::assertStringContainsString('nextcloud-db-1', $all);
        self::assertStringNotContainsString('No containers yet', $all);
    }

    public function testAnEmptyServerSaysSo(): void
    {
        self::assertStringContainsString('No applications yet', $this->request('GET', '/containers')->body());
    }

    public function testSearchAndStatusFilter(): void
    {
        $this->app('nextcloud');
        $this->app('wiki', 1);
        $this->agent->succeed('compose.list', ['applications' => [$this->live('nextcloud')]]);
        $page = $this->request('GET', '/containers', query: ['state' => 'suspended'])->body();
        self::assertStringContainsString('data-app="wiki"', $page);
        self::assertStringNotContainsString('data-app="nextcloud"', $page);
        self::assertStringContainsString('No application matches', $this->request('GET', '/containers', query: ['q' => 'nothing'])->body());
    }

    public function testUsageAddsTheContainersOfEachApplication(): void
    {
        $this->app('nextcloud');
        $this->agent->succeed('container.overview', ['runtime' => ['installed' => true, 'reachable' => true, 'version' => '29'], 'cpu_percent' => 3, 'mem_bytes' => 1048576, 'disk' => [['type' => 'Images', 'size_bytes' => 1048576]]]);
        $this->agent->succeed('compose.stats', ['apps' => [['name' => 'nextcloud', 'services' => [['cpu_percent' => 1.5, 'mem_bytes' => 1048576], ['cpu_percent' => 2, 'mem_bytes' => 1048576]]], ['name' => 'stranger', 'services' => []]]]);
        $data = json_decode($this->request('GET', '/containers/usage')->body(), true);
        self::assertSame('3.5 %', $data['apps']['nextcloud']['cpu']);
        self::assertArrayNotHasKey('stranger', $data['apps']);
        self::assertSame(['all' => true], $this->lastCall('compose.stats'));
    }

    public function testACustomerCannotReadTheUseOfTheServer(): void
    {
        $this->post('/logout');
        $this->login('cust');
        self::assertSame(403, $this->request('GET', '/containers/usage')->status());
        self::assertSame(403, $this->request('GET', '/containers/settings')->status());
    }

    public function testASuspendedApplicationIsNotStartedFromTheDashboard(): void
    {
        $id = $this->app('wiki', 1);
        $res = $this->post("/containers/compose/$id/start", ['back' => 'dashboard']);
        self::assertSame('/containers', $res->header('Location'));
        self::assertStringContainsString('suspended', $this->flash('error'));
        self::assertSame(0, $this->calls('compose.start'));
    }

    public function testSettingsAndTheOldApplicationsAddress(): void
    {
        $page = $this->request('GET', '/containers/settings')->body();
        self::assertStringContainsString('Default runtime', $page);
        self::assertStringContainsString('Account backups', $page);
        self::assertSame('/containers', $this->request('GET', '/containers/compose')->header('Location'));
        self::assertSame('/containers/settings', $this->post('/containers/runtime/default', ['engine' => 'docker', 'back' => 'settings'])->header('Location'));
    }
}
