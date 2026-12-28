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

    /** @return array<string, mixed> a deployed, running application */
    private function running(): array
    {
        $this->deploy();
        $this->request('GET', '/my-containers');
        return $this->app_();
    }

    public function testPublishingPutsAWebsiteOnTheAccountsDomainAndSetsTheApplicationsAddress(): void
    {
        $this->db()->run("INSERT INTO container_catalog (slug, customer_enabled, cpu_percent, memory_mb, updated_at) VALUES ('ghost', 1, 50, 512, ?)", [gmdate('c')]);
        $this->db()->run("DELETE FROM feature_list_enabled WHERE feature = 'type_proxy'");
        $this->post('/my-containers/new/ghost', ['f_SITE_URL' => 'http://localhost', 'f_DB_PASSWORD' => 'abcdefghijkl1234', 'f_DB_ROOT_PASSWORD' => 'abcdefghijkl5678']);
        $this->request('GET', '/my-containers');
        $row = $this->app_();
        $this->agent->succeed('website.apply', []);
        $this->agent->succeed('compose.status', ['yaml' => 'services: {}', 'env_names' => ['SITE_URL', 'DB_PASSWORD', 'WEB_PORT'], 'services' => []]);
        self::assertStringContainsString('name="domain"', $this->request('GET', "/my-containers/{$row['id']}")->body());

        self::assertSame(303, $this->post("/my-containers/{$row['id']}/publish", ['domain' => 'Blog.Example.test'])->status());
        $site = (array) $this->db()->fetch('SELECT * FROM websites');
        self::assertSame(['blog.example.test', 'proxy', 'http://127.0.0.1:20000', $this->ann], [$site['domain'] ?? null, $site['kind'] ?? null, $site['proxy_pass'] ?? null, (int) ($site['owner_id'] ?? 0)], (string) json_encode($this->flash('error')));
        $sent = $this->lastCall('compose.deploy');
        self::assertSame("SITE_URL=http://blog.example.test\nDB_PASSWORD=*****\nWEB_PORT=*****\n", $sent['env']);
        self::assertArrayNotHasKey('tenant', $sent);
        self::assertSame((string) $this->ann, $sent['owner']);

        // Without the reverse-proxy site type, the website cannot be pointed somewhere else afterwards.
        $users = $this->app->container->get(\NimVor\Repositories\UserRepository::class);
        $svc = $this->app->container->get(\NimVor\Services\WebsiteService::class);
        $repo = $this->app->container->get(\NimVor\Repositories\WebsiteRepository::class);
        $full = (array) $repo->find((int) $site['server_id'], (int) $site['id'], null);
        try {
            $svc->update($full, ['proxy_pass' => 'http://127.0.0.1:3306', 'aliases' => ''], (array) $users->find($this->ann));
            self::fail('retargeted');
        } catch (\NimVor\Support\ValidationException $e) {
            self::assertArrayHasKey('proxy_pass', $e->errors());
        }

        $link = (int) $this->db()->scalar('SELECT id FROM container_sites');
        $this->login('bob');
        self::assertSame(404, $this->post("/my-containers/{$row['id']}/unpublish/$link")->status());
        self::assertSame(404, $this->post("/my-containers/{$row['id']}/publish", ['domain' => 'x.example.test'])->status());
        self::assertSame(404, $this->request('GET', "/my-containers/{$row['id']}/storage")->status());
        $this->login('ann');
        $this->post("/my-containers/{$row['id']}/unpublish/$link");
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
        self::assertSame(1, (int) $this->db()->scalar('SELECT COUNT(*) FROM websites'));
    }

    public function testThePlanCapsDomainsAndAnUnpublishedPortStaysSpokenFor(): void
    {
        $row = $this->running();
        $this->agent->succeed('website.apply', []);
        $this->db()->run('UPDATE plans SET max_container_domains = 1 WHERE id = ?', [$this->plan]);
        $this->post("/my-containers/{$row['id']}/publish", ['domain' => 'one.example.test']);
        $this->post("/my-containers/{$row['id']}/publish", ['domain' => 'two.example.test']);
        self::assertSame(['one.example.test'], array_column($this->db()->fetchAll('SELECT domain FROM websites'), 'domain'));
        $this->post("/my-containers/{$row['id']}/unpublish/" . (int) $this->db()->scalar('SELECT id FROM container_sites'));
        $this->post("/my-containers/{$row['id']}/remove", ['confirm_name' => $row['name']]);
        $this->request('GET', '/my-containers');
        $this->deploy();
        self::assertContains(20000, $this->lastCall('container.free_ports')['exclude']);
    }

    public function testStorageIsShownAndAUsedUpPlanDeploysNothingMore(): void
    {
        $row = $this->running();
        $this->agent->succeed('compose.storage', ['volumes' => [['name' => 'db-data', 'size_mb' => 900.5, 'size_known' => true]], 'total_mb' => 900.5, 'complete' => true]);
        self::assertStringContainsString('900.5 MB', $this->request('GET', "/my-containers/{$row['id']}/storage")->body());
        self::assertSame((string) $this->ann, $this->lastCall('compose.storage')['tenant_owner']);
        $this->db()->run('UPDATE plans SET container_storage_mb = 900 WHERE id = ?', [$this->plan]);
        self::assertSame(422, $this->deploy()->status());
        self::assertSame(1, $this->calls('compose.deploy'));
    }

    /** @return array<string, mixed> one web container as the agent reports it */
    private static function web(array $with = []): array
    {
        return $with + ['service' => 'web', 'state' => 'running', 'health' => '', 'exit_code' => 0, 'restarts' => 0, 'started_at' => '2026-01-01T00:00:00Z', 'cpu_percent' => 12.5, 'mem_bytes' => 104857600, 'mem_limit_bytes' => 134217728, 'mem_percent' => 40, 'net_rx_bytes' => 0, 'net_tx_bytes' => 0, 'block_read_bytes' => 0, 'block_write_bytes' => 0];
    }

    public function testUseIsSampledShownAndOldSamplesGo(): void
    {
        $row = $this->running();
        $this->agent->succeed('compose.stats', ['apps' => [['name' => $row['name'], 'services' => [self::web()]], ['name' => 'unknown', 'services' => []]]]);
        $this->agent->succeed('compose.storage', ['volumes' => [], 'total_mb' => 40.2, 'complete' => true]);
        $usage = $this->app->container->get(\NimVor\Services\ContainerUsageService::class);
        $usage->run(time() - 8 * 86400);
        $usage->run(time() - 600);
        $usage->run(time() - 300);
        self::assertSame(2, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_usage'));
        self::assertSame(2, $this->calls('compose.storage'), 'once a day, not at every pass');

        $body = $this->request('GET', "/my-containers/{$row['id']}")->body();
        self::assertStringContainsString('12.5%', $body);
        self::assertStringContainsString('<polyline', $body);
        self::assertStringContainsString('100 MB of 128 MB', $body);
        self::assertSame((string) $this->ann, $this->lastCall('compose.stats')['tenant_owner']);
        $list = $this->request('GET', '/my-containers')->body();
        self::assertStringContainsString('41 MB', $list);
        self::assertSame(0, (int) $this->db()->scalar("SELECT COUNT(*) FROM notifications WHERE kind = 'container'"));
    }

    public function testStorageWarningsRiseInStepsAndStoppingIsTheAdministratorsChoice(): void
    {
        $row = $this->running();
        $this->db()->run('UPDATE plans SET container_storage_mb = 100 WHERE id = ?', [$this->plan]);
        $this->agent->succeed('compose.stats', ['apps' => []]);
        $this->agent->succeed('compose.stop', ['job_id' => '']);
        $this->agent->succeed('compose.start', ['job_id' => '']);
        $usage = $this->app->container->get(\NimVor\Services\ContainerUsageService::class);
        $pass = function (int $mb) use ($usage): string {
            $this->db()->run('DELETE FROM notifications');
            $this->db()->run('UPDATE compose_apps SET storage_at = 0');
            $this->agent->succeed('compose.storage', ['volumes' => [], 'total_mb' => $mb, 'complete' => true]);
            $usage->run(time());
            return (string) $this->db()->scalar("SELECT title FROM notifications WHERE kind = 'container'");
        };
        self::assertSame('', $pass(60));
        self::assertSame('Container storage is 70% used', $pass(72));
        self::assertSame('Container storage is almost used up', $pass(96));
        self::assertSame('Container storage is full', $pass(120));
        self::assertSame(0, $this->calls('compose.stop'), 'warning only, unless the administrator says otherwise');

        self::assertSame(403, $this->post('/containers/plans/enforcement', ['stop_over_storage' => '1'])->status());
        $this->login('admin');
        $this->post('/containers/plans/enforcement', ['stop_over_storage' => '1']);
        self::assertStringContainsString('name="stop_over_storage" value="1" id="stop-over" checked', $this->request('GET', '/containers/settings')->body());
        $pass(120);
        self::assertSame(1, $this->calls('compose.stop'));
        self::assertSame(0, (int) $this->app_()['running']);

        $this->login('ann');
        $this->post("/my-containers/{$row['id']}/start");
        self::assertSame(0, $this->calls('compose.start'), 'still over');
        $this->db()->run('UPDATE compose_apps SET storage_mb = 10');
        $this->post("/my-containers/{$row['id']}/start");
        self::assertSame(1, $this->calls('compose.start'));
    }

    public function testTroubleIsReportedToTheOwnerOnceAndNotForABlip(): void
    {
        $row = $this->running();
        $this->db()->run('UPDATE plans SET container_storage_mb = 100 WHERE id = ?', [$this->plan]);
        $this->agent->succeed('compose.storage', ['volumes' => [], 'total_mb' => 95, 'complete' => true]);
        $usage = $this->app->container->get(\NimVor\Services\ContainerUsageService::class);
        $titles = fn (): array => array_column($this->db()->fetchAll("SELECT title FROM notifications WHERE kind = 'container' AND owner_id = ? ORDER BY title", [$this->ann]), 'title');
        $pass = function (int $ago, array $service) use ($usage, $row): void {
            $this->agent->succeed('compose.stats', ['apps' => [['name' => $row['name'], 'services' => [self::web($service)]]]]);
            $usage->run(time() - $ago);
        };
        $pass(900, ['state' => 'exited', 'exit_code' => 1]);
        self::assertSame(['Container storage is almost used up'], $titles());
        $pass(600, ['state' => 'exited', 'exit_code' => 1]);
        $pass(300, ['state' => 'exited', 'exit_code' => 1, 'restarts' => 5]);
        self::assertSame(['Container storage is almost used up', "{$row['name']} is not running properly", "{$row['name']} keeps restarting"], $titles());
        $this->db()->run('DELETE FROM notifications');
        foreach ([120, 90, 60] as $ago) {
            $pass($ago, ['mem_percent' => 97, 'restarts' => 5, 'cpu_percent' => 1000.0]);
        }
        self::assertSame(["{$row['name']} is close to its memory limit", "{$row['name']} is using all of its CPU"], $titles());

        $this->post("/my-containers/{$row['id']}/remove", ['confirm_name' => $row['name']]);
        $this->request('GET', '/my-containers');
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_usage'));
    }

    public function testEachViewAcrossApplicationsShowsOnlyTheAccountsOwn(): void
    {
        $row = $this->running();
        foreach (['domains', 'storage', 'usage', 'backups', 'history'] as $section) {
            $page = $this->request('GET', "/my-containers/{$section}");
            self::assertSame(200, $page->status(), $section);
            self::assertStringContainsString('aria-current="page"', $page->body());
        }
        $usage = $this->request('GET', '/my-containers/usage')->body();
        self::assertStringContainsString($row['name'], $usage);
        self::assertStringContainsString('Bandwidth this month', $usage);
        self::assertStringContainsString(' left</div>', $usage);
        $body = $this->request('GET', "/my-containers/{$row['id']}")->body();
        foreach (['overview', 'configuration', 'resources', 'domains', 'environment', 'logs', 'updates', 'activity'] as $tab) {
            self::assertStringContainsString('id="' . $tab . '" role="tabpanel"', $body);
        }
        $this->seedUser('other', 'customer');
        $this->db()->run('UPDATE users SET plan_id = ? WHERE username = ?', [$this->plan, 'other']);
        $this->login('other');
        foreach (['storage', 'usage', 'backups', 'history'] as $section) {
            self::assertStringNotContainsString($row['name'], $this->request('GET', "/my-containers/{$section}")->body(), $section);
        }
    }

    public function testADomainTheAdministratorPublishesBelongsToTheAccount(): void
    {
        $row = $this->running();
        $this->login('admin');
        $this->post("/containers/compose/{$row['id']}/publish", ['domain' => 'shop.example.com']);
        self::assertSame($this->ann, (int) $this->db()->scalar("SELECT owner_id FROM websites WHERE domain = 'shop.example.com'"), (string) $this->flash('error'));
    }

    public function testTheOutputCanBeFiltered(): void
    {
        $row = $this->running();
        $this->agent->succeed('compose.logs', ['log' => "db | ready\nweb | error boom\n"]);
        $body = $this->request('GET', "/my-containers/{$row['id']}", query: ['q' => 'BOOM', 'lines' => '1000', 'range' => '7d'])->body();
        self::assertSame(1000, $this->lastCall('compose.logs')['tail'] ?? $this->lastCall('compose.logs')['lines'] ?? null);
        self::assertStringContainsString('error boom', $body);
        self::assertStringNotContainsString('db | ready', $body);
        self::assertStringContainsString('Deployment history', $body);
    }

    private function job(string $action, string $id = 'bbbbbbbbbbbbbbbb'): void
    {
        $this->agent->succeed($action, ['job_id' => $id]);
    }

    public function testBackupsNeedSpaceInThePlanAndBelongToTheOwner(): void
    {
        $row = $this->running();
        $url = "/my-containers/{$row['id']}/backups";
        $this->job('compose.backup');
        $this->post($url);
        self::assertSame(0, $this->calls('compose.backup'), 'no backup space on the plan');

        $this->db()->run('UPDATE plans SET container_backup_mb = 500 WHERE id = ?', [$this->plan]);
        $this->agent->succeed('jobs.get', ['status' => 'running']);
        $this->post($url);
        $sent = $this->lastCall('compose.backup');
        self::assertSame(['manual', (string) $this->ann, [['mb' => 500, 'owners' => [(string) $this->ann]]]], [$sent['kind'], $sent['tenant_owner'], $sent['caps']]);
        self::assertSame(['deploying', 1], [$this->app_()['status'], (int) $this->app_()['running']]);
        $this->post("$url/restore", ['file' => 'x', 'confirm' => '1']);
        self::assertSame(0, $this->calls('compose.restore'), 'one thing at a time');

        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->agent->succeed('compose.backups', ['backups' => [['file' => '20260101-000000-abcd-manual.tar.gz', 'at' => '2026-01-01 00:00:00', 'kind' => 'manual', 'bytes' => 2097152]]]);
        $body = $this->request('GET', $url)->body();
        self::assertStringContainsString('2 MB', $body);
        $this->job('compose.restore');
        $this->post("$url/restore", ['file' => '20260101-000000-abcd-manual.tar.gz']);
        self::assertSame(0, $this->calls('compose.restore'), 'not confirmed');
        $this->post("$url/restore", ['file' => '20260101-000000-abcd-manual.tar.gz', 'confirm' => '1']);
        self::assertSame((string) $this->ann, $this->lastCall('compose.restore')['tenant_owner']);

        $this->login('bob');
        foreach (['', '/schedule', '/restore', '/remove'] as $p) {
            self::assertSame(404, $this->post($url . $p, ['file' => 'x', 'confirm' => '1', 'every' => 'daily', 'keep' => '1'])->status());
        }
        self::assertSame(404, $this->request('GET', $url)->status());
    }

    public function testScheduledBackupsRunWhenDue(): void
    {
        $row = $this->running();
        $this->db()->run('UPDATE plans SET container_backup_mb = 500 WHERE id = ?', [$this->plan]);
        $this->post("/my-containers/{$row['id']}/backups/schedule", ['every' => 'daily', 'keep' => '99']);
        self::assertSame('', $this->app_()['backup_schedule']);
        $this->post("/my-containers/{$row['id']}/backups/schedule", ['every' => 'daily', 'keep' => '2']);
        $this->job('compose.backup');
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $svc = $this->app->container->get(\NimVor\Services\ContainerBackupService::class);
        $now = time();
        $svc->runDue($now);
        $this->request('GET', '/my-containers');
        $svc->runDue($now + 3600);
        self::assertSame(1, $this->calls('compose.backup'));
        self::assertSame(['scheduled', 2], [$this->lastCall('compose.backup')['kind'], $this->lastCall('compose.backup')['keep']]);
        $this->db()->run('UPDATE plans SET container_backup_mb = 0 WHERE id = ?', [$this->plan]);
        $svc->runDue($now + 90000);
        self::assertSame(1, $this->calls('compose.backup'));
        self::assertSame(1, (int) $this->db()->scalar("SELECT COUNT(*) FROM notifications WHERE title LIKE 'The scheduled backup%' AND owner_id = ?", [$this->ann]));
    }

    public function testOnlyApprovedNewerVersionsAreOfferedAndTheVersionFollowsTheJob(): void
    {
        $this->db()->run("UPDATE container_catalog SET versions = '6.7' WHERE slug = 'wordpress'");
        $row = $this->running();
        self::assertSame('6.7', $row['version']);
        $url = "/my-containers/{$row['id']}";
        self::assertStringNotContainsString('Update available', $this->request('GET', $url)->body());
        $this->db()->run("UPDATE container_catalog SET versions = ? WHERE slug = 'wordpress'", ["6.7\n6.8\n6.6"]);
        $body = $this->request('GET', $url)->body();
        self::assertStringContainsString('<option value="6.8">', $body);
        self::assertStringNotContainsString('<option value="6.6">', $body);

        $this->job('compose.upgrade');
        $this->post("$url/update", ['version' => '6.6']);
        $this->db()->run('UPDATE plans SET container_updates = 0 WHERE id = ?', [$this->plan]);
        $this->post("$url/update", ['version' => '6.8']);
        self::assertSame(0, $this->calls('compose.upgrade'));
        $this->db()->run('UPDATE plans SET container_updates = 1 WHERE id = ?', [$this->plan]);

        $this->agent->succeed('jobs.get', ['status' => 'failed', 'error' => 'The update was not applied']);
        $this->post("$url/update", ['version' => '6.8']);
        self::assertStringContainsString(':6.8', $this->lastCall('compose.upgrade')['yaml']);
        $this->request('GET', '/my-containers');
        self::assertSame(['6.7', 'ready', ''], [$this->app_()['version'], $this->app_()['status'], $this->app_()['pending_version']]);

        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->post("$url/update", ['version' => '6.8']);
        $this->request('GET', '/my-containers');
        self::assertSame('6.8', $this->app_()['version']);
    }

    public function testAServerThatCannotRunApplicationsSaysSoAndDeploysNothing(): void
    {
        $this->agent->succeed('container_runtime.status', ['installed' => true, 'reachable' => true, 'capabilities' => ['compose' => true, 'compose_checks' => false]]);

        self::assertStringContainsString('cannot be deployed on this server', $this->request('GET', '/my-containers/new')->body());
        $this->post('/my-containers/new/wordpress', ['f_DB_PASSWORD' => 'abcdefghijkl1234', 'f_DB_ROOT_PASSWORD' => 'abcdefghijkl5678']);
        self::assertSame(0, $this->calls('compose.deploy'));
    }

    /** Every page of one application, taken from the routes so that a new one cannot be forgotten. */
    public function testEveryRouteOfAnApplicationIsClosedToAnotherAccount(): void
    {
        $this->deploy();
        $app = $this->app_();
        $this->login('bob');
        preg_match_all("~->(get|post)\('(/my-containers/\{id\}[^']*)'~", (string) file_get_contents(__DIR__ . '/../../routes/web.php'), $routes, PREG_SET_ORDER);
        self::assertGreaterThanOrEqual(12, count($routes));
        $before = count($this->agent->requests);
        foreach ($routes as [, $method, $route]) {
            foreach (str_contains($route, '{verb}') ? ['start', 'stop', 'restart'] : ['1'] as $part) {
                $path = str_replace(['{id}', '{link}', '{verb}'], [(string) $app['id'], '1', $part], $route);
                $input = ['confirm_name' => $app['name'], 'confirm' => '1', 'file' => 'x', 'version' => '9', 'every' => 'daily', 'keep' => '3', 'domain' => 'bob.test'];
                $res = $method === 'get' ? $this->request('GET', $path) : $this->post($path, $input);
                self::assertSame(404, $res->status(), "$method $path");
            }
        }
        self::assertCount($before, $this->agent->requests, 'the agent was not asked anything');
        self::assertSame($app, $this->app_());
    }

    public function testHowAnOperationEndedIsInTheAuditLog(): void
    {
        $this->agent->succeed('jobs.get', ['status' => 'failed', 'error' => 'the image could not be pulled']);
        $this->deploy();
        $this->app->container->get(\NimVor\Services\JobTracker::class)->settlePending();
        $row = $this->db()->fetch("SELECT * FROM audit_logs WHERE action = 'compose.result'");
        self::assertNotNull($row);
        self::assertSame('failure', $row['result']);
        self::assertStringContainsString('could not be pulled', (string) json_encode($row));
        self::assertStringContainsString(self::JOB, (string) json_encode($row));
    }

    public function testTheCatalogCanBeSearched(): void
    {
        self::assertStringContainsString('WordPress', $this->request('GET', '/my-containers/new', query: ['q' => 'wordp'])->body());
        self::assertStringContainsString('No application matches.', $this->request('GET', '/my-containers/new', query: ['q' => 'zzz'])->body());
        self::assertStringContainsString('No application matches.', $this->request('GET', '/my-containers/new', query: ['category' => 'media'])->body());
    }

    public function testAnAdministratorHelpsAnAccountWithItsBackups(): void
    {
        $this->db()->run('UPDATE plans SET container_backup_mb = 500 WHERE id = ?', [$this->plan]);
        $row = $this->running();
        $record = ['app' => $row['name'], 'file' => $row['name'] . '-1.tar.gz', 'kind' => 'manual', 'at' => '2026-01-01 00:00:00', 'owner' => (string) $this->ann, 'bytes' => 2097152];
        $this->agent->succeed('compose.backups', ['backups' => [$record]]);
        $this->job('compose.backup');
        $page = "/containers/backups/{$row['id']}";

        self::assertSame(403, $this->request('GET', '/containers/backups')->status(), 'an account does not get the administrator pages');
        self::assertSame(403, $this->request('GET', $page)->status());
        self::assertSame(403, $this->post("$page/restore", ['file' => $record['file'], 'confirm' => '1'])->status());

        $this->login('admin');
        $index = $this->request('GET', '/containers/backups')->body();
        self::assertStringContainsString($row['name'], $index);
        self::assertStringContainsString('2 MB', $index);
        $body = $this->request('GET', $page)->body();
        self::assertStringContainsString("action=\"$page/restore\"", $body);
        self::assertStringContainsString('owned by ann', $body);

        $this->post("$page/restore", ['file' => $record['file']]);
        self::assertSame(0, $this->calls('compose.restore'), 'not without the confirmation');
        $this->job('compose.restore');
        $this->post("$page/restore", ['file' => $record['file'], 'confirm' => '1']);
        self::assertSame([$row['name'], (string) $this->ann], [$this->lastCall('compose.restore')['name'], $this->lastCall('compose.restore')['tenant_owner']]);
        $who = $this->db()->fetch("SELECT username FROM audit_logs WHERE action = 'compose.restore'");
        self::assertSame('admin', $who['username'] ?? null);
        self::assertSame(404, $this->request('GET', '/containers/backups/9999')->status());
    }

    public function testOnlySettingsTheApplicationReadsAgainCanBeChanged(): void
    {
        $this->db()->run("INSERT INTO container_catalog (slug, customer_enabled, cpu_percent, memory_mb, updated_at) VALUES ('vaultwarden', 1, 50, 256, ?)", [gmdate('c')]);
        $this->post('/my-containers/new/vaultwarden', ['f_DOMAIN' => 'http://localhost', 'f_SIGNUPS_ALLOWED' => 'false', 'f_ADMIN_TOKEN' => 'abcdefghijkl1234']);
        $row = $this->app_();
        $page = "/my-containers/{$row['id']}";
        $this->agent->succeed('compose.status', ['yaml' => 'services: {}', 'env_names' => ['WEB_PORT', 'DOMAIN', 'SIGNUPS_ALLOWED', 'ADMIN_TOKEN'], 'services' => []]);
        $body = $this->request('GET', $page)->body();
        self::assertStringContainsString('name="f_DOMAIN"', $body);
        self::assertStringNotContainsString('name="f_ADMIN_TOKEN"', $body);
        $deploys = $this->calls('compose.deploy');

        $this->post("$page/settings", ['f_DOMAIN' => "https://vault.example.com\nADMIN_TOKEN=x"]);
        self::assertSame($deploys, $this->calls('compose.deploy'), 'a value cannot smuggle in another');
        $this->post("$page/settings", ['f_ADMIN_TOKEN' => 'zzzzzzzzzzzz']);
        self::assertSame($deploys, $this->calls('compose.deploy'), 'nothing else can be changed');

        $this->post("$page/settings", ['f_DOMAIN' => 'https://vault.example.com', 'f_SIGNUPS_ALLOWED' => '', 'f_ADMIN_TOKEN' => 'zzzzzzzzzzzz']);
        self::assertSame("WEB_PORT=*****\nDOMAIN=https://vault.example.com\nSIGNUPS_ALLOWED=*****\nADMIN_TOKEN=*****\n", $this->lastCall('compose.deploy')['env']);
        self::assertStringNotContainsString('vault.example.com', (string) json_encode($this->db()->fetchAll("SELECT details FROM audit_logs WHERE action = 'compose.settings'")));
    }
}
