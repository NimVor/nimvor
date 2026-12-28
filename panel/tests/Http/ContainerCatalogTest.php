<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ContainerCatalogTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('op', 'operator');
        $this->seedUser('res', 'reseller');
        $this->login('admin');
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }

    private function save(string $slug, array $over = []): \NimVor\Http\Response
    {
        return $this->post("/containers/catalog/$slug", $over + ['customer_enabled' => '1', 'cpu_percent' => '75', 'memory_mb' => '600', 'title' => '', 'description' => '', 'versions' => '']);
    }

    public function testSettingsAreSavedShownAndValidated(): void
    {
        self::assertSame(303, $this->save('ghost', ['title' => 'Our <blog>', 'versions' => "6.90-alpine\n6.85-alpine, 6.90-alpine"])->status());
        $row = $this->db()->fetch("SELECT * FROM container_catalog WHERE slug = 'ghost'");
        self::assertSame(['1', '600', "6.90-alpine\n6.85-alpine"], [(string) $row['customer_enabled'], (string) $row['memory_mb'], $row['versions']]);
        $list = $this->request('GET', '/containers/catalog', query: ['q' => 'ghost'])->body();
        self::assertStringContainsString('Our &lt;blog&gt;', $list);
        self::assertStringContainsString('offered', $list);
        foreach ([['memory_mb' => '1'], ['cpu_percent' => 'x'], ['versions' => 'latest'], ['versions' => 'a b;c'], ['title' => str_repeat('t', 61)]] as $bad) {
            self::assertSame(422, $this->save('ghost', $bad)->status(), (string) json_encode($bad));
        }
        self::assertSame('600', (string) $this->db()->scalar("SELECT memory_mb FROM container_catalog WHERE slug = 'ghost'"));
        self::assertSame(404, $this->save('nope')->status());
    }

    public function testANewerReleaseIsPointedOutAgainstTheApprovedVersion(): void
    {
        $file = sys_get_temp_dir() . '/nimvor-releases-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($file, json_encode(['checked_at' => time(), 'versions' => ['ghost' => '7.0.1']]));
        $this->app->container->instance(\NimVor\Services\AppUpdateService::class, new \NimVor\Services\AppUpdateService($file));
        self::assertStringContainsString('new release 7.0.1', $this->request('GET', '/containers/catalog')->body());
        self::assertStringContainsString('released 7.0.1', $this->request('GET', '/containers/catalog/ghost')->body());
        $this->save('ghost', ['versions' => '7.0-alpine']);
        self::assertStringNotContainsString('new release', $this->request('GET', '/containers/catalog')->body());
        $this->save('ghost', ['versions' => '6']);
        $policy = $this->app->container->get(\NimVor\Services\ContainerCatalogPolicy::class);
        foreach ([1, 2] as $ignored) {
            $policy->announceReleases($this->app->container->get(\NimVor\Services\AppUpdateService::class), $this->app->container->get(\NimVor\Services\NotificationService::class));
        }
        self::assertSame(['A newer release of ghost is out: 7.0.1'], array_column($this->db()->fetchAll("SELECT title FROM notifications WHERE kind = 'container' AND owner_id IS NULL"), 'title'), 'told once, to administrators');
        unlink($file);
    }

    public function testATemplateKeptFromAccountsCannotBeOffered(): void
    {
        self::assertSame(422, $this->save('adminer')->status());
        self::assertSame(303, $this->save('adminer', ['customer_enabled' => ''])->status());
        self::assertStringContainsString('Never offered', $this->request('GET', '/containers/catalog/adminer')->body());
    }

    public function testOnlyWholeServerAdministratorsManageTheCatalog(): void
    {
        foreach (['op', 'res'] as $who) {
            $this->login($who);
            foreach (['/containers/catalog', '/containers/catalog/ghost', '/containers/plans'] as $path) {
                self::assertContains($this->request('GET', $path)->status(), [302, 403], "$who $path");
            }
            self::assertContains($this->save('ghost')->status(), [302, 403], $who);
        }
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_catalog'));
    }

    public function testAPlanGetsItsAllocationAndApplications(): void
    {
        $this->db()->run("INSERT INTO plans (name, created_at, updated_at) VALUES ('Apps', ?, ?)", [gmdate('c'), gmdate('c')]);
        $id = $this->db()->lastInsertId();
        self::assertStringContainsString('Apps', $this->request('GET', '/plans')->body());
        $this->post("/containers/plans/$id", ['max_containers' => '5', 'max_running_containers' => '', 'container_cpu_percent' => '200', 'container_memory_mb' => '2048', 'container_storage_mb' => '5000', 'max_container_domains' => '3', 'container_backup_mb' => '900', 'container_updates' => '1', 'apps' => ['ghost', 'adminer', 'nope', 'wordpress']]);
        $plan = $this->db()->fetch('SELECT * FROM plans WHERE id = ?', [$id]);
        self::assertSame(['5', '0', '200', '2048'], array_map('strval', [$plan['max_containers'], $plan['max_running_containers'], $plan['container_cpu_percent'], $plan['container_memory_mb']]));
        self::assertSame(['5000', '3'], array_map('strval', [$plan['container_storage_mb'], $plan['max_container_domains']]));
        self::assertSame(['900', '1'], array_map('strval', [$plan['container_backup_mb'], $plan['container_updates']]));
        $page = $this->request('GET', '/plans')->body();
        self::assertStringContainsString('name="container_storage_mb" value="5000"', $page);
        self::assertStringContainsString('name="max_container_domains" value="3"', $page);
        self::assertSame(['ghost', 'wordpress'], array_column($this->db()->fetchAll('SELECT slug FROM plan_container_apps ORDER BY slug'), 'slug'), 'templates kept from accounts are not stored');
        $this->post("/containers/plans/$id", ['max_containers' => '-1']);
        self::assertSame('5', (string) $this->db()->scalar('SELECT max_containers FROM plans WHERE id = ?', [$id]));
    }

    public function testDeployingUsesAnApprovedVersionOnly(): void
    {
        $this->save('adminer', ['customer_enabled' => '', 'versions' => "5.6.0\n5.5.1"]);
        $this->agent->succeed('compose.deploy', ['job_id' => 'aaaaaaaaaaaaaaaa']);
        $this->agent->succeed('container.free_ports', ['ports' => [20000]]);
        self::assertStringContainsString('<option>5.6.0</option>', $this->request('GET', '/containers/templates/adminer')->body());
        self::assertSame(422, $this->post('/containers/templates/adminer', ['name' => 'a1', 'version' => '1.0', 'f_WEB_PORT' => '20000'])->status());
        $this->post('/containers/templates/adminer', ['name' => 'a2', 'version' => '5.5.1', 'f_WEB_PORT' => '20000']);
        self::assertStringContainsString('image: adminer:5.5.1', (string) $this->lastCall('compose.deploy')['yaml']);
        $this->post('/containers/templates/adminer', ['name' => 'a3', 'f_WEB_PORT' => '20001']);
        self::assertStringContainsString('image: adminer:5.6.0', (string) $this->lastCall('compose.deploy')['yaml']);
    }

    public function testTheCatalogIsFilteredPagedAndOfferedWithOneButton(): void
    {
        $page = $this->request('GET', '/containers/catalog', query: ['q' => 'ghost'])->body();
        self::assertStringContainsString('1 application', $page);
        self::assertStringNotContainsString('Nextcloud', $page);
        self::assertStringContainsString('page=2', $this->request('GET', '/containers/catalog')->body());
        $this->post('/containers/catalog/ghost/offer', ['offer' => '1']);
        self::assertStringContainsString('Ghost', $this->request('GET', '/containers/catalog', query: ['status' => 'offered'])->body());
        $this->post('/containers/catalog/ghost/offer', ['offer' => '0']);
        self::assertStringContainsString('No application matches', $this->request('GET', '/containers/catalog', query: ['status' => 'offered'])->body());
        self::assertStringContainsString('cat-environment', $this->request('GET', '/containers/catalog/ghost')->body());
    }
}
