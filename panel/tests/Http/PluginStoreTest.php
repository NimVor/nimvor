<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Agent\AgentClient;
use NimVor\Plugins\PluginManager;
use NimVor\Services\AuditLogger;
use NimVor\Services\PluginCatalogService;
use NimVor\Tests\Support\HttpTestCase;

/** The plugin store: only a signed catalog, only matching files, nothing installed that was not asked for and nothing switched on. */
final class PluginStoreTest extends HttpTestCase
{
    private string $state;
    private string $keyFile;
    private string $secret;
    private string $public;
    /** @var array<string, array{0: int, 1: ?string}> */
    private array $web = [];
    private string $archive = '';
    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->state = sys_get_temp_dir() . '/nim-store-' . bin2hex(random_bytes(4));
        mkdir($this->state, 0o700);
        $this->keyFile = $this->state . '/plugin-keys';
        $kp = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($kp);
        $this->public = bin2hex(sodium_crypto_sign_publickey($kp));
        $this->archive = 'not really a tarball, only bytes whose checksum is known';
        $this->publish([$this->entry('hello')]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->state));
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function entry(string $name, string $min = ''): array
    {
        return ['name' => $name, 'title' => ucfirst($name), 'version' => '1.2.0', 'description' => 'Says hello.', 'author' => 'Someone', 'license' => 'Apache-2.0',
            'download' => 'https://github.com/NimVor/nimvor-plugins/releases/download/' . $name . '-1.2.0/' . $name . '.tar.gz', 'sha256' => hash('sha256', $this->archive), 'size' => strlen($this->archive), 'min_nimvor' => $min];
    }

    /** @param list<array<string, mixed>> $plugins */
    private function publish(array $plugins, ?string $signWith = null): void
    {
        $body = (string) json_encode(['version' => 1, 'plugins' => $plugins]);
        $this->web['catalog.json'] = [200, $body];
        $this->web['catalog.json.sig'] = [200, base64_encode(sodium_crypto_sign_detached($body, $signWith ?? $this->secret))];
    }

    private function service(string $version = '2.43.0'): PluginCatalogService
    {
        $fetch = function (string $url, int $limit): array {
            $this->asked[] = $url;
            foreach ($this->web as $suffix => $answer) {
                if (str_ends_with($url, '/' . $suffix)) {
                    return $answer;
                }
            }
            return [200, $this->archive];
        };
        $svc = new PluginCatalogService($this->app->container->get(AgentClient::class), $this->app->container->get(PluginManager::class), $this->app->container->get(AuditLogger::class), $this->state, $this->keyFile, $version, 'https://example.test/catalog.json', \Closure::fromCallable($fetch), []);
        $this->app->container->instance(PluginCatalogService::class, $svc);
        return $svc;
    }

    private function trust(): void
    {
        file_put_contents($this->keyFile, "# the project's key\n" . $this->public . "\n");
    }

    public function testWithoutATrustedKeyTheStoreIsClosedAndNothingIsFetched(): void
    {
        $svc = $this->service();
        self::assertSame('closed', $svc->catalog()['state']);
        self::assertSame([], $this->asked);
        $page = $this->request('GET', '/admin/plugins/store')->body();
        self::assertStringContainsString('the store is closed', $page);
    }

    public function testASignedCatalogIsShownAndAnythingElseIsRefused(): void
    {
        $this->trust();
        $svc = $this->service();
        $c = $svc->catalog();
        self::assertSame('ok', $c['state']);
        self::assertSame('hello', $c['plugins'][0]['name']);
        self::assertStringContainsString('Install', $this->request('GET', '/admin/plugins/store')->body());

        // Signed by somebody else.
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->publish([$this->entry('hello')], $other);
        self::assertSame('invalid', $this->service()->catalog(true)['state']);

        // Changed after signing.
        $this->publish([$this->entry('hello')]);
        $this->web['catalog.json'][1] = str_replace('Says hello.', 'Steals tokens.', (string) $this->web['catalog.json'][1]);
        self::assertSame('invalid', $this->service()->catalog(true)['state']);

        // No signature at all.
        $this->publish([$this->entry('hello')]);
        $this->web['catalog.json.sig'] = [404, null];
        self::assertSame('unreachable', $this->service()->catalog(true)['state']);
    }

    public function testAStoreWithNothingPublishedYetSaysSoInsteadOfAnError(): void
    {
        $this->trust();
        $this->web['catalog.json'] = [404, null];
        $c = $this->service()->catalog(true);
        self::assertSame('empty', $c['state']);
        self::assertStringContainsString('No plugin has been published', $c['message']);
        self::assertStringNotContainsString('HTTP 404', $c['message']);
    }

    public function testEntriesThatAreNotAsRequiredAreLeftOut(): void
    {
        $this->trust();
        $bad = [
            array_merge($this->entry('plain-http'), ['download' => 'http://github.com/x.tar.gz']),
            array_merge($this->entry('elsewhere'), ['download' => 'https://evil.example/x.tar.gz']),
            array_merge($this->entry('lookalike2'), ['download' => 'https://nimvor.com.evil.example/x.tar.gz']),
            array_merge($this->entry('plainsite'), ['download' => 'http://nimvor.com/plugins/download/x.tar.gz']),
            array_merge($this->entry('lookalike'), ['download' => 'https://github.com.evil.example/x.tar.gz']),
            array_merge($this->entry('no-sum'), ['sha256' => 'abc']),
            array_merge($this->entry('huge'), ['size' => 99999999]),
            array_merge($this->entry('Bad_Name'), []),
            $this->entry('good'),
            array_merge($this->entry('from-site'), ['download' => 'https://nimvor.com/plugins/download/from-site-1.2.0.tar.gz']),
        ];
        $this->publish($bad);
        $names = array_column($this->service()->catalog(true)['plugins'], 'name');
        self::assertSame(['from-site', 'good'], $names);
    }

    public function testInstallChecksTheFileAndHandsItToTheAgentWhichInstallsItOff(): void
    {
        $this->trust();
        $svc = $this->service();
        $this->agent->succeed('plugins.install', ['name' => 'hello', 'version' => '1.2.0']);
        $res = $this->post('/admin/plugins/store/hello/install');
        self::assertSame('/admin/plugins', $res->header('Location'));
        self::assertSame(['name' => 'hello', 'sha256' => hash('sha256', $this->archive)], $this->lastCall('plugins.install'));
        self::assertStringContainsString('It is off until you enable it', (string) $this->flash('success'));
        self::assertFileDoesNotExist($this->state . '/plugin-staging/hello.tar.gz', 'the staged copy is removed');
        self::assertSame([], $this->app->container->get(PluginManager::class)->enabledNames(), 'installing does not enable');
        self::assertNotNull($svc);
    }

    public function testAFileThatDoesNotMatchTheCatalogIsNeverHandedOver(): void
    {
        $this->trust();
        $this->service();
        $this->archive = 'other bytes than the catalog describes';
        $this->web['x'] = [200, 'unused'];
        // The catalog entry was made for the original bytes; the download now differs.
        $this->web['catalog.json'] = [200, (string) $this->web['catalog.json'][1]];
        $svc = $this->service();
        $this->post('/admin/plugins/store/hello/install');
        self::assertSame(0, $this->calls('plugins.install'));
        self::assertStringContainsString('does not match the catalog', (string) $this->flash('error'));
        self::assertNotNull($svc);
    }

    public function testAPluginThatNeedsANewerNimvorIsRefusedAndAnUnknownNameToo(): void
    {
        $this->trust();
        $this->publish([$this->entry('hello', '9.0.0')]);
        $this->service('2.43.0');
        $this->post('/admin/plugins/store/hello/install');
        self::assertStringContainsString('needs NimVor 9.0.0', (string) $this->flash('error'));
        $this->post('/admin/plugins/store/nothing/install');
        self::assertStringContainsString('not in the catalog', (string) $this->flash('error'));
        self::assertSame(0, $this->calls('plugins.install'));
    }

    public function testRemovalAsksTheAgentAndOnlyAdministratorsCanUseTheStore(): void
    {
        $this->trust();
        $this->service();
        $this->agent->succeed('plugins.remove', ['removed' => 'hello']);
        $this->post('/admin/plugins/hello/remove');
        self::assertSame(['name' => 'hello'], $this->lastCall('plugins.remove'));

        $this->seedUser('cust', 'customer');
        $this->login('cust');
        $before = $this->calls('plugins.install');
        $this->post('/admin/plugins/store/hello/install');
        self::assertSame($before, $this->calls('plugins.install'));
        self::assertStringNotContainsString('Plugin store', $this->request('GET', '/admin/plugins/store')->body());
    }

    public function testTheProjectKeyIsBuiltInAndWellFormed(): void
    {
        self::assertSame(['ea2d93701977b888df3782b5b9fd725b84c3d58dcaf7d8fe8701fcd51371bcbb'], PluginCatalogService::PROJECT_KEYS);
        foreach (PluginCatalogService::PROJECT_KEYS as $k) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $k);
        }
        // With the built-in key and no file, the store is open (it trusts the project), without any setup on the server.
        $svc = new PluginCatalogService($this->app->container->get(AgentClient::class), $this->app->container->get(PluginManager::class), $this->app->container->get(AuditLogger::class), $this->state, $this->state . '/none', '2.45.0');
        self::assertSame(PluginCatalogService::PROJECT_KEYS, $svc->trustedKeys());
    }
}
