<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

/** Server → Web Server: Nginx stays the active default, the ports 80/443 owners are shown, nothing can be switched. */
final class WebServerTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('cust', 'customer');
        $this->agent->succeed('webserver.status', $this->wsStatus());
        $this->agent->succeed('tomcat.status', ['installed' => true, 'running' => true, 'unit' => 'tomcat10.service', 'ports' => [8080], 'exposed' => false, 'exposed_ports' => [], 'listeners_known' => true, 'proxy_target' => 'http://127.0.0.1:8080', 'memory_bytes' => 209715200]);
    }

    /** @return array<string, mixed> */
    private function wsStatus(array $over = []): array
    {
        return $over + [
            'default' => 'nginx', 'active' => 'nginx', 'ports' => [80, 443], 'switch_available' => false, 'listeners_known' => true, 'conflicts' => [],
            'listeners' => [
                ['port' => 80, 'address' => '0.0.0.0', 'process' => 'nginx', 'pid' => 812, 'engine' => 'nginx'],
                ['port' => 443, 'address' => '0.0.0.0', 'process' => 'nginx', 'pid' => 812, 'engine' => 'nginx'],
            ],
            'engines' => [
                ['id' => 'nginx', 'name' => 'Nginx', 'installed' => true, 'version' => '1.24.0', 'unit' => 'nginx.service', 'running' => true, 'enabled' => true, 'main_pid' => 812, 'memory_bytes' => 52428800, 'managed' => true, 'config_ok' => true, 'config_error' => ''],
                ['id' => 'apache', 'name' => 'Apache HTTP Server', 'installed' => false, 'version' => '', 'unit' => 'apache2.service', 'running' => false, 'enabled' => false, 'main_pid' => 0, 'memory_bytes' => null, 'managed' => false, 'config_ok' => null, 'config_error' => ''],
                ['id' => 'openlitespeed', 'name' => 'OpenLiteSpeed', 'installed' => false, 'version' => '', 'unit' => 'lshttpd.service', 'running' => false, 'enabled' => false, 'main_pid' => 0, 'memory_bytes' => null, 'managed' => false, 'config_ok' => null, 'config_error' => ''],
            ],
        ];
    }

    public function testNginxIsTheActiveDefaultAndTheOwnersOfThePortsAreShown(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Active web server', $page);
        self::assertStringContainsString('Default', $page);
        self::assertStringContainsString('Version 1.24.0', $page);
        self::assertStringContainsString('Configuration valid', $page);
        self::assertStringContainsString('Who owns ports 80 and 443', $page);
        self::assertStringContainsString('<code>nginx</code> <span class="text-body-secondary small">pid 812</span>', $page);
        self::assertStringContainsString('data-bs-target="#ws-tab-engines"', $page);
    }

    public function testThereIsNoSwitchAndNothingChangesOnThePage(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Switching to Apache or OpenLiteSpeed is not available in this version', $page);
        $from = (int) strpos($page, 'id="ws-tab-overview"');
        $tabs = substr($page, $from, (int) strpos($page, 'id="ws-tab-engines"') - $from);
        self::assertStringNotContainsString('<form', $tabs, 'the page offers no action');
        self::assertSame(0, $this->calls('services.control') + $this->calls('nginx.reload'));
    }

    public function testApacheAndOpenLiteSpeedAreOnlyDetectedNeverManaged(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Apache HTTP Server', $page);
        self::assertStringContainsString('OpenLiteSpeed', $page);
        self::assertSame(2, substr_count($page, 'Not yet: detected only'));
        self::assertStringContainsString('never changes a website', $page);
    }

    public function testAnotherWebServerOnPort80IsReportedAsAConflict(): void
    {
        $this->agent->succeed('webserver.status', $this->wsStatus([
            'conflicts' => ['Apache HTTP Server is listening on port 80 but NimVor\'s websites are served by Nginx.'],
            'listeners' => [['port' => 80, 'address' => '*', 'process' => 'apache2', 'pid' => 5, 'engine' => 'apache']],
        ]));
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Apache HTTP Server is listening on port 80', $page);
        self::assertStringContainsString('Only one web server may own ports 80 and 443', $page);
        self::assertStringContainsString('Nothing is listening', $page, 'port 443 has no listener in this status');
    }

    public function testTheWebsitesTabShowsEachWebsitesRuntime(): void
    {
        $this->login('admin');
        $db = $this->app->container->get(\NimVor\Database\Connection::class);
        $now = '2026-01-01';
        $db->run("INSERT INTO websites (server_id, domain, system_user, root, document_root, kind, php_version, created_at, updated_at) VALUES (1, 'shop.test', 'shop', '/var/www/shop.test', '/var/www/shop.test/public', 'php', '8.3', ?, ?)", [$now, $now]);
        $db->run("INSERT INTO websites (server_id, domain, system_user, root, document_root, kind, proxy_pass, created_at, updated_at) VALUES (1, 'app.test', 'app', '/var/www/app.test', '/var/www/app.test', 'proxy', 'http://127.0.0.1:3000', ?, ?)", [$now, $now]);
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('shop.test', $page);
        self::assertStringContainsString('PHP-FPM 8.3', $page);
        self::assertStringContainsString('Reverse proxy', $page);
        self::assertStringContainsString('http://127.0.0.1:3000', $page);
    }

    public function testAnOldAgentIsSaidPlainly(): void
    {
        $this->agent->fail('webserver.status', 404, 'not_found', 'unknown action');
        $this->login('admin');
        self::assertStringContainsString('The web server information is not available', $this->request('GET', '/server/web-server')->body());
    }

    public function testCustomersCannotOpenIt(): void
    {
        $this->login('cust');
        self::assertContains($this->request('GET', '/server/web-server')->status(), [302, 403]);
    }

    public function testItIsInTheServerMenu(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('href="/server/web-server"', $page);
    }

    public function testTomcatIsShownAsAnIndependentRuntimeBehindAReverseProxy(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('data-bs-target="#ws-tab-java"', $page);
        self::assertStringContainsString('tomcat10.service', $page);
        self::assertStringContainsString('http://127.0.0.1:8080', $page);
        self::assertStringContainsString('reverse proxy', $page);
        self::assertStringNotContainsString('listen on 127.0.0.1 only', $page, 'no warning while the connector is on loopback');
    }

    public function testAConnectorReachableFromOutsideIsWarnedAbout(): void
    {
        $this->agent->succeed('tomcat.status', ['installed' => true, 'running' => true, 'unit' => 'tomcat10.service', 'ports' => [8080], 'exposed' => true, 'exposed_ports' => [8080], 'listeners_known' => true, 'proxy_target' => 'http://127.0.0.1:8080']);
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Tomcat is reachable from other hosts on port 8080', $page);
        self::assertStringContainsString('NimVor does not change Tomcat', $page);
    }

    public function testTomcatNotInstalledIsSaidPlainly(): void
    {
        $this->agent->succeed('tomcat.status', ['installed' => false, 'running' => false, 'unit' => '', 'ports' => [], 'exposed' => false, 'exposed_ports' => [], 'listeners_known' => true]);
        $this->login('admin');
        self::assertStringContainsString('Not installed', $this->request('GET', '/server/web-server')->body());
    }

    public function testThePreviewShowsWhatCannotBeTranslatedAndWritesNothing(): void
    {
        $db = $this->app->container->get(\NimVor\Database\Connection::class);
        $now = '2026-01-01';
        $db->run("INSERT INTO websites (server_id, domain, system_user, root, document_root, kind, php_version, created_at, updated_at) VALUES (1, 'shop.test', 'shop', '/var/www/shop.test', '/var/www/shop.test/public', 'php', '8.3', ?, ?)", [$now, $now]);
        $this->agent->succeed('sites.apache_preview', ['previews' => [[
            'domain' => 'shop.test', 'modules' => ['proxy_fcgi', 'rewrite'], 'conf' => "<VirtualHost *:80>\n    ServerName shop.test\n</VirtualHost>\n",
            'findings' => [
                ['domain' => 'shop.test', 'feature' => 'Page cache', 'level' => 'unsupported', 'message' => 'Nginx page cache has no Apache equivalent.'],
                ['domain' => 'shop.test', 'feature' => 'TLS settings', 'level' => 'review', 'message' => 'Check Apache TLS.'],
            ],
        ]]]);
        $this->login('admin');
        $r = $this->post('/server/web-server/preview');
        self::assertSame(200, $r->status());
        $page = $r->body();
        self::assertStringContainsString('1</strong> website previewed', $page);
        self::assertStringContainsString('1</strong> setting that would be lost', $page);
        self::assertStringContainsString('Page cache:', $page);
        self::assertStringContainsString('Not translated', $page);
        self::assertStringContainsString('&lt;VirtualHost *:80&gt;', $page);
        self::assertStringContainsString('Switching the web server is not available', $page);
        $sent = $this->lastCall('sites.apache_preview');
        self::assertSame('shop.test', $sent['sites'][0]['domain']);
        self::assertSame(0, $this->calls('sites.apply') + $this->calls('services.control') + $this->calls('nginx.reload'), 'a preview changes nothing');
    }

    public function testACustomerCannotAskForAPreview(): void
    {
        $this->login('cust');
        self::assertContains($this->post('/server/web-server/preview')->status(), [302, 403]);
        self::assertSame(0, $this->calls('sites.apache_preview'));
    }

    public function testAnAgentThatDoesNotKnowThePreviewIsSaidPlainly(): void
    {
        $db = $this->app->container->get(\NimVor\Database\Connection::class);
        $db->run("INSERT INTO websites (server_id, domain, system_user, root, document_root, kind, php_version, created_at, updated_at) VALUES (1, 'shop.test', 'shop', '/var/www/shop.test', '/var/www/shop.test/public', 'php', '8.3', '2026-01-01', '2026-01-01')");
        $this->agent->fail('sites.apache_preview', 404, 'not_found', 'unknown action');
        $this->login('admin');
        $r = $this->post('/server/web-server/preview');
        self::assertDoesNotMatchRegularExpression('#<\/strong> websites? previewed#', $r->body());
        self::assertSame(0, $this->calls('sites.apply'));
    }
}
