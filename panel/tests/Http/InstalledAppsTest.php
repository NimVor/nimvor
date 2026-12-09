<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** Websites → Installed applications: one list across the websites a person may see. */
final class InstalledAppsTest extends HttpTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $a = $this->seedUser('alice', 'customer');
        $b = $this->seedUser('bob', 'customer');
        $this->login('admin');
        $users = $this->app->container->get(UserRepository::class);
        $sites = $this->app->container->get(WebsiteService::class);
        $this->db = $this->app->container->get(Connection::class);
        $one = $sites->create(['domain' => 'alice-shop.test', 'kind' => 'php', 'php_version' => '8.3', 'owner_id' => (string) $a], (array) $users->find($admin));
        $two = $sites->create(['domain' => 'bob-blog.test', 'kind' => 'php', 'php_version' => '8.3', 'owner_id' => (string) $b], (array) $users->find($admin));
        foreach ([[$one, 'wordpress', 'succeeded', '6.5'], [$one, 'joomla', 'failed', ''], [$one, 'drupal', 'removed', '10'], [$two, 'grav', 'succeeded', '1.7']] as [$site, $app, $st, $v]) {
            $this->db->run('INSERT INTO app_installs (website_id, app, path, status, version, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$site, $app, 'public_html', $st, $v, gmdate('c')]);
        }
    }

    private function as(string $user): void
    {
        $this->login($user);
    }

    public function testAnAdministratorSeesEveryInstalledApplicationButNotFailedOrRemovedOnes(): void
    {
        $body = $this->request('GET', '/installed-apps')->body();
        foreach (['WordPress', 'alice-shop.test', 'bob-blog.test', 'Grav'] as $want) {
            self::assertStringContainsString($want, $body);
        }
        self::assertStringNotContainsString('Joomla', $body, 'a failed installation is not an installed application');
        self::assertStringNotContainsString('Drupal', $body, 'a removed one is gone');
    }

    public function testACustomerSeesOnlyTheirOwnWebsites(): void
    {
        $this->as('alice');
        $body = $this->request('GET', '/installed-apps')->body();
        self::assertStringContainsString('WordPress', $body);
        self::assertStringNotContainsString('bob-blog.test', $body);
        self::assertStringNotContainsString('Grav', $body);
    }

    public function testSearchNarrowsTheList(): void
    {
        $body = $this->request('GET', '/installed-apps', [], [], '', ['q' => 'bob'])->body();
        self::assertStringContainsString('bob-blog.test', $body);
        self::assertStringNotContainsString('alice-shop.test', $body);
        self::assertStringContainsString('No installed application matches', $this->request('GET', '/installed-apps', [], [], '', ['q' => 'zzzz'])->body());
    }

    public function testANewerReleaseShowsAsANoticeOnly(): void
    {
        $file = sys_get_temp_dir() . '/nim-appupd-http-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($file, json_encode(['checked_at' => time(), 'versions' => ['wordpress' => '6.6.1']]));
        $this->app->container->instance(\NimVor\Services\AppUpdateService::class, new \NimVor\Services\AppUpdateService($file));
        $this->db->run("UPDATE app_installs SET version = '6.5.2' WHERE app = 'wordpress'");
        self::assertStringContainsString('Update available: 6.6.1', $this->request('GET', '/installed-apps')->body());
        $this->db->run("UPDATE app_installs SET version = '6.6.1' WHERE app = 'wordpress'");
        self::assertStringNotContainsString('Update available', $this->request('GET', '/installed-apps')->body());
        @unlink($file);
    }
}
