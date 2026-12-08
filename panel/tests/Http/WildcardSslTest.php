<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\CloudflareSiteService;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** A wildcard certificate (*.domain), proved with a DNS record, for a website and its subdomains. */
final class WildcardSslTest extends HttpTestCase
{
    private int $site;
    private int $cust;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->cust = $this->seedUser('cust', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        $this->agent->succeed('sites.apply', ['changed' => []]);
        $this->agent->succeed('ssl.renewal_status', ['certbot_installed' => true, 'timer_active' => true, 'method' => 'systemd']);
        $this->agent->succeed('ssl.inspect', ['common_name' => 'shop.test', 'dns_names' => ['shop.test'], 'issuer' => 'R11', 'not_after' => '2027-01-30T00:00:00Z', 'days_remaining' => 60, 'expired' => false]);
        $users = $this->app->container->get(UserRepository::class);
        $this->site = $this->app->container->get(WebsiteService::class)->create(['domain' => 'shop.test', 'kind' => 'static'], (array) $users->find($this->cust));
    }

    private function connectCloudflare(): void
    {
        $cf = $this->app->container->get(CloudflareSiteService::class);
        $cf->setTransport(static function (string $method, string $url, ?array $body, string $token): array {
            $ok = static fn (mixed $r): array => ['status' => 200, 'body' => ['success' => true, 'result' => $r]];
            return match (true) {
                str_contains($url, '/user/tokens/verify') => $ok(['status' => 'active']),
                str_contains($url, '/zones?per_page=50') => $ok([['id' => str_repeat('a', 32), 'name' => 'shop.test', 'status' => 'active']]),
                default => $ok([]),
            };
        });
        $site = (array) $this->app->container->get(\NimVor\Repositories\WebsiteRepository::class)->find(1, $this->site, null);
        $cf->connect($site, 'cf-token-abcdef_ABCDEF12345', null);
    }

    private function url(string $tail = ''): string
    {
        return '/sites/' . $this->site . '/ssl' . $tail;
    }

    public function testWithoutAnyDNSItExplainsWhatIsNeeded(): void
    {
        $this->login('cust');
        $body = $this->request('GET', $this->url())->body();
        self::assertStringContainsString('Wildcard certificate', $body);
        self::assertStringContainsString('needs to reach the domain', $body);
        self::assertStringNotContainsString('Issue wildcard certificate', $body);
        $this->post($this->url('/wildcard'), ['dns' => 'cloudflare']);
        self::assertSame(0, $this->calls('ssl.wildcard_issue'), 'nothing is asked of the server without DNS access');
    }

    public function testWithCloudflareConnectedTheTokenIsStoredOnTheServerAndTheCertificateIssued(): void
    {
        $this->connectCloudflare();
        $this->login('cust');
        self::assertStringContainsString('Issue wildcard certificate', $this->request('GET', $this->url())->body());

        $this->agent->succeed('ssl.dns_credentials', ['stored' => true]);
        $this->agent->succeed('ssl.wildcard_issue', ['cert_file' => '/etc/letsencrypt/live/shop.test/fullchain.pem', 'key_file' => '/etc/letsencrypt/live/shop.test/privkey.pem', 'wildcard' => true, 'dns' => 'cloudflare']);
        $res = $this->post($this->url('/wildcard'), ['dns' => 'cloudflare', 'staging' => '1']);
        self::assertSame(303, $res->status());
        $cred = $this->lastCall('ssl.dns_credentials');
        self::assertSame('cloudflare', $cred['provider']);
        self::assertSame('shop.test', $cred['domain']);
        self::assertSame('cf-token-abcdef_ABCDEF12345', $cred['token'], 'the website\'s own token goes to its server, for renewals');
        $issue = $this->lastCall('ssl.wildcard_issue');
        self::assertSame(['cert_name' => 'shop.test', 'dns' => 'cloudflare'], array_intersect_key($issue, ['cert_name' => 1, 'dns' => 1]));
        self::assertTrue($issue['staging']);
        self::assertStringContainsString('Wildcard certificate issued for shop.test and *.shop.test', (string) $this->flash('success'));
        $site = $this->db->fetch('SELECT * FROM websites WHERE id = ?', [$this->site]);
        self::assertSame('letsencrypt', $site['ssl_mode']);
        self::assertSame('/etc/letsencrypt/live/shop.test/fullchain.pem', $site['cert_file']);
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'ssl.wildcard' AND result = 'success'"));
    }

