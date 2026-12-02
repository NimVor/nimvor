<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

final class StreamingTest extends HttpTestCase
{
    private const ID = 'ic-0a1b2c3d';

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $this->seedUser('cust', 'customer');
        $users = $this->app->container->get(UserRepository::class);
        $this->app->container->get(WebsiteService::class)->create(['domain' => 'radio.test', 'kind' => 'static'], (array) $users->find($admin));
        $this->agent->succeed('streams.status', [
            'icecast_installed' => true, 'shoutcast_installed' => false, 'port_first' => 8100, 'port_last' => 8998, 'max_per_account' => 2, 'hostname' => 'srv.test',
            'streams' => [['id' => self::ID, 'kind' => 'icecast', 'user' => 'radio', 'name' => 'Radio One', 'port' => 8100, 'ports' => '8100', 'max_listeners' => 50, 'mount' => '/live', 'format' => 'mp3', 'bitrate_kbps' => 128, 'token' => '0123456789abcdef', 'active' => true]],
        ]);
        $this->agent->succeed('streams.create', ['id' => self::ID, 'port' => 8102]);
        $this->agent->succeed('streams.control', ['id' => self::ID]);
        $this->agent->succeed('streams.update', ['id' => self::ID]);
        $this->agent->succeed('streams.remove', ['removed' => self::ID, 'ports' => '8100']);
        $this->agent->succeed('streams.secrets', ['id' => self::ID, 'source_password' => 'src-secret-pw', 'admin_password' => 'adm-secret-pw']);
        $this->agent->succeed('streams.install_shoutcast', ['installed' => true, 'sha256' => str_repeat('ab', 32)]);
        $this->agent->succeed('packages.install', ['job_id' => 'job-1']);
        $this->agent->succeed('firewall.allow_ports', ['changed' => true, 'pending' => ['id' => 'pend-1']]);
        $this->agent->succeed('security.confirm', ['confirmed' => 'pend-1']);
        $this->agent->succeed('firewall.status', ['installed' => true, 'rules' => [
            ['spec' => 'allow 22/tcp', 'action' => 'allow', 'port' => '22', 'proto' => 'tcp', 'from' => '', 'comment' => '', 'protected' => 'SSH'],
            ['spec' => 'allow 8100/tcp', 'action' => 'allow', 'port' => '8100', 'proto' => 'tcp', 'from' => '', 'comment' => 'Stream ic-0a1b2c3d'],
            ['spec' => 'allow 8300/tcp', 'action' => 'allow', 'port' => '8300', 'proto' => 'tcp', 'from' => '', 'comment' => 'my own rule'],
        ]]);
        $this->agent->succeed('firewall.rule_delete', ['changed' => true, 'pending' => ['id' => 'pend-2']]);
    }

    public function testPageShowsTabsStreamsAndNeverPasswords(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/streaming')->body();
        foreach (['SHOUTcast Server', 'Icecast Server', 'stream-tab-shoutcast', 'stream-tab-icecast', 'data-nim-hash-tabs', 'Radio One', 'srv.test', 'Radio streaming', 'All services', 'Listeners now',
            'SHOUTcast streaming server is not installed', 'Install SHOUTcast Server', 'New Icecast stream', '/ 50', 'Create service', 'bi-three-dots-vertical', 'dropdown-menu', 'Open port again'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringNotContainsString('src-secret-pw', $page);
        self::assertStringNotContainsString('adm-secret-pw', $page);
    }

    public function testPasswordsAreShownOnRequestAndRecorded(): void
    {
        $this->login('admin');
        $page = $this->post('/streaming/' . self::ID . '/secrets')->body();
        self::assertStringContainsString('src-secret-pw', $page);
        self::assertStringContainsString('adm-secret-pw', $page);
        self::assertSame(['id' => self::ID], $this->lastCall('streams.secrets'));
        // Nothing is kept: the next page view does not show them.
        self::assertStringNotContainsString('src-secret-pw', $this->request('GET', '/streaming')->body());
        // Not an id of a stream.
        $this->post('/streaming/..%2Fetc/secrets');
        self::assertSame(1, $this->calls('streams.secrets'));
    }

    public function testCreateControlUpdateAndDelete(): void
    {
        $this->login('admin');
        $this->post('/streaming/create', ['kind' => 'icecast', 'user' => '', 'name' => 'x']);
        self::assertArrayHasKey('user', (array) $this->flash('errors'));
        $this->post('/streaming/create', ['kind' => 'winamp', 'user' => 'radio', 'name' => 'x']);
        self::assertArrayHasKey('kind', (array) $this->flash('errors'));
        $this->post('/streaming/create', ['kind' => 'icecast', 'user' => 'radio', 'name' => 'x', 'max_listeners' => '0']);
        self::assertArrayHasKey('max_listeners', (array) $this->flash('errors'));
        self::assertSame(0, $this->calls('streams.create'));
        $this->post('/streaming/create', ['kind' => 'icecast', 'user' => 'radio', 'name' => 'Radio', 'max_listeners' => '75']);
        self::assertSame(['kind' => 'icecast', 'user' => 'radio', 'name' => 'Radio', 'max_listeners' => 75, 'format' => 'mp3', 'bitrate_kbps' => 128], $this->lastCall('streams.create'));
        $this->post('/streaming/create', ['kind' => 'icecast', 'user' => 'radio', 'name' => 'Radio', 'format' => 'aac', 'bitrate_kbps' => '64', 'mount' => '/bad mount']);
        self::assertArrayHasKey('mount', (array) $this->flash('errors'));
        $this->post('/streaming/create', ['kind' => 'icecast', 'user' => 'radio', 'name' => 'IC', 'format' => 'wav']);
        self::assertArrayHasKey('format', (array) $this->flash('errors'));
        $this->post('/streaming/create', ['kind' => 'shoutcast', 'user' => 'radio', 'name' => 'SC']);
        self::assertStringContainsString('not installed', (string) (((array) $this->flash('errors'))['kind'] ?? ''));
        $this->post('/streaming/create', ['kind' => 'icecast', 'user' => 'radio', 'name' => 'Radio', 'format' => 'aac', 'bitrate_kbps' => '64', 'mount' => '/night']);
        self::assertSame(['kind' => 'icecast', 'user' => 'radio', 'name' => 'Radio', 'max_listeners' => 100, 'format' => 'aac', 'bitrate_kbps' => 64, 'mount' => '/night'], $this->lastCall('streams.create'));
        $msg = (string) $this->flash('success');
        self::assertStringContainsString('port 8102', $msg);
        // The port is opened by itself and the change is kept at once (nothing for the administrator to confirm).
        self::assertStringContainsString('was opened in the firewall', $msg);
        self::assertSame(['ports' => [['port' => '8102', 'proto' => 'tcp']], 'comment' => 'Stream ic-0a1b2c3d'], $this->lastCall('firewall.allow_ports'));
        self::assertSame(['id' => 'pend-1'], $this->lastCall('security.confirm'));

        $this->post('/streaming/' . self::ID . '/control', ['action' => 'restart']);
        self::assertSame(['id' => self::ID, 'action' => 'restart'], $this->lastCall('streams.control'));
        $this->post('/streaming/' . self::ID . '/control', ['action' => 'reload']);
        self::assertSame(1, $this->calls('streams.control'));

        $this->post('/streaming/' . self::ID . '/update', ['rotate_passwords' => '1']);
        self::assertSame(['id' => self::ID, 'rotate_passwords' => true], $this->lastCall('streams.update'));
        $this->post('/streaming/' . self::ID . '/update', ['max_listeners' => '20000']);
        self::assertSame(1, $this->calls('streams.update'));

        $this->post('/streaming/' . self::ID . '/firewall');
        self::assertSame(['ports' => [['port' => '8100', 'proto' => 'tcp']], 'comment' => 'Stream ' . self::ID], $this->lastCall('firewall.allow_ports'));
        self::assertSame(['id' => 'pend-1'], $this->lastCall('security.confirm'));

        $this->post('/streaming/' . self::ID . '/delete');
        self::assertSame(['id' => self::ID], $this->lastCall('streams.remove'));
        // Its firewall rule goes with it: that stream's own rule, not the SSH rule and not one of the administrator's.
        self::assertSame(['spec' => 'allow 8100/tcp'], $this->lastCall('firewall.rule_delete'));
        self::assertSame(1, $this->calls('firewall.rule_delete'));
        self::assertSame(['id' => 'pend-2'], $this->lastCall('security.confirm'));
        self::assertStringContainsString('closed in the firewall', (string) $this->flash('success'));
    }

    public function testShoutcastNeedsTheLicenceConfirmed(): void
    {
        $this->login('admin');
        $this->post('/streaming/shoutcast/install', []);
        self::assertArrayHasKey('confirm_licence', (array) $this->flash('errors'));
        self::assertSame(0, $this->calls('streams.install_shoutcast'));
        $this->post('/streaming/shoutcast/install', ['confirm_licence' => '1']);
        self::assertSame(['confirm_licence' => true], $this->lastCall('streams.install_shoutcast'));
        self::assertStringContainsString(str_repeat('ab', 32), (string) $this->flash('success'));
        $this->post('/streaming/icecast/install');
        self::assertSame(['names' => ['icecast2']], $this->lastCall('packages.install'));
    }

    public function testOnlyAdministratorsUseIt(): void
    {
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('cust');
        self::assertNotSame(200, $this->request('GET', '/streaming')->status());
        $this->post('/streaming/create', ['kind' => 'icecast', 'user' => 'radio', 'name' => 'x']);
        $this->post('/streaming/' . self::ID . '/secrets');
        self::assertSame(0, $this->calls('streams.create'));
        self::assertSame(0, $this->calls('streams.secrets'));
    }
}
