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

    public function testAnApplicationHasOneDashboardWithTabs(): void
    {
        $id = $this->app('nextcloud');
        $this->agent->succeed('compose.status', $this->live('nextcloud') + ['yaml' => 'services: {}']);
        $this->agent->succeed('compose.logs', ['log' => 'hello']);
        $this->agent->succeed('compose.stats', ['apps' => [['name' => 'nextcloud', 'services' => [['service' => 'db', 'state' => 'running', 'restarts' => 1, 'cpu_percent' => 2.5, 'mem_bytes' => 1048576]]]]]);
        $page = $this->request('GET', "/containers/compose/$id")->body();
        foreach (['overview', 'containers', 'configuration', 'resources', 'domains', 'storage', 'environment', 'logs', 'updates', 'activity'] as $tab) {
            self::assertStringContainsString('data-bs-target="#' . $tab . '"', $page, $tab);
        }
        self::assertStringContainsString('nextcloud-db-1', $page);
        self::assertStringContainsString('2.5 %', $page);
        // An application an administrator wrote has no account backups.
        self::assertStringNotContainsString('data-bs-target="#backups"', $page);

        $this->agent->succeed('compose.storage', ['volumes' => [['name' => 'nextcloud_data', 'size_mb' => 10, 'size_known' => true]], 'total_mb' => 10, 'complete' => true]);
        $storage = $this->request('GET', "/containers/compose/$id/storage")->body();
        self::assertStringContainsString('nextcloud_data', $storage);
        self::assertStringNotContainsString('<html', $storage);
    }

    public function testAnAccountsApplicationCanBeBackedUpFromItsDashboard(): void
    {
        $id = $this->app('u2-wordpress');
        $cust = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'cust'");
        $this->db()->run("UPDATE compose_apps SET containers = 2, template = 'wordpress', owner_user_id = ? WHERE id = ?", [$cust, $id]);
        $this->db()->run("INSERT INTO plans (name, container_backup_mb, created_at, updated_at) VALUES ('p', 500, ?, ?)", [gmdate('c'), gmdate('c')]);
        $this->db()->run('UPDATE users SET plan_id = ? WHERE id = ?', [$this->db()->lastInsertId(), $cust]);
        $this->agent->succeed('compose.backups', ['backups' => []]);
        $panel = $this->request('GET', "/containers/backups/$id/panel")->body();
        self::assertStringContainsString('name="back" value="app"', $panel);
        self::assertStringNotContainsString('<html', $panel);
        $res = $this->post("/containers/backups/$id/schedule", ['every' => 'daily', 'keep' => '3', 'back' => 'app']);
        self::assertSame("/containers/compose/$id#backups", $res->header('Location'));
        self::assertSame("/containers/compose/$id", $this->post("/containers/accounts/$id/suspend", ['back' => 'app'])->header('Location'));
    }

    public function testContainerHostingIsPartOfThePlanForm(): void
    {
        self::assertStringContainsString('Container hosting', $this->request('GET', '/plans')->body());
        $base = ['name' => 'Apps', 'container_section' => '1', 'container_enabled' => '1', 'max_containers' => '4', 'container_memory_mb' => '1024', 'container_backup_mb' => '100', 'apps' => ['wordpress']];
        self::assertSame('/plans', $this->post('/plans', $base)->header('Location'));
        self::assertStringContainsString('will not see Containers', (string) $this->flash('error'), 'the plan has no feature list that turns Containers on');
        $plan = $this->db()->fetch("SELECT * FROM plans WHERE name = 'Apps'");
        self::assertSame(['4', '1024', '100'], array_map('strval', [$plan['max_containers'], $plan['container_memory_mb'], $plan['container_backup_mb']]));
        self::assertSame('wordpress', $this->db()->scalar('SELECT slug FROM plan_container_apps WHERE plan_id = ?', [$plan['id']]));

        // Switching it off leaves the plan with no containers.
        $this->post('/plans', ['plan_id' => (string) $plan['id'], 'name' => 'Apps', 'container_section' => '1', 'container_memory_mb' => '1024']);
        self::assertSame(0, (int) $this->db()->scalar('SELECT max_containers FROM plans WHERE id = ?', [$plan['id']]));

        // Nothing is saved when the container part is wrong.
        $this->post('/plans', ['name' => 'Broken', 'container_section' => '1', 'container_enabled' => '1', 'max_containers' => '2']);
        self::assertNull($this->db()->scalar("SELECT id FROM plans WHERE name = 'Broken'"));
        self::assertSame('/plans', $this->request('GET', '/containers/plans')->header('Location'));
    }

    public function testTheAccountPageShowsItsApplications(): void
    {
        $id = $this->app('u2-wordpress');
        $cust = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'cust'");
        $this->db()->run('UPDATE compose_apps SET containers = 2, owner_user_id = ? WHERE id = ?', [$cust, $id]);
        $page = $this->request('GET', "/users/$cust/plan")->body();
        self::assertStringContainsString('u2-wordpress', $page);
        self::assertStringContainsString('name="back" value="account"', $page);
        self::assertSame("/users/$cust/plan", $this->post("/containers/accounts/$id/suspend", ['back' => 'account'])->header('Location'));
    }

    public function testTheImagePickerSearchesAndDownloadsForAdministratorsOnly(): void
    {
        $this->agent->succeed('image.list', ['images' => [['tags' => ['nginx:1.27'], 'size_mb' => 50.5]]]);
        $this->agent->succeed('image.search', ['results' => [['name' => 'nginx', 'official' => true, 'stars' => 9]]]);
        $this->agent->succeed('image.pull', ['job_id' => 'aaaaaaaaaaaaaaaa']);
        $found = (array) json_decode($this->request('GET', '/containers/images/lookup', query: ['q' => 'nginx', 'runtime' => 'docker'])->body(), true);
        self::assertSame('nginx:1.27', $found['local'][0]['ref']);
        self::assertSame('nginx', $found['results'][0]['name']);
        $pull = (array) json_decode($this->post('/containers/images/pull', ['picker' => '1', 'runtime' => 'docker', 'image' => 'nginx:1.27'])->body(), true);
        self::assertSame('aaaaaaaaaaaaaaaa', $pull['job_id']);
        $this->login('cust');
        self::assertContains($this->request('GET', '/containers/images/lookup')->status(), [302, 403]);
    }

    public function testAHostedApplicationThatWasNeverBackedUpSaysSo(): void
    {
        $id = $this->app('wiki');
        $this->db()->run('UPDATE compose_apps SET containers = 2 WHERE id = ?', [$id]);
        $this->agent->succeed('compose.status', $this->live('wiki') + ['yaml' => 'services: {}']);
        $page = $this->request('GET', "/containers/compose/$id")->body();
        self::assertStringContainsString('Automatic backups: off', $page);
        self::assertStringNotContainsString('1970-01-01', $page);
        $this->agent->succeed('compose.backups', ['backups' => []]);
        self::assertStringContainsString('No backup yet', $this->request('GET', "/containers/backups/$id/panel", query: ['brief' => '1'])->body());
    }

    public function testTablesAreSortedAndPagedOnTheServer(): void
    {
        $images = [];
        for ($i = 1; $i <= 30; $i++) {
            $images[] = ['id' => "id$i", 'tags' => [sprintf('img%02d:1', $i)], 'size_mb' => $i];
        }
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true]]]);
        $this->agent->succeed('image.list', ['images' => $images]);
        $page = $this->request('GET', '/containers/images', query: ['sort' => 'size', 'dir' => 'desc', 'per' => '12'])->body();
        self::assertStringContainsString('img30:1', $page);
        self::assertStringNotContainsString('img18:1', $page);
        self::assertStringContainsString('Page 1 of 3', $page);
        self::assertStringContainsString('img18:1', $this->request('GET', '/containers/images', query: ['sort' => 'size', 'dir' => 'desc', 'per' => '12', 'page' => '2'])->body());
        self::assertStringContainsString('Page 1 of 2', $this->request('GET', '/containers/images', query: ['per' => '7', 'sort' => 'nonsense'])->body(), 'an unknown size or column is ignored');
    }

    public function testAnAdministratorDeploysForAnAccountFromItsPage(): void
    {
        $now = gmdate('c');
        $cust = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'cust'");
        $this->db()->run("INSERT INTO feature_lists (name, created_at, updated_at) VALUES ('a', ?, ?)", [$now, $now]);
        $list = $this->db()->lastInsertId();
        $this->db()->run("INSERT INTO feature_list_enabled (list_id, feature) VALUES (?, 'containers')", [$list]);
        $this->db()->run("INSERT INTO plans (name, feature_list_id, max_containers, container_memory_mb, created_at, updated_at) VALUES ('p', ?, 6, 4096, ?, ?)", [$list, $now, $now]);
        $this->db()->run('UPDATE users SET plan_id = ? WHERE id = ?', [$this->db()->lastInsertId(), $cust]);
        $this->db()->run("INSERT INTO container_catalog (slug, customer_enabled, cpu_percent, memory_mb, updated_at) VALUES ('wordpress', 1, 50, 512, ?)", [$now]);
        $this->agent->succeed('container.free_ports', ['ports' => [20000]]);
        $this->agent->succeed('compose.deploy', ['job_id' => 'aaaaaaaaaaaaaaaa']);
        self::assertStringContainsString("/containers/accounts/$cust/deploy/wordpress", $this->request('GET', "/users/$cust/plan")->body());
        self::assertStringContainsString('Deploy for cust', $this->request('GET', "/containers/accounts/$cust/deploy/wordpress")->body());
        $res = $this->post("/containers/accounts/$cust/deploy/wordpress", ['f_DB_PASSWORD' => 'abcdefghijkl1234', 'f_DB_ROOT_PASSWORD' => 'abcdefghijkl5678']);
        self::assertStringStartsWith('/containers/compose/', (string) $res->header('Location'), (string) $this->flash('error'));
        self::assertSame((string) $cust, (string) $this->db()->scalar('SELECT owner_user_id FROM compose_apps'));
        self::assertSame((string) $cust, $this->lastCall('compose.deploy')['owner']);
        $this->agent->succeed('compose.backups', ['backups' => [['file' => 'f', 'at' => 'x', 'bytes' => 3145728]]]);
        self::assertStringStartsWith('3 of', $this->request('GET', "/containers/accounts/$cust/backup-usage")->body());
        $this->post('/logout');
        $this->login('cust');
        self::assertContains($this->request('GET', "/containers/accounts/$cust/deploy/wordpress")->status(), [302, 403]);
    }

    public function testContainerDefaultsAreSavedAndUsedByTheCreateForm(): void
    {
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true]]]);
        foreach (['', '/defaults', '/networking', '/storage'] as $section) {
            self::assertSame(200, $this->request('GET', '/containers/settings' . $section)->status(), $section);
        }
        $this->post('/containers/settings/defaults', ['restart' => 'always', 'start' => '0']);
        $this->post('/containers/settings/networking', ['network' => 'backend']);
        $form = $this->request('GET', '/containers/create')->body();
        self::assertMatchesRegularExpression('/value="always" selected/', $form);
        self::assertMatchesRegularExpression('/value="0" selected/', $form);
        self::assertStringContainsString('value="backend"', $form);
        $this->post('/containers/settings/networking', ['network' => 'a b']);
        self::assertStringContainsString('not a network name', (string) $this->flash('error'));
    }

    public function testAnAdministratorAddsCopiesAndDeletesCatalogApplications(): void
    {
        $yaml = "services:\n  web:\n    image: nginx:1.27\n    environment:\n      A: \${SITE_NAME:-mine}\n      B: \${DB_PASSWORD}\n    ports:\n      - \"127.0.0.1:\${WEB_PORT}:80\"\n";
        $this->agent->succeed('compose.validate', ['errors' => ['Service web: privileged is refused.']]);
        $form = ['new' => '1', 'slug' => 'mine', 'title' => 'Mine', 'category' => 'web', 'compose' => $yaml];
        self::assertStringContainsString('privileged is refused', $this->post('/containers/custom-templates', $form)->body());
        self::assertSame('0', (string) $this->db()->scalar('SELECT COUNT(*) FROM container_templates'));
        $this->agent->succeed('compose.validate', ['errors' => []]);
        self::assertSame('/containers/catalog/mine', $this->post('/containers/custom-templates', $form)->header('Location'));
        self::assertStringContainsString("DB_PASSWORD=", (string) $this->lastCall('compose.validate')['env']);
        self::assertSame(['SITE_NAME' => 'text', 'DB_PASSWORD' => 'password', 'WEB_PORT' => 'port'], array_column(\NimVor\Services\ContainerTemplateCatalog::find('mine')['fields'], 'type', 'key'));
        self::assertSame(200, $this->request('GET', '/containers/catalog/mine')->status());
        self::assertStringContainsString('Mine', $this->request('GET', '/containers/templates/mine')->body());
        self::assertStringContainsString('wordpress-copy', $this->request('GET', '/containers/custom-templates/new', query: ['from' => 'wordpress'])->body());
        self::assertStringContainsString('already exists', $this->post('/containers/custom-templates', ['slug' => 'wordpress'] + $form)->body());
        $this->post('/containers/custom-templates/wordpress/delete');
        self::assertNotNull(\NimVor\Services\ContainerTemplateCatalog::find('wordpress'));
        $this->post('/containers/custom-templates/mine/delete');
        self::assertNull(\NimVor\Services\ContainerTemplateCatalog::find('mine'));
        $this->post('/logout');
        $this->login('cust');
        self::assertContains($this->request('GET', '/containers/custom-templates/new')->status(), [302, 403]);
    }

    public function testTheDashboardNoticesThatADeploymentHasFinished(): void
    {
        $id = $this->app('mine');
        $this->db()->run("UPDATE compose_apps SET status = 'deploying', deployed = 0, job_id = 'aaaaaaaaaaaaaaaa' WHERE id = ?", [$id]);
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->request('GET', '/containers');
        self::assertSame('ready', (string) $this->db()->scalar('SELECT status FROM compose_apps WHERE id = ?', [$id]));
    }
}