    public function testSubdomainWebsitesUseTheWildcardCertificateToo(): void
    {
        $this->connectCloudflare();
        $users = $this->app->container->get(UserRepository::class);
        $ws = $this->app->container->get(WebsiteService::class);
        $parent = (array) $this->app->container->get(\NimVor\Repositories\WebsiteRepository::class)->find(1, $this->site, null);
        $ws->createChild($parent, 'subdomain', ['subdomain' => 'blog'], (array) $users->find($this->cust));
        $custom = $ws->createChild($parent, 'subdomain', ['subdomain' => 'own'], (array) $users->find($this->cust))['id'];
        $this->db->run("UPDATE websites SET ssl_mode = 'custom', cert_file = '/c/own.pem', key_file = '/c/own.key', https = 1 WHERE id = ?", [$custom]);
        $this->login('cust');
        $this->agent->succeed('ssl.dns_credentials', ['stored' => true]);
        $this->agent->succeed('ssl.wildcard_issue', ['cert_file' => '/etc/letsencrypt/live/shop.test/fullchain.pem', 'key_file' => '/etc/letsencrypt/live/shop.test/privkey.pem']);
        $this->post($this->url('/wildcard'), ['dns' => 'cloudflare']);
        self::assertStringContainsString('1 subdomain website(s) now use it', (string) $this->flash('success'));
        $blog = $this->db->fetch("SELECT * FROM websites WHERE domain = 'blog.shop.test'");
        self::assertSame('/etc/letsencrypt/live/shop.test/fullchain.pem', $blog['cert_file']);
        $own = $this->db->fetch("SELECT * FROM websites WHERE domain = 'own.shop.test'");
        self::assertSame('/c/own.pem', $own['cert_file'], 'an uploaded certificate of its own is left alone');
    }

    public function testAnAgentRefusalLeavesTheWebsiteAsItWas(): void
    {
        $this->connectCloudflare();
        $this->login('cust');
        $this->agent->succeed('ssl.dns_credentials', ['stored' => true]);
        $this->agent->fail('ssl.wildcard_issue', 500, 'failed', 'Some challenges have failed.');
        $this->post($this->url('/wildcard'), ['dns' => 'cloudflare']);
        self::assertStringContainsString('challenges have failed', (string) $this->flash('error'));
        $site = $this->db->fetch('SELECT * FROM websites WHERE id = ?', [$this->site]);
        self::assertSame('none', $site['ssl_mode']);
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'ssl.wildcard' AND result = 'failure'"));
    }

    public function testAnOrdinaryCertificateCannotReplaceAWildcardOneByAccident(): void
    {
        $this->agent->succeed('ssl.inspect', ['common_name' => 'shop.test', 'dns_names' => ['shop.test', '*.shop.test'], 'issuer' => 'R11', 'not_after' => '2027-01-30T00:00:00Z', 'days_remaining' => 60, 'expired' => false]);
        $this->db->run("UPDATE websites SET https = 1, ssl_mode = 'letsencrypt', cert_file = '/etc/letsencrypt/live/shop.test/fullchain.pem', key_file = '/etc/letsencrypt/live/shop.test/privkey.pem' WHERE id = ?", [$this->site]);
        $this->login('cust');
        $this->post($this->url('/issue'), []);
        self::assertSame(0, $this->calls('ssl.issue'));
        self::assertStringContainsString('wildcard certificate', (string) $this->flash('error'));
        self::assertStringContainsString('Active', $this->request('GET', $this->url())->body());
    }

    public function testAnUnknownDNSChoiceIsRefused(): void
    {
        $this->login('cust');
        $this->post($this->url('/wildcard'), ['dns' => 'route53']);
        self::assertSame(0, $this->calls('ssl.wildcard_issue'));
    }
}
