<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Security\Permissions;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** What a reseller can do with their own customers' websites. */
final class ResellerSitesTest extends HttpTestCase
{
    private Connection $db;
    private int $reseller;
    private int $mine;
    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->reseller = $this->seedUser('resell', 'reseller');
        $this->mine = $this->seedUser('mine', 'customer');
        $this->other = $this->seedUser('other', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        $this->db->run('UPDATE users SET parent_id = ? WHERE id = ?', [$this->reseller, $this->mine]);
        $this->agent->succeedAny();
        $this->login('resell');
    }

    /** @return array<string, mixed> */
    private function user(int $id): array
    {
        return (array) $this->app->container->get(UserRepository::class)->find($id);
    }

    public function testAResellerCreatesAWebsiteAsOneOfTheirCustomers(): void
    {
        $id = $this->app->container->get(WebsiteService::class)->create(['domain' => 'client.test', 'kind' => 'php', 'php_version' => '8.3', 'owner_id' => (string) $this->mine], $this->user($this->reseller));
        $site = $this->app->container->get(WebsiteRepository::class)->find(1, $id, null);
        self::assertSame($this->mine, (int) $site['owner_id'], 'the customer owns it');
        self::assertNotSame('resell', $site['system_user'], 'the customer\'s own system account, not the reseller\'s');
        // The reseller sees it (a customer of theirs), the other customer does not.
        self::assertNotNull($this->app->container->get(WebsiteRepository::class)->find(1, $id, $this->user($this->reseller)));
        self::assertNull($this->app->container->get(WebsiteRepository::class)->find(1, $id, $this->user($this->other)));
    }

    public function testWithoutAnOwnerTheResellerOwnsTheWebsite(): void
    {
        $id = $this->app->container->get(WebsiteService::class)->create(['domain' => 'mine.test', 'kind' => 'php', 'php_version' => '8.3'], $this->user($this->reseller));
        self::assertSame($this->reseller, (int) $this->app->container->get(WebsiteRepository::class)->find(1, $id, null)['owner_id']);
    }

    public function testSomeoneElsesCustomerOrAnAdminIsRefused(): void
    {
        $svc = $this->app->container->get(WebsiteService::class);
        $admin = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'admin'");
        foreach ([$this->other, $admin, 99999] as $who) {
            try {
                $svc->create(['domain' => 'x' . $who . '.test', 'kind' => 'php', 'php_version' => '8.3', 'owner_id' => (string) $who], $this->user($this->reseller));
                self::fail('accepted owner ' . $who);
            } catch (\NimVor\Support\ValidationException $e) {
                self::assertArrayHasKey('owner_id', $e->errors());
            }
        }
        // A customer cannot hand a website to another customer either.
        try {
            $svc->create(['domain' => 'y.test', 'kind' => 'php', 'php_version' => '8.3', 'owner_id' => (string) $this->other], $this->user($this->mine));
            self::fail('a customer chose an owner');
        } catch (\NimVor\Support\ValidationException $e) {
            self::assertArrayHasKey('owner_id', $e->errors());
        }
    }

    public function testTheFormOffersOnlyTheResellersOwnCustomers(): void
    {
        $body = $this->request('GET', '/websites/new')->body();
        self::assertStringContainsString('name="owner_id"', $body);
        self::assertStringContainsString('>mine', $body);
        self::assertStringNotContainsString('>other', $body);
        self::assertStringNotContainsString('>admin', $body);
        self::assertTrue(in_array(Permissions::SSL_MANAGE, Permissions::ownScopeAllowed(), true));
    }
}
