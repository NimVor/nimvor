<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Agent\AgentClient;
use NimVor\Plugins\PluginManager;
use NimVor\Services\AuditLogger;
use NimVor\Services\PluginCatalogService;
use NimVor\Tests\Support\HttpTestCase;

/** The plugin store page (search, filters, prices, installed and update markers, details data) and the authentication of paid plugins. */
final class PluginStoreCardsTest extends HttpTestCase
{
    private string $pluginDir;
    private string $state;
    private string $secret;
    /** @var array<string, array{0: int, 1: ?string}> */
    private array $web = [];
    private string $archive = 'bytes of an archive';
    private const MEDIA = 'https://nimvor.com/plugins/media/';

    protected function setUp(): void
    {
        $this->pluginDir = sys_get_temp_dir() . '/nim-cards-' . bin2hex(random_bytes(4));
        mkdir($this->pluginDir, 0o755);
        exec('cp -r ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/example-status') . ' ' . escapeshellarg($this->pluginDir . '/'));
        exec('cp -r ' . escapeshellarg(dirname(__DIR__, 3) . '/plugins/example-licensed') . ' ' . escapeshellarg($this->pluginDir . '/'));
        mkdir($this->pluginDir . '/paid-demo', 0o755);
        file_put_contents($this->pluginDir . '/paid-demo/plugin.json', (string) json_encode(['name' => 'paid-demo', 'title' => 'Paid demo', 'version' => '1.0.0', 'price_usd' => 19,
            'auth' => ['fields' => [['name' => 'license_key', 'label' => 'Licence key', 'type' => 'password', 'required' => true], ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => false]]],
            'permissions' => ['plugin.paid-demo.view' => 'View']]));
        file_put_contents($this->pluginDir . '/paid-demo/plugin.php', "<?php return function (\$ctx): void {};");
        file_put_contents($this->pluginDir . '/paid-demo/auth.php', "<?php return function (array \$v): bool|string {\n if (array_keys(\$v) !== ['license_key', 'email']) { return 'Unexpected values: ' . implode(',', array_keys(\$v)); }\n return \$v['license_key'] === 'GOOD-KEY' ? true : 'Licence not accepted.';\n};");
        exec('chmod -R go-w ' . escapeshellarg($this->pluginDir));
        $this->config = ['plugins' => ['path' => $this->pluginDir]];
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->state = sys_get_temp_dir() . '/nim-cards-state-' . bin2hex(random_bytes(4));
        mkdir($this->state, 0o700);
        $kp = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($kp);
        file_put_contents($this->state . '/plugin-keys', bin2hex(sodium_crypto_sign_publickey($kp)) . "\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->pluginDir) . ' ' . escapeshellarg($this->state));
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function entry(string $name, array $extra = []): array
    {
        return $extra + ['name' => $name, 'title' => ucfirst($name), 'version' => '1.0.0', 'description' => 'Does ' . $name . '.', 'author' => 'Someone', 'license' => 'Apache-2.0',
            'download' => 'https://nimvor.com/plugins/download/' . $name . '-1.0.0.tar.gz', 'sha256' => hash('sha256', $this->archive), 'size' => strlen($this->archive)];
    }

    /** @param list<array<string, mixed>> $plugins */
    private function catalog(array $plugins): PluginCatalogService
    {
        $body = (string) json_encode(['version' => 1, 'plugins' => $plugins]);
        $this->web = ['catalog.json' => [200, $body], 'catalog.json.sig' => [200, base64_encode(sodium_crypto_sign_detached($body, $this->secret))]];
        $fetch = function (string $url): array {
            foreach ($this->web as $suffix => $answer) {
                if (str_ends_with($url, '/' . $suffix)) {
                    return $answer;
                }
            }
            return [200, $this->archive];
        };
        $svc = new PluginCatalogService($this->app->container->get(AgentClient::class), $this->app->container->get(PluginManager::class), $this->app->container->get(AuditLogger::class), $this->state, $this->state . '/plugin-keys', '2.47.0', 'https://example.test/catalog.json', \Closure::fromCallable($fetch), []);
        $this->app->container->instance(PluginCatalogService::class, $svc);
        return $svc;
    }

    private function manager(): PluginManager
    {
        return $this->app->container->get(PluginManager::class);
    }

    public function testEntryFieldsAreCheckedAndWhatIsNotAsRequiredIsLeftOut(): void
    {
        $svc = $this->catalog([
            $this->entry('rich', ['category' => 'security', 'tags' => ['uptime', 'Bad Tag', 'x', 'status-page'], 'price_usd' => 19.5, 'icon' => self::MEDIA . str_repeat('a', 32) . '.png',
                'screenshots' => [self::MEDIA . str_repeat('b', 32) . '.jpg', 'https://evil.example/x.png', self::MEDIA . '../x.png'], 'changelog' => "Better.\nFaster.", 'updated' => '2026-12-10',
                'auth_fields' => [['name' => 'license_key', 'label' => 'Licence', 'type' => 'password'], ['name' => 'Bad Name', 'type' => 'text'], ['name' => 'x', 'type' => 'text'], ['name' => 'when', 'type' => 'date'], ['name' => 'license_key', 'type' => 'text']]]),
            $this->entry('plain', ['category' => 'nonsense', 'price_usd' => -5, 'icon' => 'https://evil.example/i.png', 'updated' => 'yesterday']),
            $this->entry('cheap', ['price_usd' => 0.1]),
        ]);
        $by = [];
        foreach ($svc->catalog(true)['plugins'] as $p) {
            $by[$p['name']] = $p;
        }
        self::assertSame('security', $by['rich']['category']);
        self::assertSame(['uptime', 'status-page'], $by['rich']['tags']);
        self::assertSame(19.5, $by['rich']['price_usd']);
        self::assertSame(self::MEDIA . str_repeat('a', 32) . '.png', $by['rich']['icon']);
        self::assertSame([self::MEDIA . str_repeat('b', 32) . '.jpg'], $by['rich']['screenshots'], 'pictures only from the store site');
        self::assertSame("Better.\nFaster.", $by['rich']['changelog']);
        self::assertSame('2026-12-10', $by['rich']['updated']);
        self::assertSame([['name' => 'license_key', 'label' => 'Licence', 'type' => 'password', 'required' => true, 'help' => '']], $by['rich']['auth_fields']);
        self::assertSame(['', 0.0, '', ''], [$by['plain']['category'], $by['plain']['price_usd'], $by['plain']['icon'], $by['plain']['updated']]);
        self::assertSame(0.0, $by['cheap']['price_usd'], 'a price below fifty cents is not a price');
    }

    public function testThePageHasSearchFiltersSortingPricesRibbonUpdateAndTheDetailsData(): void
    {
        $this->catalog([
            $this->entry('example-status', ['version' => '1.1.0', 'category' => 'monitoring', 'updated' => '2026-12-01']),
            $this->entry('paid-demo', ['price_usd' => 19, 'category' => 'security', 'auth_fields' => [['name' => 'license_key', 'label' => 'Licence key', 'type' => 'password']], 'icon' => self::MEDIA . str_repeat('c', 32) . '.png']),
            $this->entry('free-one', ['category' => 'monitoring', 'updated' => '2026-12-09']),
        ]);
        $res = $this->request('GET', '/admin/plugins/store');
        $body = $res->body();
        self::assertSame(200, $res->status());
        foreach (['data-store-search', 'data-store-filter="category"', 'data-store-filter="price"', 'data-store-filter="status"', 'data-store-sort', 'Price: low to high', 'Recently updated'] as $needle) {
            self::assertStringContainsString($needle, $body, $needle);
        }
        self::assertSame(3, substr_count($body, 'data-store-card="'));
        self::assertSame(2, substr_count($body, 'class="nim-ribbon"'), 'a ribbon on each installed plugin');
        self::assertStringContainsString('$19.00 USD', $body);
        self::assertStringContainsString('>Free<', $body);
        self::assertStringContainsString('Update 1.1.0', $body);
        self::assertStringContainsString('Needs authentication', $body);
        self::assertStringContainsString('data-store-open="free-one"', $body);
        self::assertStringContainsString('<option value="monitoring">Monitoring</option>', $body);
        self::assertStringNotContainsString('<option value="backup">', $body, 'only categories that have a plugin are offered');
        self::assertMatchesRegularExpression('/data-status="update"/', $body);
        self::assertMatchesRegularExpression('/data-status="available"/', $body);
        // The data for the details window: the installed plugin's own form, the update flag and the actions.
        preg_match('/data-plugins="([^"]*)"/', $body, $m);
        $data = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $by = array_column($data, null, 'name');
        self::assertTrue($by['example-status']['update']);
        self::assertSame('1.0.0', $by['example-status']['installed']);
        self::assertTrue($by['example-status']['from_store'] === false, 'installed by hand: no uninstall from here');
        // The form is the installed plugin's own (two inputs, the second optional), not the catalog's copy (one input).
        self::assertSame(['license_key', 'email'], array_column($by['paid-demo']['auth_fields'], 'name'));
        self::assertSame([true, false], array_column($by['paid-demo']['auth_fields'], 'required'));
        self::assertFalse($by['paid-demo']['authenticated']);
        self::assertSame('/admin/plugins/paid-demo/authenticate', $by['paid-demo']['urls']['authenticate']);
        self::assertNull($by['free-one']['installed']);
        // Pictures may come from the store site on this page, and only here.
        self::assertStringContainsString('img-src \'self\' data: https://nimvor.com', (string) $res->header('Content-Security-Policy'));
        self::assertStringNotContainsString('nimvor.com', (string) $this->request('GET', '/admin/plugins')->header('Content-Security-Policy'));
    }

    public function testAPaidPluginCannotBeEnabledUntilItsOwnFunctionAcceptsTheForm(): void
    {
        $this->catalog([$this->entry('paid-demo', ['price_usd' => 19])]);
        $m = $this->manager();
        self::assertTrue($m->needsAuth('paid-demo'));
        $this->post('/admin/plugins/paid-demo/toggle', ['enabled' => '1']);
        self::assertStringContainsString('must be authenticated', (string) $this->flash('error'));
        self::assertNotContains('paid-demo', $m->enabledNames());

        // A wrong key, a missing required value, a bad email: refused with the plugin's own words or ours.
        $this->post('/admin/plugins/paid-demo/authenticate', ['license_key' => 'WRONG']);
        self::assertStringContainsString('Licence not accepted.', (string) $this->flash('error'));
        $this->post('/admin/plugins/paid-demo/authenticate', ['license_key' => '']);
        self::assertStringContainsString('Licence key is required.', (string) $this->flash('error'));
        $this->post('/admin/plugins/paid-demo/authenticate', ['license_key' => 'GOOD-KEY', 'email' => 'not an email']);
        self::assertStringContainsString('Email is not valid.', (string) $this->flash('error'));
        self::assertFalse($m->isAuthenticated('paid-demo'));

        // Only the declared inputs reach the function (the extra one is dropped), and then the plugin can be enabled.
        $res = $this->post('/admin/plugins/paid-demo/authenticate', ['license_key' => 'GOOD-KEY', 'email' => '', 'evil' => 'x']);
        self::assertSame('/admin/plugins', $res->header('Location'));
        self::assertStringContainsString('was authenticated', (string) $this->flash('success'));
        self::assertTrue($m->isAuthenticated('paid-demo'));
        $this->post('/admin/plugins/paid-demo/toggle', ['enabled' => '1']);
        self::assertContains('paid-demo', $m->enabledNames());
    }

    public function testTooManyWrongAttemptsAreStoppedAndRemovalForgetsTheAuthentication(): void
    {
        $this->catalog([$this->entry('paid-demo', ['price_usd' => 19])]);
        for ($i = 0; $i < 8; $i++) {
            $this->post('/admin/plugins/paid-demo/authenticate', ['license_key' => 'WRONG' . $i]);
        }
        $this->post('/admin/plugins/paid-demo/authenticate', ['license_key' => 'GOOD-KEY']);
        self::assertStringContainsString('Too many attempts', (string) $this->flash('error'));
        self::assertFalse($this->manager()->isAuthenticated('paid-demo'));

        // Removal (through the agent) forgets an authentication, so installing again asks again.
        $this->manager()->forgetAuth('paid-demo', null);
        $this->agent->succeed('plugins.remove', ['removed' => 'paid-demo']);
        $this->post('/admin/plugins/paid-demo/remove');
        self::assertFalse($this->manager()->isAuthenticated('paid-demo'));
    }

    public function testInstallingAPaidPluginSendsYouToItsAuthenticationForm(): void
    {
        $this->catalog([$this->entry('paid-demo', ['price_usd' => 19])]);
        $this->agent->succeed('plugins.install', ['name' => 'paid-demo', 'version' => '1.0.0']);
        file_put_contents($this->pluginDir . '/paid-demo/.nimvor-store', '{}'); // what the agent leaves in a plugin it installed
        $res = $this->post('/admin/plugins/store/paid-demo/install');
        self::assertSame('/admin/plugins/store?open=paid-demo', $res->header('Location'));
        self::assertStringContainsString('needs authentication', (string) $this->flash('success'));
        // The Plugins list offers Authenticate instead of Enable.
        $list = $this->request('GET', '/admin/plugins')->body();
        self::assertStringContainsString('needs authentication', $list);
        self::assertStringContainsString('?open=paid-demo', $list);
    }

    public function testAPluginInstalledByHandIsNotReplacedAndTheAdministratorIsToldWhatToDo(): void
    {
        $this->catalog([$this->entry('example-status', ['version' => '1.1.0'])]);
        $this->agent->succeed('plugins.install', ['name' => 'example-status', 'version' => '1.1.0']);
        $res = $this->post('/admin/plugins/store/example-status/install');
        self::assertSame('/admin/plugins/store', $res->header('Location'));
        $msg = (string) $this->flash('error');
        self::assertStringContainsString('installed by hand', $msg);
        self::assertStringContainsString('sudo rm -rf ' . $this->pluginDir . '/example-status', $msg);
        self::assertSame(0, $this->calls('plugins.install'), 'nothing was downloaded or handed to the agent');
        preg_match('/data-plugins="([^"]*)"/', $this->request('GET', '/admin/plugins/store')->body(), $m);
        $by = array_column(json_decode(html_entity_decode($m[1], ENT_QUOTES), true), null, 'name');
        self::assertSame($this->pluginDir . '/example-status', $by['example-status']['dir']);
        self::assertFalse($by['example-status']['from_store']);
        // A plugin the store installed (it has the marker) is replaced as before.
        file_put_contents($this->pluginDir . '/example-status/.nimvor-store', '{}');
        $this->post('/admin/plugins/store/example-status/install');
        self::assertSame(1, $this->calls('plugins.install'));
    }

    public function testTheShippedLicensedExampleWorksEndToEnd(): void
    {
        $this->catalog([$this->entry('example-licensed')]);
        $m = $this->manager();
        self::assertSame(['license_key', 'email'], array_column($m->authFields('example-licensed'), 'name'));
        $this->post('/admin/plugins/example-licensed/toggle', ['enabled' => '1']);
        self::assertNotContains('example-licensed', $m->enabledNames());
        $this->post('/admin/plugins/example-licensed/authenticate', ['license_key' => 'nope']);
        self::assertStringContainsString('not valid', (string) $this->flash('error'));
        $this->post('/admin/plugins/example-licensed/authenticate', ['license_key' => 'NIMVOR-DEMO']);
        $this->post('/admin/plugins/example-licensed/toggle', ['enabled' => '1']);
        self::assertContains('example-licensed', $m->enabledNames());
        $this->app = $this->makeApp();
        $this->login('admin');
        self::assertStringContainsString('only reachable because the plugin was authenticated', $this->request('GET', '/plugins/example-licensed')->body());
    }

    public function testAnEmptyOrFreePluginIsNotAskedForAuthentication(): void
    {
        $this->catalog([$this->entry('example-status')]);
        self::assertFalse($this->manager()->needsAuth('example-status'));
        self::assertSame([], $this->manager()->authFields('example-status'));
        $this->post('/admin/plugins/example-status/authenticate', ['x' => 'y']);
        self::assertStringContainsString('does not ask for authentication', (string) $this->flash('error'));
    }
}
