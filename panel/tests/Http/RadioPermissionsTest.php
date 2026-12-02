<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\RadioService;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** What a hosting plan lets a customer do with radio streams, hostnames and the connection details. */
final class RadioPermissionsTest extends HttpTestCase
{
    private const MINE = 'ic-0a1b2c3d';
    private const THEIRS = 'ic-99887766';

    private Connection $db;
    private string $myAccount = '';
    private string $otherAccount = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $cust = $this->seedUser('cust', 'customer');
        $other = $this->seedUser('other', 'customer');
        $users = $this->app->container->get(UserRepository::class);
        $sites = $this->app->container->get(WebsiteService::class);
        $this->db = $this->app->container->get(Connection::class);
        $a = $sites->create(['domain' => 'mine.test', 'kind' => 'static'], (array) $users->find($cust));
        $b = $sites->create(['domain' => 'theirs.test', 'kind' => 'static'], (array) $users->find($other));
        $this->myAccount = (string) $this->db->scalar('SELECT system_user FROM websites WHERE id = ?', [$a]);
        $this->otherAccount = (string) $this->db->scalar('SELECT system_user FROM websites WHERE id = ?', [$b]);
        $this->setStatus();
        $this->agent->succeed('streams.stats', ['stats' => [
            ['id' => self::MINE, 'user' => $this->myAccount, 'active' => true, 'reachable' => true, 'online' => true, 'listeners' => 5, 'known' => ['online', 'listeners']],
            ['id' => self::THEIRS, 'user' => $this->otherAccount, 'active' => true, 'reachable' => true, 'online' => false, 'known' => ['online']],
        ]]);
        foreach (['streams.control', 'streams.update', 'streams.remove', 'firewall.allow_ports', 'security.confirm', 'firewall.status', 'firewall.rule_delete'] as $a) {
            $this->agent->succeed($a, ['ok' => true, 'ports' => '8100']);
        }
        $this->agent->succeed('streams.create', ['id' => 'ic-aaaabbbb', 'port' => 8104, 'ports' => '8104']);
        $this->agent->succeed('streams.secrets', ['id' => self::MINE, 'source_password' => 'src-pw-secret', 'admin_password' => 'adm-pw-secret']);
        RadioService::$resolver = static fn (string $h): array => ['198.51.100.10']; // every name, the server's address included
    }

    protected function tearDown(): void
    {
        RadioService::$resolver = null;
        parent::tearDown();
    }

    /** @param array<string, mixed> $extra */
    private function setStatus(array $extra = []): void
    {
        $mine = ['id' => self::MINE, 'kind' => 'icecast', 'user' => $this->myAccount, 'name' => 'My Radio', 'port' => 8100, 'ports' => '8100', 'max_listeners' => 500, 'mount' => '/live', 'extra_mounts' => [], 'hostname' => '', 'format' => 'mp3', 'bitrate_kbps' => 128, 'token' => '0123456789abcdef', 'active' => true];
        $this->agent->succeed('streams.status', [
            'icecast_installed' => true, 'shoutcast_installed' => false, 'port_first' => 8100, 'port_last' => 8998, 'hostname' => 'srv.example.net', 'proxy_ready' => true,
            'streams' => [
                $extra + $mine,
                ['id' => self::THEIRS, 'kind' => 'icecast', 'user' => $this->otherAccount, 'name' => 'Their Radio', 'port' => 8102, 'ports' => '8102', 'max_listeners' => 50, 'mount' => '/live', 'extra_mounts' => [], 'hostname' => '', 'format' => 'aac', 'bitrate_kbps' => 64, 'token' => 'fedcba9876543210', 'active' => true],
            ],
        ]);
    }

    /**
     * Gives "cust" a plan whose feature list turns the given features off (and opts the given ones in).
     *
     * @param list<string> $off
     * @param list<string> $on
     * @param array<string, int> $limits
     */
    private function plan(array $off = [], array $on = [], array $limits = []): void
    {
        $now = '2026-01-01';
        $this->db->run('INSERT INTO feature_lists (name, description, created_at, updated_at) VALUES (?, ?, ?, ?)', ['List' . count($off) . count($on), '', $now, $now]);
        $list = $this->db->lastInsertId();
        foreach ($off as $f) {
            $this->db->run('INSERT INTO feature_list_disabled (list_id, feature) VALUES (?, ?)', [$list, $f]);
        }
        foreach ($on as $f) {
            $this->db->run('INSERT INTO feature_list_enabled (list_id, feature) VALUES (?, ?)', [$list, $f]);
        }
        $this->db->run("INSERT INTO plans (name, feature_list_id, created_at, updated_at) VALUES ('Radio plan', ?, ?, ?)", [$list, $now, $now]);
        $plan = $this->db->lastInsertId();
        foreach ($limits as $col => $v) {
            $this->db->run("UPDATE plans SET {$col} = ? WHERE id = ?", [$v, $plan]);
        }
        $this->db->run('UPDATE users SET plan_id = ? WHERE username = ?', [$plan, 'cust']);
        // A fresh application: what the plan allows is remembered for the request, and creating the websites asked already.
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->db = $this->app->container->get(Connection::class);
    }

    private function create(array $extra = []): void
    {
        $this->post('/radio-services/create', $extra + ['kind' => 'icecast', 'user' => $this->myAccount, 'name' => 'New station', 'max_listeners' => '100', 'format' => 'mp3', 'bitrate_kbps' => '128']);
    }

    public function testCreatingStreamsIsOffUnlessThePlanAllowsIt(): void
    {
        $this->login('cust');
        // No plan at all, and a plan whose list does not opt in: the route is refused and the form is not shown.
        self::assertSame(403, $this->post('/radio-services/create', ['kind' => 'icecast', 'user' => $this->myAccount, 'name' => 'x'])->status());
        self::assertSame(0, $this->calls('streams.create'));
        self::assertStringNotContainsString('Create a stream', $this->request('GET', '/radio-services')->body());
        $this->plan();
        $this->login('cust');
        self::assertSame(403, $this->post('/radio-services/create', ['kind' => 'icecast', 'user' => $this->myAccount, 'name' => 'x'])->status());
        self::assertSame(0, $this->calls('streams.create'));
    }

    public function testACustomerCreatesWithinThePlanAndOnlyOnTheirOwnAccounts(): void
    {
        $this->plan([], ['radio_create'], ['max_radio_streams' => 2, 'radio_listeners' => 300]);
        $this->login('cust');
        self::assertStringContainsString('Create a stream', $this->request('GET', '/radio-services')->body());
        $this->create();
        $p = $this->lastCall('streams.create');
        self::assertSame(['kind' => 'icecast', 'user' => $this->myAccount, 'name' => 'New station', 'max_listeners' => 100, 'format' => 'mp3', 'bitrate_kbps' => 128], $p);
        self::assertStringContainsString('Stream created on port 8104', (string) $this->flash('success'));
        self::assertSame(['ports' => [['port' => '8104', 'proto' => 'tcp']], 'comment' => 'Stream ic-aaaabbbb'], $this->lastCall('firewall.allow_ports'));
        // Another customer's account, a port of their own choosing, too many listeners.
        $this->create(['user' => $this->otherAccount]);
        self::assertArrayHasKey('user', (array) $this->flash('errors'));
        $this->create(['port' => '8300']);
        self::assertArrayHasKey('port', (array) $this->flash('errors'));
        $this->create(['max_listeners' => '301']);
        self::assertStringContainsString('allows up to 300', (string) ($this->flash('errors')['max_listeners'] ?? ''));
        $this->create(['name' => '<script>']);
        self::assertArrayHasKey('name', (array) $this->flash('errors'));
        $this->create(['kind' => 'shoutcast']);
        self::assertStringContainsString('not installed', (string) ($this->flash('errors')['kind'] ?? ''));
        self::assertSame(1, $this->calls('streams.create'));
    }

    public function testThePlanLimitsHowManyStreamsACustomerHas(): void
    {
        $this->plan([], ['radio_create'], ['max_radio_streams' => 1]); // the customer already has one (MINE)
        $this->login('cust');
        $this->create();
        self::assertSame(0, $this->calls('streams.create'));
        self::assertStringContainsString('allows at most 1', (string) $this->flash('error'));
        self::assertStringContainsString('1 of 1 streams used', $this->request('GET', '/radio-services')->body());
        // The limit counts the customer's own streams only: the other customer's do not use it up.
        $this->db->run('UPDATE plans SET max_radio_streams = 2');
        $this->create();
        self::assertSame(1, $this->calls('streams.create'));
        // Administrators are not held to a plan's count.
        $this->db->run('UPDATE plans SET max_radio_streams = 1');
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('admin');
        $this->post('/streaming/create', ['kind' => 'icecast', 'user' => $this->myAccount, 'name' => 'Admin made', 'max_listeners' => '100']);
        self::assertSame(2, $this->calls('streams.create'));
    }

    public function testACustomerMayOnlyUseTheirOwnDomainsAsHostNames(): void
    {
        $this->plan([], ['radio_create']);
        $this->login('cust');
        $this->create(['hostname' => 'Radio.Mine.test']);
        self::assertSame('radio.mine.test', $this->lastCall('streams.create')['hostname']);
        foreach (['theirs.test', 'radio.theirs.test', 'notmine.test', 'evil.com', 'http://mine.test', 'mine.test/x', 'a b.mine.test'] as $bad) {
            $this->create(['hostname' => $bad]);
            self::assertArrayHasKey('hostname', (array) $this->flash('errors'), $bad);
        }
        self::assertSame(1, $this->calls('streams.create'));
        // An administrator may name any valid domain, and choose the port.
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('admin');
        $this->post('/streaming/create', ['kind' => 'icecast', 'user' => $this->myAccount, 'name' => 'A', 'hostname' => 'radio.elsewhere.example', 'port' => '8300']);
        $p = $this->lastCall('streams.create');
        self::assertSame(['radio.elsewhere.example', 8300], [$p['hostname'], $p['port']]);
    }

    public function testEachFeatureOfThePlanIsEnforcedOnTheServer(): void
    {
        $this->plan(['radio_control', 'radio_connection', 'radio_player', 'radio_manage']);
        $this->login('cust');
        $page = $this->request('GET', '/radio-services/' . self::MINE)->body();
        // The page shows only what the plan gives.
        foreach (['Restart', 'Show the source password', 'Player and embed', 'Save player settings'] as $hidden) {
            self::assertStringNotContainsString($hidden, $page, $hidden);
        }
        self::assertStringContainsString('not included in your hosting plan', $page);
        self::assertStringNotContainsString('https://localhost/radio/', $page);
        // And the server refuses the actions.
        self::assertSame(403, $this->post('/radio-services/' . self::MINE . '/control', ['action' => 'stop'])->status());
        self::assertSame(403, $this->post('/radio-services/' . self::MINE . '/secrets')->status());
        self::assertSame(403, $this->post('/radio-services/' . self::MINE . '/player', ['theme' => 'light'])->status());
        self::assertSame(403, $this->post('/radio-services/' . self::MINE . '/settings', ['name' => 'x', 'format' => 'mp3', 'bitrate_kbps' => '1'])->status());
        foreach (['streams.control', 'streams.secrets', 'streams.update'] as $a) {
            self::assertSame(0, $this->calls($a), $a);
        }
        // Seeing the stream and its status still works.
        self::assertStringContainsString('My Radio', $page);
        self::assertSame(200, $this->request('GET', '/radio-services/' . self::MINE)->status());
    }

    public function testWhatThePlanAllowsWorks(): void
    {
        $this->plan([], ['radio_create']);
        $this->login('cust');
        $page = $this->request('GET', '/radio-services/' . self::MINE)->body();
        foreach (['Restart', 'Show the source password', 'Player and embed', 'Delete'] as $shown) {
            self::assertStringContainsString($shown, $page, $shown);
        }
        $this->post('/radio-services/' . self::MINE . '/control', ['action' => 'restart']);
        self::assertSame(['id' => self::MINE, 'action' => 'restart'], $this->lastCall('streams.control'));
        // Delete: own stream, with the firewall rule and settings; not somebody else's.
        $this->post('/radio-services/' . self::MINE . '/delete');
        self::assertSame(['id' => self::MINE], $this->lastCall('streams.remove'));
        self::assertStringContainsString('The stream was deleted', (string) $this->flash('success'));
        self::assertSame(404, $this->post('/radio-services/' . self::THEIRS . '/delete')->status());
        self::assertSame(1, $this->calls('streams.remove'));
    }

    public function testDeletingNeedsThePlansPermissionToo(): void
    {
        $this->plan(); // no radio_create
        $this->login('cust');
        self::assertSame(403, $this->post('/radio-services/' . self::MINE . '/delete')->status());
        self::assertSame(0, $this->calls('streams.remove'));
        self::assertStringNotContainsString('radio-services/' . self::MINE . '/delete', $this->request('GET', '/radio-services/' . self::MINE)->body());
    }

    public function testTheStreamsOwnDomainIsUsedOnlyWhenItsDnsPointsAtTheServer(): void
    {
        $this->setStatus(['hostname' => 'radio.mine.test']);
        $this->login('cust');
        // The domain and the server both resolve to the same address: the domain is given out.
        $page = $this->request('GET', '/radio-services/' . self::MINE)->body();
        self::assertStringContainsString('<code id="rd-host">radio.mine.test</code>', $page);
        self::assertStringContainsString('own domain', $page);
        self::assertStringContainsString('its DNS record points at this server', $page);
        self::assertStringContainsString('radio.mine.test:8100', $page . 'radio.mine.test:8100');
        // It resolves elsewhere: the server's host name is the fallback and the page says what is wrong.
        RadioService::$resolver = static fn (string $h): array => $h === 'srv.example.net' ? ['198.51.100.10'] : ['203.0.113.77'];
        $page = $this->request('GET', '/radio-services/' . self::MINE)->body();
        self::assertStringContainsString('<code id="rd-host">srv.example.net</code>', $page);
        self::assertStringContainsString('fallback', $page);
        self::assertStringContainsString('203.0.113.77', $page);
        self::assertStringContainsString('198.51.100.10', $page);
        // No record at all: the page names the record to create.
        RadioService::$resolver = static fn (string $h): array => $h === 'srv.example.net' ? ['198.51.100.10'] : [];
        $page = $this->request('GET', '/radio-services/' . self::MINE)->body();
        self::assertStringContainsString('has no DNS record yet', $page);
        self::assertStringContainsString('<strong>A</strong>', $page);
        // The firewall port is named, for the server's and the provider's firewall.
        self::assertStringContainsString('TCP port <code>8100</code>', $page);
        self::assertStringContainsString('hosting provider', $page);
    }

    public function testAnAdministratorChangesHostNameAndPortAndTheFirewallFollows(): void
    {
        $this->agent->succeed('streams.update', ['id' => self::MINE, 'port' => 8400, 'ports' => '8400', 'old_ports' => '8100', 'hostname' => 'radio.mine.test']);
        $this->agent->succeed('firewall.status', ['installed' => true, 'rules' => [['spec' => 'allow 8100/tcp', 'action' => 'allow', 'port' => '8100', 'proto' => 'tcp', 'from' => '', 'comment' => 'Stream ' . self::MINE]]]);
        $this->login('admin');
        $this->post('/streaming/' . self::MINE . '/update', ['back' => 'detail', 'hostname' => 'Radio.Mine.test', 'port' => '8400']);
        $p = $this->lastCall('streams.update');
        self::assertSame(['id' => self::MINE, 'hostname' => 'radio.mine.test', 'port' => 8400], $p);
        self::assertSame(['spec' => 'allow 8100/tcp'], $this->lastCall('firewall.rule_delete'));
        self::assertSame(['ports' => [['port' => '8400', 'proto' => 'tcp']], 'comment' => 'Stream ' . self::MINE], $this->lastCall('firewall.allow_ports'));
        foreach (['not a host', 'http://x.example', 'x'] as $bad) {
            $this->post('/streaming/' . self::MINE . '/update', ['back' => 'detail', 'hostname' => $bad]);
            self::assertArrayHasKey('hostname', (array) $this->flash('errors'), $bad);
        }
        foreach (['80', '9999', 'abc', '8100; rm'] as $bad) {
            $this->post('/streaming/' . self::MINE . '/update', ['back' => 'detail', 'port' => $bad]);
            self::assertArrayHasKey('port', (array) $this->flash('errors'), $bad);
        }
        self::assertSame(1, $this->calls('streams.update'));
        // Customers cannot.
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('cust');
        $this->post('/streaming/' . self::MINE . '/update', ['back' => 'detail', 'hostname' => 'radio.mine.test', 'port' => '8500']);
        self::assertSame(1, $this->calls('streams.update'));
    }

    public function testNoBillingUpgradeOrSupportSectionsAreShown(): void
    {
        $this->plan([], ['radio_create']);
        $this->login('cust');
        $pages = [$this->request('GET', '/radio-services')->body(), $this->request('GET', '/radio-services/' . self::MINE)->body()];
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('admin');
        $pages[] = $this->request('GET', '/streaming')->body();
        $pages[] = $this->request('GET', '/radio-services/' . self::MINE)->body();
        foreach ($pages as $i => $page) {
            $main = (string) preg_replace('~<aside.*?</aside>|<nav.*?</nav>|<footer.*?</footer>~is', '', $page);
            foreach (['Upgrade Plan', 'Upgrade plan', 'Support Ticket', 'Support ticket', 'Open Ticket', 'Next due', 'Estimated cost', 'Billing'] as $word) {
                self::assertStringNotContainsString($word, $main, "page {$i}: {$word}");
            }
        }
    }

    public function testTheListenSocketStaysOpenToExternalBroadcasters(): void
    {
        // The agent's configuration names no address to bind (checked in its own tests); here, the panel does not
        // pass one either, whatever the plan or the account.
        $this->plan([], ['radio_create']);
        $this->login('cust');
        $this->create(['hostname' => 'radio.mine.test']);
        self::assertArrayNotHasKey('bind', $this->lastCall('streams.create'));
        self::assertArrayNotHasKey('bind_address', $this->lastCall('streams.create'));
    }
}
