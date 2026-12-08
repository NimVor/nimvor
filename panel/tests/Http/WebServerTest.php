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
        $this->agent->succeed('webserver.stage_status', $this->stage());
        $this->agent->succeed('tomcat.status', ['installed' => true, 'running' => true, 'unit' => 'tomcat10.service', 'ports' => [8080], 'exposed' => false, 'exposed_ports' => [], 'listeners_known' => true, 'proxy_target' => 'http://127.0.0.1:8080', 'memory_bytes' => 209715200]);
    }

    /** @return array<string, mixed> */
    private function stage(array $over = []): array
    {
        return $over + ['apache_installed' => true, 'packages' => ['apache2-bin'], 'staged' => true, 'panel_staged' => true, 'running' => true, 'sites' => ['shop.test'], 'address' => '127.0.0.1', 'http_port' => '8088', 'https_port' => '8443'];
    }

    private function addSite(string $domain = 'shop.test'): void
    {
        $db = $this->app->container->get(\NimVor\Database\Connection::class);
        $db->run("INSERT INTO websites (server_id, domain, system_user, root, document_root, kind, php_version, enabled, created_at, updated_at) VALUES (1, ?, 'shop', '/var/www/shop', '/var/www/shop/public', 'php', '8.3', 1, '2026-01-01', '2026-01-01')", [$domain]);
    }

    /** @return array<string, mixed> */
    private function wsStatus(array $over = []): array
    {
        return $over + [
            'default' => 'nginx', 'active' => 'nginx', 'ports' => [80, 443], 'switch_available' => false, 'listeners_known' => true, 'conflicts' => [],
            'readiness' => [['id' => 'apache_installed', 'name' => 'Apache is installed', 'met' => true, 'detail' => ''], ['id' => 'rollback', 'name' => 'A failed switch restores Nginx', 'met' => false, 'detail' => 'The switch is not built yet.']],
            'capabilities' => [['id' => 'php', 'name' => 'PHP through PHP-FPM', 'nginx' => 'native', 'apache' => 'translated', 'openlitespeed' => 'not_integrated', 'note' => ''], ['id' => 'dbtools', 'name' => 'phpMyAdmin and Adminer', 'nginx' => 'native', 'apache' => 'not_translated', 'openlitespeed' => 'not_integrated', 'note' => '']],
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

    public function testTheOverviewOffersNoActionAndSaysWhenApacheMayTakeOver(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Nginx is the active web server. Apache can take over from the Engines tab once every condition there is met', $page);
        self::assertStringNotContainsString('not available in this version', $page);
        $from = (int) strpos($page, 'id="ws-tab-overview"');
        $tabs = substr($page, $from, (int) strpos($page, 'id="ws-tab-engines"') - $from);
        self::assertStringNotContainsString('<form', $tabs, 'the page offers no action');
        self::assertSame(0, $this->calls('services.control') + $this->calls('nginx.reload'));
    }

    public function testApacheIsNimVorsOwnInstanceAfterTheSwitchAndOpenLiteSpeedIsOnlyDetected(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Apache HTTP Server', $page);
        self::assertStringContainsString('OpenLiteSpeed', $page);
        self::assertSame(1, substr_count($page, 'Not yet: detected only'));
        self::assertStringContainsString("When you switch to it: NimVor's own instance", $page);
        self::assertStringContainsString('nimvor-apache.service', $page);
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
        self::assertStringContainsString('Listen on 127.0.0.1 only', $page);
        self::assertStringContainsString('/server/web-server/tomcat/restrict', $page);
    }

    public function testTomcatNotInstalledIsSaidPlainly(): void
    {
        $this->agent->succeed('tomcat.status', ['installed' => false, 'running' => false, 'unit' => '', 'ports' => [], 'exposed' => false, 'exposed_ports' => [], 'listeners_known' => true]);
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Not installed', $page);
        self::assertStringContainsString('/server/web-server/tomcat/install', $page);
    }

    public function testInstallingAndRestrictingTomcatCallTheAgentAndAreAudited(): void
    {
        $this->agent->succeed('tomcat.install', ['job_id' => 'job-1']);
        $this->agent->succeed('tomcat.restrict_to_loopback', ['changed' => true]);
        $this->login('admin');
        $this->post('/server/web-server/tomcat/install');
        self::assertNotNull($this->lastCall('tomcat.install'));
        $this->post('/server/web-server/tomcat/restrict');
        self::assertNotNull($this->lastCall('tomcat.restrict_to_loopback'));
        self::assertStringContainsString('listens on 127.0.0.1 only', (string) $this->flash('success'));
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
        self::assertStringContainsString('the switch is on the Engines tab', $page);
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

    public function testThereIsOnlyOneSwitchButtonAndNoManualStagingControls(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertSame(1, substr_count($page, 'Switch to Apache</button>'), 'one button, not a row of steps');
        self::assertStringContainsString('data-nim-reconnect="/server/web-server#ws-tab-engines"', $page, 'the page reconnects when the switch cuts the connection');
        self::assertStringNotContainsString('Compare with Nginx', $page);
        self::assertStringNotContainsString('Stage the websites', $page);
        self::assertStringNotContainsString('Apache staging instance', $page);
        self::assertStringNotContainsString('Install Apache (', $page);
        foreach (['install', 'stage', 'control', 'remove', 'probe'] as $a) {
            self::assertSame(404, $this->post('/server/web-server/apache/' . $a)->status(), 'the old manual step ' . $a . ' is gone');
        }
    }

    public function testThePageListsTheStepsTheSwitchGoesThrough(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('stops at the first step that fails', $page);
        foreach (['Install Apache if it is missing', 'Prepare SELinux', 'private copy on 127.0.0.1', 'keeps running', 'Ask Apache and Nginx the same questions', 'Archive Nginx'] as $step) {
            self::assertStringContainsString($step, $page);
        }
        self::assertStringContainsString('What each engine does with each feature', $page);
        self::assertStringContainsString('Not translated yet', $page);
        self::assertStringContainsString('never dropped silently', $page);
    }

    public function testTheSwitchSendsTheEnabledWebsitesAndTracksItsJobSoTheProgressWindowFindsIt(): void
    {
        $this->addSite('shop.test');
        $this->agent->succeed('webserver.switch', ['job_id' => 'abcdefabcdefabcd']);
        $this->login('admin');
        $this->post('/server/web-server/switch', ['to' => 'apache']);
        $sent = $this->lastCall('webserver.switch');
        self::assertSame('apache', $sent['to']);
        self::assertSame(['shop.test'], array_column($sent['sites'], 'domain'));
        self::assertStringContainsString('every step is checked in turn', (string) $this->flash('success'));
        // The window polls /jobs/<id>; before, the job was not registered and it answered "Job not found".
        self::assertNotSame(404, $this->request('GET', '/jobs/abcdefabcdefabcd')->status(), 'the job is registered');
        $this->post('/server/web-server/switch', ['to' => 'lighttpd; rm -rf /']);
        self::assertSame(1, $this->calls('webserver.switch'), 'an unknown engine never reaches the agent');
    }

    public function testWhenApacheIsTheWebServerThePageSaysSoAndOffersOnlyTheWayBack(): void
    {
        $st = $this->wsStatus();
        $st['active'] = 'apache';
        $st['engines'][1]['installed'] = true;
        $st['engines'][1]['running'] = true;
        $this->agent->succeed('webserver.status', $st);
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Switch to Nginx</button>', $page);
        self::assertStringNotContainsString('Switch to Apache</button>', $page);
        self::assertStringContainsString('Stop Apache and start Nginx', $page);
        self::assertStringContainsString('Apache serves the websites and the panel', $page);
        self::assertStringNotContainsString('<span class="badge text-bg-secondary">Default</span>', $page);
    }

    public function testWebsitesNimVorDidNotCreateAreListedWithAConfirmationBeforeTheSwitch(): void
    {
        $st = $this->wsStatus();
        $st['unmanaged_sites'] = [['domain' => 'legacy.example', 'config' => '/etc/nginx/sites-enabled/legacy.conf'], ['domain' => 'old.example', 'config' => '/etc/nginx/conf.d/old.conf']];
        $this->agent->succeed('webserver.status', $st);
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('2 websites will stop being served.', $page);
        self::assertStringContainsString('legacy.example', $page);
        self::assertStringContainsString('/etc/nginx/conf.d/old.conf', $page);
        self::assertStringContainsString('name="accept_unmanaged"', $page);
        self::assertMatchesRegularExpression('#name="accept_unmanaged" value="1" id="accept-unmanaged" required#', $page, 'the switch cannot be pressed without the box');
    }

    public function testNothingIsAskedWhenEveryWebsiteIsNimVors(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringNotContainsString('will stop being served', $page);
        self::assertStringNotContainsString('accept_unmanaged', $page);
    }

    public function testTheConfirmationReachesTheAgentAndIsNeverAssumed(): void
    {
        $this->agent->succeed('webserver.switch', ['job_id' => 'abcdefabcdefabcd']);
        $this->login('admin');
        $this->post('/server/web-server/switch', ['to' => 'apache']);
        self::assertFalse($this->lastCall('webserver.switch')['accept_unmanaged'], 'no box, no word: the agent decides');
        $this->post('/server/web-server/switch', ['to' => 'apache', 'accept_unmanaged' => '1']);
        self::assertTrue($this->lastCall('webserver.switch')['accept_unmanaged']);
    }

    public function testTheWayBackToNginxAsksNothingAboutUnmanagedWebsites(): void
    {
        $st = $this->wsStatus();
        $st['active'] = 'apache';
        $st['unmanaged_sites'] = [['domain' => 'legacy.example', 'config' => 'x']];
        $this->agent->succeed('webserver.status', $st);
        $this->login('admin');
        self::assertStringNotContainsString('will stop being served', $this->request('GET', '/server/web-server')->body());
    }

    public function testACustomerCannotSwitchTheWebServer(): void
    {
        $this->login('cust');
        self::assertContains($this->post('/server/web-server/switch', ['to' => 'apache'])->status(), [302, 403]);
        self::assertSame(0, $this->calls('webserver.switch'));
    }

    public function testSettingsThatCannotTakeEffectOnApacheAreShownAsWarnings(): void
    {
        $st = $this->wsStatus();
        $st['active'] = 'apache';
        $st['live_warnings'] = ['shop.test: Traffic limits'];
        $this->agent->succeed('webserver.status', $st);
        $this->login('admin');
        $page = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('this setting has no Apache translation, so it does not take effect', $page);
        self::assertStringContainsString('shop.test: Traffic limits', $page);
    }

    /** @return array<string, mixed> */
    private function http3(array $over = []): array
    {
        return $over + ['supported' => true, 'reason' => '', 'nginx_version' => '1.26.1', 'enabled' => false, 'https_websites' => 3, 'websites_with_http3' => 0, 'snippet' => '/etc/nginx/nimvor-http3.conf', 'listening_udp_443' => false, 'firewall' => ['state' => 'closed', 'backend' => 'ufw']];
    }

    public function testTheHTTP3CardSaysWhetherItCanBeUsedAndWhatIsMissing(): void
    {
        $this->login('admin');
        $this->agent->succeed('webserver.http3', $this->http3());
        $body = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('HTTP/3 (QUIC)', $body);
        self::assertStringContainsString('Turn on HTTP/3', $body);
        self::assertStringContainsString('UDP 443 is not allowed', $body);

        $this->agent->succeed('webserver.http3', $this->http3(['supported' => false, 'reason' => 'This Nginx (1.24.0) is older than 1.25.1, the first release with HTTP/3 in its stable form.']));
        $body = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('older than 1.25.1', $body);
        self::assertStringNotContainsString('Turn on HTTP/3', $body);

        $this->agent->succeed('webserver.http3', $this->http3(['enabled' => true, 'websites_with_http3' => 3, 'listening_udp_443' => true, 'firewall' => ['state' => 'open']]));
        $body = $this->request('GET', '/server/web-server')->body();
        self::assertStringContainsString('Turn off HTTP/3', $body);
        self::assertStringContainsString('UDP 443 is allowed', $body);
        self::assertStringContainsString('3 of 3 serve HTTP/3', $body);
    }

    public function testTurningHTTP3OnAndOffGoesThroughTheAgentAndIsAudited(): void
    {
        $this->login('admin');
        $this->agent->succeed('webserver.http3_set', $this->http3(['enabled' => true, 'websites_with_http3' => 3]));
        $res = $this->post('/server/web-server/http3', ['enabled' => '1']);
        self::assertSame(303, $res->status());
        self::assertTrue($this->lastCall('webserver.http3_set')['enabled']);
        $msg = (string) $this->flash('success');
        self::assertStringContainsString('HTTP/3 is on for 3 HTTPS website(s).', $msg);
        self::assertStringContainsString('does not allow UDP port 443', $msg, 'a closed firewall is said at once');
        $db = $this->app->container->get(\NimVor\Database\Connection::class);
        self::assertSame(1, (int) $db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'webserver.http3'"));

        $this->agent->succeed('webserver.http3_set', $this->http3(['enabled' => false]));
        $this->post('/server/web-server/http3', ['enabled' => '0']);
        self::assertFalse($this->lastCall('webserver.http3_set')['enabled']);
        self::assertStringContainsString('HTTP/3 is off', (string) $this->flash('success'));
    }

    public function testAnAgentRefusalIsShownAndACustomerCannotChangeIt(): void
    {
        $this->login('admin');
        $this->agent->fail('webserver.http3_set', 409, 'conflict', 'This Nginx (1.24.0) is older than 1.25.1');
        $this->post('/server/web-server/http3', ['enabled' => '1']);
        self::assertStringContainsString('older than 1.25.1', (string) $this->flash('error'));
        $this->login('cust');
        self::assertSame(403, $this->post('/server/web-server/http3', ['enabled' => '1'])->status());
    }

    public function testAnOlderAgentWithoutHTTP3JustLeavesTheCardOut(): void
    {
        $this->login('admin');
        $body = $this->request('GET', '/server/web-server')->body();
        self::assertStringNotContainsString('HTTP/3 (QUIC)', $body);
    }
}
