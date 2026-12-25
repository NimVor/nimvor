<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

final class ContainerSitesTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('op', 'operator');
        $this->agent->succeedAny();
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    private function container(): int
    {
        $uid = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'");
        $this->db()->run("INSERT INTO containers (server_id, owner_user_id, runtime, name, image, job_id, status, created_at, updated_at) VALUES (1, ?, 'docker', 'web1', 'nginx:1.27', 'aaaaaaaaaaaaaaaa', 'ready', ?, ?)", [$uid, gmdate('c'), gmdate('c')]);
        $this->agent->succeed('container.inspect', ['name' => 'web1', 'running' => true, 'state' => 'running', 'image' => 'nginx:1.27', 'ports' => [
            ['host_ip' => '127.0.0.1', 'host_port' => 8080, 'container_port' => 80, 'proto' => 'tcp'], ['host_ip' => '127.0.0.1', 'host_port' => 8443, 'container_port' => 443, 'proto' => 'tcp'], ['host_ip' => '127.0.0.1', 'host_port' => 5353, 'container_port' => 53, 'proto' => 'udp'],
        ], 'mounts' => [], 'env_names' => [], 'labels' => [], 'addresses' => [], 'command' => []]);
        $this->agent->succeed('container.logs', ['log' => '']);
        return $this->db()->lastInsertId();
    }

    private function compose(): int
    {
        $uid = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'");
        $this->db()->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, deployed, created_at, updated_at) VALUES (1, ?, 'shop', 'aaaaaaaaaaaaaaaa', 'ready', 1, ?, ?)", [$uid, gmdate('c'), gmdate('c')]);
        $this->agent->succeed('compose.status', ['name' => 'shop', 'yaml' => "services: {}\n", 'env_names' => [], 'services' => [
            ['name' => 'web', 'state' => 'running', 'ports' => ['127.0.0.1:20001 → 80/tcp']], ['name' => 'db', 'state' => 'running', 'ports' => []],
        ]]);
        $this->agent->succeed('compose.logs', ['log' => '']);
        return $this->db()->lastInsertId();
    }

    private function proxySite(string $domain = 'old.example.test', string $target = 'http://127.0.0.1:3000'): int
    {
        $admin = (array) $this->app->container->get(UserRepository::class)->find((int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'"));
        return $this->app->container->get(WebsiteService::class)->create(['domain' => $domain, 'kind' => 'proxy', 'proxy_pass' => $target], $admin);
    }

    public function testPublishingOnANewDomainCreatesAReverseProxyWebsiteToTheContainersPort(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'App.Example.Test', 'port' => '8080', 'scheme' => 'http']);
        self::assertStringContainsString('now serves web1', (string) $this->flash('success'));
        $site = $this->db()->fetch("SELECT * FROM websites WHERE domain = 'app.example.test'");
        self::assertSame('proxy', $site['kind']);
        self::assertSame('http://127.0.0.1:8080', $site['proxy_pass']);
        self::assertStringContainsString('http:\/\/127.0.0.1:8080', (string) json_encode($this->lastCall('sites.apply')));
        $link = $this->db()->fetch('SELECT * FROM container_sites');
        self::assertSame(['container', $id, (int) $site['id'], 8080, 'http'], [$link['kind'], (int) $link['ref_id'], (int) $link['website_id'], (int) $link['port'], $link['scheme']]);
        self::assertSame(1, (int) $this->db()->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'container.publish'"));
        $page = $this->request('GET', "/containers/$id")->body();
        foreach (['app.example.test', '→ http://127.0.0.1:8080', 'unlink', 'Publish on this domain'] as $w) {
            self::assertStringContainsString($w, $page, $w);
        }
    }

    public function testAnHTTPSApplicationIsReachedOverHTTPS(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'secure.example.test', 'port' => '8443', 'scheme' => 'https']);
        self::assertSame('https://127.0.0.1:8443', $this->db()->scalar("SELECT proxy_pass FROM websites WHERE domain = 'secure.example.test'"));
        self::assertStringContainsString('https:\/\/127.0.0.1:8443', (string) json_encode($this->lastCall('sites.apply')));
    }

    public function testOnlyPublishedTcpPortsAndKnownSchemesAreAccepted(): void
    {
        $this->login('admin');
        $id = $this->container();
        foreach ([['port' => '9999', 'scheme' => 'http'], ['port' => '5353', 'scheme' => 'http'], ['port' => '8080', 'scheme' => 'ftp'], ['port' => '', 'scheme' => 'http'], ['port' => '8080; id', 'scheme' => 'http']] as $c) {
            $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'x.example.test'] + $c);
            self::assertNotNull($this->flash('error'), json_encode($c));
        }
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
        self::assertSame(0, (int) $this->db()->scalar("SELECT COUNT(*) FROM websites WHERE domain = 'x.example.test'"));
    }

    public function testABadDomainOrOneThatBelongsToAnotherWebsiteIsRefusedWithoutALink(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->proxySite('taken.example.test');
        foreach (['not a domain', 'taken.example.test', ''] as $d) {
            $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => $d, 'port' => '8080', 'scheme' => 'http']);
            self::assertNotNull($this->flash('error'), $d);
        }
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
    }

    public function testAnExistingProxyWebsiteIsRetargetedAndPutBackWhenTheWebServerRefuses(): void
    {
        $this->login('admin');
        $id = $this->container();
        $site = $this->proxySite();
        $this->post("/containers/$id/publish", ['mode' => 'existing', 'site_id' => (string) $site, 'port' => '8080', 'scheme' => 'http']);
        self::assertSame('http://127.0.0.1:8080', $this->db()->scalar("SELECT proxy_pass FROM websites WHERE id = $site"));
        self::assertSame(1, (int) $this->db()->scalar("SELECT COUNT(*) FROM container_sites WHERE website_id = $site"));
        // A second container cannot take the same website.
        $this->post("/containers/$id/publish", ['mode' => 'existing', 'site_id' => (string) $site, 'port' => '8443', 'scheme' => 'http']);
        self::assertStringContainsString('already serves', (string) $this->flash('error'));
        // The web server refuses the new configuration: the website is as it was and nothing is linked.
        $other = $this->proxySite('other.example.test', 'http://127.0.0.1:4000');
        $this->agent->fail('sites.apply', 409, 'failed', 'nginx: configuration file test failed');
        $this->post("/containers/$id/publish", ['mode' => 'existing', 'site_id' => (string) $other, 'port' => '8443', 'scheme' => 'http']);
        self::assertNotNull($this->flash('error'));
        self::assertSame('http://127.0.0.1:4000', $this->db()->scalar("SELECT proxy_pass FROM websites WHERE id = $other"));
        self::assertSame(0, (int) $this->db()->scalar("SELECT COUNT(*) FROM container_sites WHERE website_id = $other"));
    }

    public function testOnlyPlainReverseProxyWebsitesCanBeTakenOver(): void
    {
        $this->login('admin');
        $id = $this->container();
        $admin = (array) $this->app->container->get(UserRepository::class)->find((int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'"));
        $php = $this->app->container->get(WebsiteService::class)->create(['domain' => 'php.example.test', 'kind' => 'php', 'php_version' => '8.3'], $admin);
        $this->post("/containers/$id/publish", ['mode' => 'existing', 'site_id' => (string) $php, 'port' => '8080', 'scheme' => 'http']);
        self::assertStringContainsString('cannot be pointed', (string) $this->flash('error'));
        $node = $this->proxySite('node.example.test');
        $this->db()->run("UPDATE websites SET app_runtime = 'node:20.17.0' WHERE id = $node");
        $this->post("/containers/$id/publish", ['mode' => 'existing', 'site_id' => (string) $node, 'port' => '8080', 'scheme' => 'http']);
        self::assertStringContainsString('cannot be pointed', (string) $this->flash('error'));
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
    }

    public function testACertificateIsAskedForOnRequestAndItsFailureDoesNotUndoTheWebsite(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->agent->succeed('ssl.issue', ['cert_file' => '/etc/letsencrypt/live/a.example.test/fullchain.pem', 'key_file' => '/etc/letsencrypt/live/a.example.test/privkey.pem']);
        $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'a.example.test', 'port' => '8080', 'scheme' => 'http', 'ssl' => '1']);
        self::assertStringContainsString('HTTPS is on', (string) $this->flash('success'));
        self::assertSame(['a.example.test'], $this->lastCall('ssl.issue')['names']);
        self::assertSame(1, (int) $this->db()->scalar("SELECT https FROM websites WHERE domain = 'a.example.test'"));
        $id2 = $this->db()->lastInsertId();
        $this->agent->fail('ssl.issue', 409, 'failed', 'The domain does not point to this server.');
        $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'b.example.test', 'port' => '8443', 'scheme' => 'http', 'ssl' => '1']);
        $msg = (string) $this->flash('success');
        self::assertStringContainsString('works over HTTP', $msg);
        self::assertStringContainsString('does not point to this server', $msg);
        self::assertSame(1, (int) $this->db()->scalar("SELECT COUNT(*) FROM websites WHERE domain = 'b.example.test'"));
        self::assertSame(2, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
        unset($id2);
    }

    public function testUnlinkingKeepsTheWebsiteAndRemovingTheContainerNamesTheWebsitesLeftBehind(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'one.example.test', 'port' => '8080', 'scheme' => 'http']);
        $link = (int) $this->db()->scalar('SELECT id FROM container_sites');
        $this->post("/containers/sites/$link/unlink", []);
        self::assertStringContainsString('was kept', (string) $this->flash('success'));
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
        self::assertSame(1, (int) $this->db()->scalar("SELECT COUNT(*) FROM websites WHERE domain = 'one.example.test'"));
        $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'two.example.test', 'port' => '8080', 'scheme' => 'http']);
        $this->agent->succeed('container.remove', ['removed' => 'web1']);
        $this->post("/containers/$id/remove", ['force' => '1']);
        $msg = (string) $this->flash('success');
        self::assertStringContainsString('two.example.test', $msg);
        self::assertStringContainsString('still point', $msg);
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
        self::assertSame(1, (int) $this->db()->scalar("SELECT COUNT(*) FROM websites WHERE domain = 'two.example.test'"));
    }

    public function testAWebsiteDeletedElsewhereIsForgotten(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'gone.example.test', 'port' => '8080', 'scheme' => 'http']);
        $this->db()->run("DELETE FROM websites WHERE domain = 'gone.example.test'");
        $page = $this->request('GET', "/containers/$id")->body();
        self::assertStringNotContainsString('gone.example.test', $page);
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
    }

    public function testAComposeApplicationIsPublishedThroughItsServicesPorts(): void
    {
        $this->login('admin');
        $id = $this->compose();
        $page = $this->request('GET', "/containers/compose/$id")->body();
        self::assertStringContainsString('web: 20001 → 80/tcp', $page);
        self::assertStringNotContainsString('db: ', substr($page, (int) strpos($page, 'Publish on this domain') - 600, 600));
        $this->post("/containers/compose/$id/publish", ['mode' => 'new', 'domain' => 'shop.example.test', 'port' => '20001', 'scheme' => 'http']);
        self::assertSame('http://127.0.0.1:20001', $this->db()->scalar("SELECT proxy_pass FROM websites WHERE domain = 'shop.example.test'"));
        self::assertSame('compose', $this->db()->scalar('SELECT kind FROM container_sites'));
        $this->post("/containers/compose/$id/publish", ['mode' => 'new', 'domain' => 'x.example.test', 'port' => '3306', 'scheme' => 'http']);
        self::assertNotNull($this->flash('error'));
        $this->agent->succeed('compose.remove', ['job_id' => '0123456789abcdef']);
        $this->post("/containers/compose/$id/remove", []);
        self::assertStringContainsString('shop.example.test', (string) $this->flash('success'));
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
    }

    public function testOnlyPeopleWithThePermissionCanPublishOrUnlink(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'p.example.test', 'port' => '8080', 'scheme' => 'http']);
        $link = (int) $this->db()->scalar('SELECT id FROM container_sites');
        $this->login('op');
        self::assertContains($this->post("/containers/$id/publish", ['mode' => 'new', 'domain' => 'q.example.test', 'port' => '8080', 'scheme' => 'http'])->status(), [302, 403]);
        self::assertContains($this->post("/containers/sites/$link/unlink", [])->status(), [302, 403]);
        self::assertSame(1, (int) $this->db()->scalar('SELECT COUNT(*) FROM container_sites'));
        self::assertSame(0, (int) $this->db()->scalar("SELECT COUNT(*) FROM websites WHERE domain = 'q.example.test'"));
        $this->login('admin');
        self::assertSame(404, $this->post('/containers/9999/publish', ['port' => '1'])->status());
        self::assertSame(404, $this->post('/containers/sites/9999/unlink', [])->status());
    }

    public function testAContainerWithoutPublishedPortsExplainsInsteadOfOfferingAForm(): void
    {
        $this->login('admin');
        $uid = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'");
        $this->db()->run("INSERT INTO containers (server_id, owner_user_id, runtime, name, image, job_id, status, created_at, updated_at) VALUES (1, ?, 'docker', 'web1', 'nginx:1.27', 'aaaaaaaaaaaaaaaa', 'ready', ?, ?)", [$uid, gmdate('c'), gmdate('c')]);
        $id = $this->db()->lastInsertId();
        $this->agent->succeed('container.inspect', ['name' => 'web1', 'running' => true, 'state' => 'running', 'image' => 'nginx:1.27', 'ports' => [], 'mounts' => [], 'env_names' => [], 'labels' => [], 'addresses' => [], 'command' => []]);
        $this->agent->succeed('container.logs', ['log' => '']);
        $page = $this->request('GET', "/containers/$id")->body();
        self::assertStringContainsString('publishes no port', $page);
        self::assertStringNotContainsString('Publish on this domain', $page);
    }
}
