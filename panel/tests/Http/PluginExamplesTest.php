<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Plugins\PluginManager;
use NimVor\Support\Events;
use NimVor\Tests\Support\HttpTestCase;

/**
 * The example plugins in plugins/ are the code the plugin developer guide quotes. They are installed, enabled and used here exactly as an
 * administrator would, so what the guide shows is known to work.
 */
final class PluginExamplesTest extends HttpTestCase
{
    private string $pluginDir;

    protected function setUp(): void
    {
        $this->pluginDir = sys_get_temp_dir() . '/nim-examples-' . bin2hex(random_bytes(4));
        mkdir($this->pluginDir, 0o755);
        foreach (['example-status', 'example-licensed', 'example-backup-notifier', 'example-activity-log'] as $p) {
            exec('cp -r ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/' . $p) . ' ' . escapeshellarg($this->pluginDir . '/'));
        }
        exec('chmod -R go-w ' . escapeshellarg($this->pluginDir));
        $this->config = ['plugins' => ['path' => $this->pluginDir]];
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->pluginDir));
        parent::tearDown();
    }

    private function enable(string $name): void
    {
        $this->post('/admin/plugins/' . $name . '/toggle', ['enabled' => '1']);
        self::assertContains($name, $this->app->container->get(PluginManager::class)->enabledNames(), $name . ' was not enabled: ' . (string) $this->flash('error'));
        $this->app = $this->makeApp();      // the plugin boots when the panel starts a request
        $this->login('admin');
    }

    private function db(): Connection
    {
        return $this->app->container->get(Connection::class);
    }

    private function events(): Events
    {
        return $this->app->container->get(Events::class);
    }

    private function audit(string $action): int
    {
        return (int) $this->db()->scalar('SELECT COUNT(*) FROM audit_logs WHERE action = ?', [$action]);
    }

    public function testTheSchedulerLoadsPluginsSoTheirListenersHearTheBackupEventsItRaises(): void
    {
        $this->enable('example-backup-notifier');
        $this->request('GET', '/plugins/example-backup-notifier'); // the plugin creates its table when it first runs
        $before = (int) $this->db()->scalar('SELECT COUNT(*) FROM plugin_example_backup_notifier_events');

        // A process with no web request (like bin/nimvor schedule:run) hears nothing until it boots the plugins, which that command now does.
        $cli = $this->makeApp();
        $cli->container->get(Events::class)->dispatch('backup.failed', ['backup' => ['id' => 2, 'domain' => 'b.example']]);
        self::assertSame($before, (int) $this->db()->scalar('SELECT COUNT(*) FROM plugin_example_backup_notifier_events'), 'not booted: nothing is heard');

        $cli->container->get(\NimVor\Plugins\PluginManager::class)->boot(new \NimVor\Http\Router());
        $cli->container->get(Events::class)->dispatch('backup.failed', ['backup' => ['id' => 3, 'domain' => 'c.example']]);
        self::assertSame($before + 1, (int) $this->db()->scalar('SELECT COUNT(*) FROM plugin_example_backup_notifier_events'), 'booted the way the scheduler does it: the plugin hears it');
        // The routes and menu entries a plugin adds in that process go to a router nobody uses: the web router is untouched.
        self::assertSame(200, $this->request('GET', '/plugins/example-backup-notifier')->status());
    }

    public function testTheSchedulerCommandBootsThePlugins(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/nimvor');
        $at = strpos($src, "case 'schedule:run':");
        self::assertNotFalse($at);
        $block = substr($src, $at, 2500);
        self::assertStringContainsString('PluginManager::class)->boot(new \\NimVor\\Http\\Router())', $block);
        self::assertLessThan((int) strpos($block, 'ServerService::class)->all()'), (int) strpos($block, 'PluginManager'), 'before the pass starts');
    }

    public function testEveryExampleIsAValidPlugin(): void
    {
        foreach ($this->app->container->get(PluginManager::class)->discover() as $name => $p) {
            self::assertSame([], $p['problems'], $name);
            self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) $p['manifest']['version'], $name);
            self::assertNotSame('', (string) ($p['manifest']['license'] ?? ''), $name . ' needs a licence');
        }
    }

    public function testTheBackupNotifierKeepsAHistoryReadsTheRealErrorAndOnlyEditorsChangeSettings(): void
    {
        $this->enable('example-backup-notifier');
        $this->db()->run("INSERT INTO backups (id, kind, domain, status, error, size, created_at) VALUES (7, 'website', 'shop.example', 'failed', 'Disk is full', 0, ?)", [gmdate('c')]);
        $this->db()->run("INSERT INTO backups (id, kind, domain, status, error, size, created_at) VALUES (8, 'website', 'blog.example', 'completed', '', 2048, ?)", [gmdate('c')]);
        // The events carry the backup as it was before its result was saved (no error text): the plugin reads the row again.
        $this->events()->dispatch('backup.failed', ['backup' => ['id' => 7, 'domain' => 'shop.example', 'status' => 'running', 'error' => '']]);
        $this->events()->dispatch('backup.completed', ['backup' => ['id' => 8, 'domain' => 'blog.example', 'status' => 'running']]);
        $page = $this->request('GET', '/plugins/example-backup-notifier')->body();
        foreach (['shop.example', 'Disk is full', 'blog.example', '2048 bytes', 'failed', 'completed'] as $needle) {
            self::assertStringContainsString($needle, $page, $needle);
        }
        // A failing listener never breaks the panel: a payload without a backup is recorded as an empty row, not an exception.
        $this->events()->dispatch('backup.failed', []);
        self::assertSame(200, $this->request('GET', '/plugins/example-backup-notifier')->status());

        // Settings: a bad address is refused, a good one is saved and audited without the address itself.
        $bad = $this->post('/plugins/example-backup-notifier/settings', ['webhook_url' => 'http://insecure.example/x']);
        self::assertSame(422, $bad->status());
        self::assertStringContainsString('must be a valid https://', $bad->body());
        $this->post('/plugins/example-backup-notifier/settings', ['webhook_url' => 'https://hooks.example.com/secret-token']);
        self::assertSame('https://hooks.example.com/secret-token', $this->app->container->get(\NimVor\Repositories\SettingRepository::class)->all()['plugin.example-backup-notifier.webhook_url']);
        $details = (string) $this->db()->scalar("SELECT details FROM audit_logs WHERE action = 'plugin.example-backup-notifier.settings.update'");
        self::assertStringNotContainsString('secret-token', $details);
        self::assertStringContainsString('"webhook":"set"', $details);

        $this->post('/plugins/example-backup-notifier/clear');
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM plugin_example_backup_notifier_events'));
        self::assertSame(1, $this->audit('plugin.example-backup-notifier.history.clear'));

        // A user who may only view: sees the page, not the Webhook link, and cannot change anything.
        $roles = $this->app->container->get(\NimVor\Repositories\RoleRepository::class);
        $roleId = $roles->create('backup-viewer', 'Backup viewer', 'May only look at the backup history');
        $roles->setPermissions($roleId, ['dashboard.view', 'plugin.example-backup-notifier.view']);
        $this->app->container->get(\NimVor\Repositories\UserRepository::class)->create([
            'username' => 'viewer', 'email' => 'viewer@example.test', 'display_name' => '', 'password_hash' => (new \NimVor\Security\PasswordHasher())->hash('a-long-test-password'), 'role_id' => $roleId, 'is_active' => true,
        ]);
        $this->app = $this->makeApp();
        $this->login('viewer');
        $view = $this->request('GET', '/plugins/example-backup-notifier');
        self::assertSame(200, $view->status());
        self::assertStringNotContainsString('/plugins/example-backup-notifier/settings', $view->body());
        self::assertSame(403, $this->request('GET', '/plugins/example-backup-notifier/settings')->status());
        self::assertSame(403, $this->post('/plugins/example-backup-notifier/clear')->status());
    }

    public function testTheActivityLogRecordsTheLifecycleEventsFiltersThemAndHasAPageWithAParameter(): void
    {
        $this->enable('example-activity-log');
        // The real paths: the panel's own services fire the events.
        $svc = $this->app->container->get(\NimVor\Services\WebsiteService::class);
        $actor = (array) $this->app->container->get(\NimVor\Repositories\UserRepository::class)->find((int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'"));
        $a = $svc->create(['domain' => 'shop.example', 'kind' => 'static'], $actor);
        $svc->create(['domain' => 'blog.example', 'kind' => 'static'], $actor);
        $sites = $this->app->container->get(\NimVor\Repositories\WebsiteRepository::class);
        $site = (array) $sites->find(1, $a, null);
        $svc->patch($site, ['hsts' => 1], 'website.update');
        $this->events()->dispatch('website.moved', ['website' => $site]);
        $this->agent->succeed('sites.delete', ['trash' => 'kept']);
        $svc->delete((array) $sites->find(1, $a, null), false, false);

        $link = '/plugins/example-activity-log/site/';
        self::assertSame(6, substr_count($this->request('GET', '/plugins/example-activity-log')->body(), $link), 'created twice, updated, moved, deleting and deleted');
        $created = $this->request('GET', '/plugins/example-activity-log', [], [], '', ['event' => 'website.created'])->body();
        self::assertSame(2, substr_count($created, $link));
        self::assertSame(1, substr_count($this->request('GET', '/plugins/example-activity-log', [], [], '', ['event' => 'website.deleted'])->body(), $link));
        self::assertSame(6, substr_count($this->request('GET', '/plugins/example-activity-log', [], [], '', ['event' => 'nonsense'])->body(), $link), 'an unknown filter is ignored');
        self::assertStringContainsString('static, PHP none, HTTP', $created);
        // The route parameter {id} arrives as a string.
        self::assertSame(5, substr_count($this->request('GET', '/plugins/example-activity-log/site/' . $a)->body(), $link . $a));
        self::assertSame(404, $this->request('GET', '/plugins/example-activity-log/site/9999')->status());
    }

    public function testTheLicensedExampleCannotBeEnabledUntilItsAuthenticationIsAcceptedAndThenWorks(): void
    {
        $m = $this->app->container->get(PluginManager::class);
        $this->post('/admin/plugins/example-licensed/toggle', ['enabled' => '1']);
        self::assertStringContainsString('must be authenticated', (string) $this->flash('error'));
        $this->post('/admin/plugins/example-licensed/authenticate', ['license_key' => 'WRONG']);
        self::assertStringContainsString('not valid', (string) $this->flash('error'));
        self::assertFalse($m->isAuthenticated('example-licensed'));
        $this->post('/admin/plugins/example-licensed/authenticate', ['license_key' => 'NIMVOR-DEMO', 'email' => 'me@example.com']);
        self::assertTrue($m->isAuthenticated('example-licensed'));
        $this->enable('example-licensed');

        $this->agent->succeed('system.info', ['agent_version' => '2.47.2', 'system' => ['hostname' => 'srv1', 'kernel' => '6.8.0', 'architecture' => 'x86_64', 'uptime_seconds' => 90061]]);
        $this->post('/plugins/example-licensed/settings', ['licensee' => 'Dana Example']);
        $page = $this->request('GET', '/plugins/example-licensed')->body();
        foreach (['Dana Example', 'srv1', '6.8.0', '2.47.2'] as $needle) {
            self::assertStringContainsString($needle, $page, $needle);
        }
        $dl = $this->request('GET', '/plugins/example-licensed', [], [], '', ['download' => '1']);
        self::assertStringContainsString('attachment', (string) $dl->header('Content-Disposition'));
        self::assertSame('srv1', json_decode($dl->body(), true)['hostname']);
        self::assertSame(1, $this->audit('plugin.example-licensed.report.download'));
        self::assertSame(1, $this->audit('plugin.example-licensed.settings.update'));
    }
}
