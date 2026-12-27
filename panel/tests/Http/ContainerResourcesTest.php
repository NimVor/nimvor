<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Services\ContainerCustomerService;
use NimVor\Tests\Support\HttpTestCase;

/** Choosing CPU, memory and a domain at deployment, and changing the limits afterwards. */
final class ContainerResourcesTest extends HttpTestCase
{
    private const JOB = 'a1b2c3d4e5f60718';
    private const YAML = "services:\n  web:\n    image: x\n";

    private int $ann;
    private int $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->ann = $this->seedUser('ann', 'customer');
        $now = gmdate('c');
        $this->db()->run("INSERT INTO feature_lists (name, created_at, updated_at) VALUES ('apps', ?, ?)", [$now, $now]);
        $list = $this->db()->lastInsertId();
        $this->db()->run("INSERT INTO feature_list_enabled (list_id, feature) VALUES (?, 'containers'), (?, 'type_proxy'), (?, 'ssl')", [$list, $list, $list]);
        $this->db()->run("INSERT INTO plans (name, feature_list_id, max_containers, container_memory_mb, max_running_containers, created_at, updated_at) VALUES ('p', ?, 10, 4096, 3, ?, ?)", [$list, $now, $now]);
        $this->plan = $this->db()->lastInsertId();
        $this->db()->run('UPDATE users SET plan_id = ? WHERE id = ?', [$this->plan, $this->ann]);
        foreach (['wordpress', 'nextcloud', 'vaultwarden'] as $slug) {
            $this->db()->run('INSERT INTO container_catalog (slug, customer_enabled, cpu_percent, memory_mb, updated_at) VALUES (?, 1, 50, 512, ?)', [$slug, $now]);
        }
        $this->agent->succeed('container.free_ports', ['ports' => [20000]]);
        $this->agent->succeed('compose.deploy', ['job_id' => self::JOB]);
        $this->agent->succeed('compose.status', ['yaml' => self::YAML, 'env_names' => ['WEB_PORT', 'DOMAIN'], 'services' => []]);
        $this->agent->succeed('compose.logs', ['log' => '']);
        $this->agent->succeed('compose.stats', ['apps' => []]);
        $this->agent->succeed('jobs.get', ['status' => 'running']);
        $this->login('ann');
    }

    private function db(): Connection
    {
        return $this->app->container->get(Connection::class);
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        return (array) $this->db()->fetch('SELECT * FROM compose_apps ORDER BY id DESC LIMIT 1');
    }

    /** @return array<string, string> a valid form for the template */
    private function form(string $slug): array
    {
        $out = [];
        foreach (\NimVor\Services\ContainerTemplateCatalog::find($slug)['fields'] as $f) {
            if ($f['type'] !== 'port') {
                $out['f_' . $f['key']] = $f['type'] === 'password' ? 'abcdefghijkl1234' : (string) ($f['default'] ?? '');
            }
        }
        return $out;
    }

    public function testTheAccountChoosesResourcesWithinThePlanAndSeesThemBeforeDeploying(): void
    {
        $form = $this->form('wordpress');
        $review = $this->post('/my-containers/new/wordpress', $form + ['cpu_percent' => '100', 'memory_mb' => '1024', 'review' => '1'])->body();
        self::assertStringContainsString('2048 MB', $review);
        self::assertStringContainsString('name="memory_mb" value="1024"', $review);
        self::assertSame(0, $this->calls('compose.deploy'), 'reviewing makes nothing');

        foreach ([['memory_mb' => '256'], ['cpu_percent' => '10'], ['memory_mb' => '4096']] as $bad) {
            self::assertSame(422, $this->post('/my-containers/new/wordpress', $form + $bad)->status(), (string) json_encode($bad));
        }
        self::assertSame(0, $this->calls('compose.deploy'));

        $this->post('/my-containers/new/wordpress', $form + ['cpu_percent' => '100', 'memory_mb' => '1024']);
        self::assertSame(['cpu_percent' => 100, 'memory_mb' => 1024], $this->lastCall('compose.deploy')['tenant']);
        self::assertSame(['200', '2048'], array_map('strval', [$this->row()['cpu_percent'], $this->row()['memory_mb']]));
    }

    public function testResizingHoldsTheLargerUntilTheJobSaysWhichIsReal(): void
    {
        $this->post('/my-containers/new/vaultwarden', $this->form('vaultwarden'));
        $id = (int) $this->row()['id'];
        $url = "/my-containers/$id/resources";
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        self::assertStringContainsString('action="' . $url . '"', $this->request('GET', "/my-containers/$id")->body());

        $this->post($url, ['cpu_percent' => '50', 'memory_mb' => '8192']);
        $this->post($url, ['cpu_percent' => '50', 'memory_mb' => '64']);
        self::assertSame(1, $this->calls('compose.deploy'), 'outside the plan and below the minimum');

        $this->agent->succeed('jobs.get', ['status' => 'running']);
        $this->post($url, ['cpu_percent' => '100', 'memory_mb' => '2048']);
        $sent = $this->lastCall('compose.deploy');
        self::assertSame([['cpu_percent' => 100, 'memory_mb' => 2048], (string) $this->ann, self::YAML], [$sent['tenant'], $sent['owner'], $sent['yaml']]);
        self::assertStringContainsString('DOMAIN=*****', $sent['env']);
        self::assertSame(2048, (int) $this->row()['memory_mb']);
        $this->post($url, ['cpu_percent' => '50', 'memory_mb' => '512']);
        self::assertSame(2, $this->calls('compose.deploy'), 'one change at a time');

        // The new limits did not work: the old ones are what counts again.
        $this->agent->succeed('jobs.get', ['status' => 'failed', 'error' => 'it stopped']);
        $this->request('GET', "/my-containers/$id");
        self::assertSame(['512', '50', ''], array_map('strval', [$this->row()['memory_mb'], $this->row()['cpu_percent'], $this->row()['pending_limits']]));

        $this->agent->succeed('jobs.get', ['status' => 'running']);
        $this->post($url, ['cpu_percent' => '100', 'memory_mb' => '1024']);
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->request('GET', "/my-containers/$id");
        self::assertSame(['1024', '100', ''], array_map('strval', [$this->row()['memory_mb'], $this->row()['cpu_percent'], $this->row()['pending_limits']]));
    }

    public function testADomainChosenAtDeploymentIsPublishedOnceWhenTheApplicationIsUp(): void
    {
        $form = $this->form('nextcloud');
        foreach (['not a domain', '192.0.2.1'] as $bad) {
            self::assertSame(422, $this->post('/my-containers/new/nextcloud', $form + ['domain' => $bad])->status(), $bad);
        }
        self::assertSame(0, $this->calls('compose.deploy'));

        $this->post('/my-containers/new/nextcloud', $form + ['domain' => 'Cloud.Example.com']);
        self::assertStringContainsString('TRUSTED_DOMAINS=localhost cloud.example.com', $this->lastCall('compose.deploy')['env']);
        self::assertSame('cloud.example.com', $this->row()['pending_domain']);
        self::assertSame(422, $this->post('/my-containers/new/nextcloud', $form + ['domain' => 'cloud.example.com'])->status(), 'spoken for');
        $this->app->container->get(ContainerCustomerService::class)->settlePending();
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM websites'), 'not before it is up');

        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->app->container->get(ContainerCustomerService::class)->settlePending();
        $this->app->container->get(ContainerCustomerService::class)->settlePending();
        $sites = $this->db()->fetchAll('SELECT domain, owner_id, proxy_pass FROM websites');
        self::assertSame([['domain' => 'cloud.example.com', 'owner_id' => $this->ann, 'proxy_pass' => 'http://127.0.0.1:20000']], $sites);
        self::assertSame(1, $this->calls('compose.deploy'), 'it already knows its address');
        self::assertSame('', $this->row()['pending_domain']);
    }

    public function testADeploymentThatFailsPublishesNothing(): void
    {
        $this->post('/my-containers/new/vaultwarden', $this->form('vaultwarden') + ['domain' => 'git.example.com']);
        $this->agent->succeed('jobs.get', ['status' => 'failed', 'error' => 'no']);
        $this->app->container->get(ContainerCustomerService::class)->settlePending();
        self::assertSame([0, ''], [(int) $this->db()->scalar('SELECT COUNT(*) FROM websites'), $this->row()['pending_domain']]);
    }

    public function testAnAdministratorFindsAccountsPageByPageAndChangesLimits(): void
    {
        $this->post('/my-containers/new/vaultwarden', $this->form('vaultwarden'));
        $id = (int) $this->row()['id'];
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->request('GET', "/my-containers/$id");
        self::assertSame(403, $this->post("/containers/accounts/$id/resources", ['cpu_percent' => '60', 'memory_mb' => '600'])->status());
        for ($i = 0; $i < 11; $i++) {
            $u = $this->seedUser("zed$i", 'customer');
            $this->db()->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, template, containers, running, created_at, updated_at) VALUES (1, ?, ?, '', 'failed', 'ghost', 1, 0, 'x', 'x')", [$u, "z$i"]);
        }
        $this->login('admin');
        $first = $this->request('GET', '/containers/accounts')->body();
        self::assertStringContainsString('Page 1 of 2 (12 accounts)', $first);
        $found = $this->request('GET', '/containers/accounts', query: ['q' => 'vaultwarden'])->body();
        self::assertStringNotContainsString('>z1</a>', $found);
        self::assertStringContainsString('action="/containers/accounts/' . $id . '/resources"', $found);
        self::assertStringContainsString('Nothing matches', $this->request('GET', '/containers/accounts', query: ['q' => 'ann', 'state' => 'failed'])->body());
        $this->post("/containers/accounts/$id/resources", ['cpu_percent' => '60', 'memory_mb' => '600']);
        self::assertSame(['cpu_percent' => 60, 'memory_mb' => 600], $this->lastCall('compose.deploy')['tenant']);
        self::assertSame((string) $this->ann, $this->lastCall('compose.deploy')['owner']);
    }

    public function testChangingSettingsCannotStartMoreThanThePlanRuns(): void
    {
        $this->post('/my-containers/new/vaultwarden', $this->form('vaultwarden'));
        $id = (int) $this->row()['id'];
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->request('GET', "/my-containers/$id");
        $this->db()->run('UPDATE compose_apps SET running = 0');
        $this->db()->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, containers, running, created_at, updated_at) VALUES (1, ?, 'other', '', 'ready', 3, 1, 'x', 'x')", [$this->ann]);
        $this->post("/my-containers/$id/settings", ['f_DOMAIN' => 'https://v.example.com']);
        self::assertSame(1, $this->calls('compose.deploy'), 'a change of settings starts the application');
    }
}
