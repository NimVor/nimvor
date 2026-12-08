<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** SSL/TLS for resellers: hosts, AutoSSL, certificates and keys of their own and their customers' websites only. */
final class ResellerSslTest extends HttpTestCase
{
    private Connection $db;
    private int $reseller;
    private int $mine;
    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (array) $this->app->container->get(UserRepository::class)->find($this->seedUser('admin', 'admin'));
        $this->reseller = $this->seedUser('resell', 'reseller');
        $customer = $this->seedUser('cust', 'customer');
        $stranger = $this->seedUser('stranger', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        $this->db->run('UPDATE users SET parent_id = ? WHERE id = ?', [$this->reseller, $customer]);
        $svc = $this->app->container->get(WebsiteService::class);
        $users = $this->app->container->get(UserRepository::class);
        $this->mine = $svc->create(['domain' => 'client.test', 'kind' => 'static'], (array) $users->find($customer));
        $this->other = $svc->create(['domain' => 'secret.test', 'kind' => 'static'], (array) $users->find($stranger));
        $svc->create(['domain' => 'staff.test', 'kind' => 'static'], $admin);

        $cert = static fn (string $n, array $names): array => ['file' => "/etc/letsencrypt/live/$n/fullchain.pem", 'common_name' => $n, 'dns_names' => $names, 'days_remaining' => 60, 'expired' => false, 'self_signed' => false];
        $this->agent->succeed('ssl.store', [
            'certificates' => [
                ['source' => 'letsencrypt', 'name' => 'client.test', 'certificate' => $cert('client.test', ['client.test', 'www.client.test']), 'used_by' => [], 'deletable' => true],
                ['source' => 'letsencrypt', 'name' => 'secret.test', 'certificate' => $cert('secret.test', ['secret.test']), 'used_by' => [], 'deletable' => true],
                ['source' => 'letsencrypt', 'name' => 'mixed', 'certificate' => $cert('mixed', ['client.test', 'secret.test']), 'used_by' => [], 'deletable' => true],
            ],
            'hosts' => [
                ['name' => 'client.test', 'file' => 'a.conf', 'enabled' => true, 'https' => true, 'covered' => true, 'nimvor' => true, 'certificate' => $cert('client.test', ['client.test'])],
                ['name' => 'secret.test', 'file' => 'b.conf', 'enabled' => true, 'https' => true, 'covered' => true, 'nimvor' => true, 'certificate' => $cert('secret.test', ['secret.test'])],
            ],
        ]);
        $this->agent->succeed('ssl.renewal_status', ['certbot_installed' => true, 'timer_active' => true, 'method' => 'certbot.timer']);
        $this->agent->succeed('ssl.keys', ['keys' => [
            ['id' => 'client.test-1', 'names' => ['client.test'], 'key_type' => 'ecdsa256', 'has_csr' => true, 'created' => '2026-01-01T00:00:00Z'],
            ['id' => 'secret.test-1', 'names' => ['secret.test'], 'key_type' => 'ecdsa256', 'has_csr' => true, 'created' => '2026-01-01T00:00:00Z'],
        ], 'key_types' => ['ecdsa256']]);
        $this->login('resell');
    }

    public function testHostsAndCertificatesShowOnlyTheResellersCustomersWebsites(): void
    {
        $hosts = $this->request('GET', '/ssl/hosts')->body();
        self::assertStringContainsString('client.test', $hosts);
        self::assertStringNotContainsString('secret.test', $hosts);
        $certs = $this->request('GET', '/ssl/certificates')->body();
        self::assertStringContainsString('www.client.test', $certs);
        self::assertStringNotContainsString('secret.test', $certs, 'neither the other certificate nor the mixed one');
        self::assertStringNotContainsString('TLS configuration', $hosts);
    }

    public function testDeletingACertificateIsLimitedToTheirOwn(): void
    {
        $this->agent->succeed('ssl.delete', ['deleted' => 'x']);
        $this->post('/ssl/certificates/delete', ['source' => 'letsencrypt', 'name' => 'secret.test']);
        $this->post('/ssl/certificates/delete', ['source' => 'letsencrypt', 'name' => 'mixed']);
        self::assertSame(0, $this->calls('ssl.delete'));
        $this->post('/ssl/certificates/delete', ['source' => 'letsencrypt', 'name' => 'client.test']);
        self::assertSame(1, $this->calls('ssl.delete'));
    }

    public function testKeysAreScopedAndACsrOnlyForTheirNames(): void
    {
        $this->agent->succeed('ssl.key', ['id' => 'secret.test-1', 'names' => ['secret.test'], 'csr' => 'CSR', 'key_type' => 'ecdsa256']);
        $body = $this->request('GET', '/ssl/keys', query: ['id' => 'secret.test-1'])->body();
        self::assertStringNotContainsString('secret.test', $body);
        self::assertStringContainsString('client.test-1', $body);
        self::assertNotSame(200, $this->request('GET', '/ssl/keys/csr', query: ['id' => 'secret.test-1'])->status());

        $this->agent->succeed('ssl.key_delete', ['deleted' => 'x']);
        $this->post('/ssl/keys/delete', ['id' => 'secret.test-1']);
        self::assertSame(0, $this->calls('ssl.key_delete'));

        $this->agent->succeed('ssl.csr_create', ['id' => 'x-1']);
        $this->post('/ssl/keys', ['names' => 'secret.test', 'key_type' => 'ecdsa256']);
        self::assertSame(0, $this->calls('ssl.csr_create'));
        $this->post('/ssl/keys', ['names' => 'client.test, www.client.test', 'key_type' => 'ecdsa256']);
        self::assertSame(1, $this->calls('ssl.csr_create'));
    }

    public function testAutoSslRunsOnlyForTheirWebsites(): void
    {
        $this->db->run("UPDATE websites SET auto_ssl = ''");
        $this->post('/ssl/autossl/run');
        $queued = $this->db->fetchAll("SELECT domain FROM websites WHERE auto_ssl IN ('pending', 'renew') ORDER BY domain");
        self::assertSame(['client.test'], array_column($queued, 'domain'), 'not the other customer\'s or the staff website');
        self::assertStringNotContainsString('secret.test', $this->request('GET', '/ssl/autossl')->body());
    }

    public function testServerWideTlsAndServiceCertificatesStayWithAdministrators(): void
    {
        foreach (['/ssl/tls', '/ssl/services'] as $page) {
            self::assertSame(403, $this->request('GET', $page)->status(), $page);
        }
        $this->post('/ssl/tls', ['profile' => 'modern']);
        self::assertSame(0, $this->calls('ssl.tls_set'));
        $this->post('/ssl/renewal');
        self::assertSame(0, $this->calls('ssl.renewal_enable'));
    }

    public function testACustomerStillHasOnlyTheirWebsitesOwnPage(): void
    {
        $this->post('/logout');
        $this->login('cust');
        self::assertSame(403, $this->request('GET', '/ssl/hosts')->status());
    }
}
