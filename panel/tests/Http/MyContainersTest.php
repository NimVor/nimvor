<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Tests\Support\HttpTestCase;

final class MyContainersTest extends HttpTestCase
{
    private const JOB = 'aaaaaaaaaaaaaaaa';

    private int $ann;
    private int $bob;
    private int $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->ann = $this->seedUser('ann', 'customer');
        $this->bob = $this->seedUser('bob', 'customer');
        $now = gmdate('c');
        $this->db()->run("INSERT INTO feature_lists (name, created_at, updated_at) VALUES ('apps', ?, ?)", [$now, $now]);
        $list = $this->db()->lastInsertId();
        $this->db()->run("INSERT INTO feature_list_enabled (list_id, feature) VALUES (?, 'containers'), (?, 'type_proxy')", [$list, $list]);
        $this->db()->run("INSERT INTO plans (name, feature_list_id, max_containers, container_memory_mb, created_at, updated_at) VALUES ('p', ?, 6, 4096, ?, ?)", [$list, $now, $now]);
        $this->plan = $this->db()->lastInsertId();
        $this->db()->run('UPDATE users SET plan_id = ? WHERE id IN (?, ?)', [$this->plan, $this->ann, $this->bob]);
        $this->db()->run("INSERT INTO container_catalog (slug, customer_enabled, cpu_percent, memory_mb, updated_at) VALUES ('wordpress', 1, 50, 512, ?)", [$now]);
        $this->agent->succeed('container.free_ports', ['ports' => [20000]]);
        $this->agent->succeed('compose.deploy', ['job_id' => self::JOB]);
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->agent->succeed('compose.status', ['services' => [['name' => 'db', 'state' => 'running']]]);
        $this->agent->succeed('compose.logs', ['log' => 'db | <ready>']);
        foreach (['compose.start', 'compose.stop', 'compose.restart', 'compose.remove'] as $action) {
            $this->agent->succeed($action, ['job_id' => self::JOB]);
        }
        $this->login('ann');
    }

    private function db(): Connection
    {
        return $this->app->container->get(Connection::class);
    }

    private function deploy(array $over = []): \NimVor\Http\Response
    {
        return $this->post('/my-containers/new/wordpress', $over + ['f_DB_PASSWORD' => 'abcdefghijkl1234', 'f_DB_ROOT_PASSWORD' => 'abcdefghijkl5678']);
    }

    /** @return array<string, mixed> */
    private function app_(): array
    {
        return (array) $this->db()->fetch('SELECT * FROM compose_apps ORDER BY id DESC LIMIT 1');
    }

    public function testDeployingDecidesNamePortsAndLimitsItself(): void
    {
        self::assertStringContainsString('href="/my-containers"', $this->request('GET', '/websites')->body(), 'the account finds it on its home page');
        self::assertStringContainsString('WordPress', $this->request('GET', '/my-containers/new')->body());
        $form = $this->request('GET', '/my-containers/new/wordpress')->body();
        self::assertStringContainsString('name="f_DB_PASSWORD"', $form);
        self::assertStringNotContainsString('name="f_WEB_PORT"', $form);
        self::assertSame(303, $this->deploy(['f_WEB_PORT' => '80', 'name' => 'mine', 'tenant' => 'x'])->status());
        $sent = $this->lastCall('compose.deploy');
        self::assertMatchesRegularExpression('/^u' . $this->ann . '-wordpress-[0-9a-f]{6}$/', $sent['name']);
        self::assertStringContainsString("WEB_PORT=20000\n", $sent['env']);
        self::assertSame([(string) $this->ann, false, ['cpu_percent' => 50, 'memory_mb' => 512]], [$sent['owner'], $sent['allow_public'], $sent['tenant']]);
        $row = $this->app_();
        // Two containers: each limit counts twice.
        self::assertSame(['2', '1024', '100', ',20000,'], array_map('strval', [$row['containers'], $row['memory_mb'], $row['cpu_percent'], $row['ports']]));
        self::assertStringNotContainsString('abcdefghijkl', json_encode($this->db()->fetchAll('SELECT * FROM audit_logs')) . json_encode($row));
        $page = $this->request('GET', '/my-containers/' . $row['id'])->body();
        self::assertStringContainsString('db | &lt;ready&gt;', $page);
        self::assertStringContainsString('Restart', $page);
        self::assertSame((string) $this->ann, $this->lastCall('compose.logs')['tenant_owner']);
    }

    public function testAnotherAccountsApplicationDoesNotExist(): void
    {
        $this->deploy();
        $id = $this->app_()['id'];
        $this->login('bob');
        self::assertStringNotContainsString('u' . $this->ann . '-wordpress', $this->request('GET', '/my-containers')->body());
        foreach (["/my-containers/$id", "/my-containers/$id/logs"] as $path) {
            self::assertSame(404, $this->request('GET', $path)->status(), $path);
        }
        foreach (["/my-containers/$id/stop", "/my-containers/$id/remove"] as $path) {
            self::assertSame(404, $this->post($path, ['confirm_name' => $this->app_()['name']])->status(), $path);
        }
        self::assertSame(0, $this->calls('compose.stop') + $this->calls('compose.remove'));
    }

    public function testThePlanBoundsDeployingAndStarting(): void
    {
        $this->deploy();
        $this->request('GET', '/my-containers');
        $this->db()->run('UPDATE plans SET max_containers = 3 WHERE id = ?', [$this->plan]);
        self::assertSame(422, $this->deploy()->status());
        self::assertSame(1, $this->calls('compose.deploy'));

        $id = $this->app_()['id'];
        $this->post("/my-containers/$id/stop");
        self::assertSame('0', (string) $this->app_()['running']);
        $this->db()->run('UPDATE plans SET max_running_containers = 1 WHERE id = ?', [$this->plan]);
        $this->post("/my-containers/$id/start");
        self::assertSame(['0', 0], [(string) $this->app_()['running'], $this->calls('compose.start')]);
    }

    public function testWithoutTheFeatureOrForStaffThereIsNoSuchPage(): void
    {
        $this->db()->run("DELETE FROM feature_list_enabled WHERE feature = 'containers'");
        self::assertContains($this->request('GET', '/my-containers')->status(), [302, 403]);
        self::assertContains($this->deploy()->status(), [302, 403]);
        $this->login('admin');
        self::assertContains($this->request('GET', '/my-containers')->status(), [302, 403]);
        self::assertStringNotContainsString('My Containers', $this->request('GET', '/')->body());
        self::assertSame(0, $this->calls('compose.deploy'));
    }

    public function testSuspendedAndUnoffered(): void
    {
        self::assertSame(404, $this->request('GET', '/my-containers/new/ghost')->status());
        $this->deploy();
        $this->request('GET', '/my-containers');
        $id = $this->app_()['id'];
        $this->db()->run('UPDATE compose_apps SET suspended = 1 WHERE id = ?', [$id]);
        $this->post("/my-containers/$id/start");
        $this->post("/my-containers/$id/remove", ['confirm_name' => $this->app_()['name']]);
        self::assertSame(0, $this->calls('compose.start') + $this->calls('compose.remove'));
    }

    public function testDeletingNeedsTheNameAndFreesThePlanWhenTheServerIsDone(): void
    {
        $this->deploy();
        $this->request('GET', '/my-containers');
        $row = $this->app_();
        $this->post("/my-containers/{$row['id']}/remove", ['confirm_name' => 'wrong']);
        self::assertSame(0, $this->calls('compose.remove'));
        $this->post("/my-containers/{$row['id']}/remove", ['confirm_name' => $row['name']]);
        $sent = $this->lastCall('compose.remove');
        self::assertSame([true, (string) $this->ann], [$sent['volumes'], $sent['tenant_owner']]);
        self::assertSame('removing', $this->app_()['status']);
        $this->request('GET', '/my-containers');
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM compose_apps'));
    }

    public function testAWebsiteCannotPointAtAnotherAccountsApplication(): void
    {
        $this->deploy();
        $svc = $this->app->container->get(\NimVor\Services\WebsiteService::class);
        $users = $this->app->container->get(\NimVor\Repositories\UserRepository::class);
        foreach (['http://127.0.0.1:20000', 'https://localhost:20000/x', 'http://[::1]:20000'] as $target) {
            try {
                $svc->create(['domain' => 'bob.example.test', 'kind' => 'proxy', 'proxy_pass' => $target], (array) $users->find($this->bob));
                self::fail($target . ' was accepted');
            } catch (\NimVor\Support\ValidationException $e) {
                self::assertStringContainsString('20000', (string) ($e->errors()['proxy_pass'] ?? ''), $target);
            }
        }
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM websites'));
    }
}
