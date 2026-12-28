<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

/** Local domains are part of Add website: only an administrator creates them, and only after saying so. */
final class LocalWebsiteTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->agent->succeed('localdns.add', ['notes' => []]);
        $this->agent->succeed('localdns.certificate', ['id' => 'cert-1']);
        $this->agent->succeed('localca.install', ['cert_file' => '/var/lib/nimvor/certs/shop.test/fullchain.pem', 'key_file' => '/var/lib/nimvor/certs/shop.test/privkey.pem']);
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }

    /** @param array<string, mixed> $more */
    private function add(string $domain, array $more = []): ?array
    {
        $this->post('/websites/new', $more + ['domain' => $domain, 'kind' => 'static', 'document_root_sub' => 'public_html', 'aliases' => '']);
        return $this->db()->fetch('SELECT * FROM websites WHERE domain = ?', [$domain]);
    }

    public function testTheWizardOffersTheQuestion(): void
    {
        $page = $this->request('GET', '/websites/new')->body();
        self::assertStringContainsString('Would you like to create it as a local domain?', $page);
        self::assertStringContainsString('name="local_https"', $page);
    }

    public function testAnAdministratorCreatesALocalDomainOnlyByChoice(): void
    {
        $plain = $this->add('docs.test', ['domain_kind' => 'standard']);
        self::assertSame(0, (int) $plain['is_local']);
        self::assertSame(0, $this->calls('localdns.add'));

        $local = $this->add('shop.test', ['domain_kind' => 'local', 'local_https' => '1']);
        self::assertSame(1, (int) $local['is_local']);
        self::assertSame('shop.test', $this->lastCall('localdns.add')['name']);
        self::assertSame(['id' => 'cert-1', 'domain' => 'shop.test'], $this->lastCall('localca.install'));
        self::assertSame('custom', $this->db()->scalar('SELECT ssl_mode FROM websites WHERE id = ?', [$local['id']]));

        $this->agent->succeed('discovery.inventory', ['websites' => ['nginx_version' => '1.24.0', 'catch_all_vhosts' => 0, 'warnings' => [], 'websites' => []]]);
        self::assertStringContainsString('shop.test', $this->request('GET', '/websites', query: ['kind' => 'local'])->body());
        self::assertStringNotContainsString('shop.test', $this->request('GET', '/websites', query: ['kind' => 'public'])->body());

        // A public name cannot be called local.
        self::assertNull($this->add('example.com', ['domain_kind' => 'local']));
    }

    public function testACustomerCannotCreateALocalDomain(): void
    {
        $this->seedUser('cust', 'customer');
        $this->login('cust');
        self::assertNull($this->add('mine.test'));
        self::assertNull($this->add('mine.lan', ['domain_kind' => 'standard']));
        self::assertNull($this->add('mine.example.com', ['aliases' => 'mine.internal']));
        self::assertNull($this->add('mine.example.org', ['domain_kind' => 'local']));
        self::assertNotNull($this->add('mine.example.net'));
        $id = (int) $this->db()->scalar("SELECT id FROM websites WHERE domain = 'mine.example.net'");
        self::assertSame(403, $this->post("/sites/$id/local", ['do' => 'enable'])->status());
    }
}
