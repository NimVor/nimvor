<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Services\MailReputationService;
use NimVor\Tests\Support\HttpTestCase;

/** The server's mail reputation: reverse name, forward name and blocklists, from DNS answers (faked here). */
final class MailReputationTest extends HttpTestCase
{
    /** @var array<string, list<string>> */
    private array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->agent->succeed('mail.status', ['installed' => ['postfix' => true, 'dovecot' => true, 'imap' => true, 'lmtp' => true, 'opendkim' => true], 'configured' => true, 'hostname' => 'mail.host.test', 'running' => ['postfix' => true, 'dovecot' => true, 'opendkim' => true], 'domains' => [], 'mailboxes' => [], 'aliases' => []]);
        $this->agent->succeed('system.info', ['system' => ['interfaces' => [['name' => 'eth0', 'addresses' => ['203.0.113.7/24']]]]]);
        $this->app->container->instance(MailReputationService::class, new MailReputationService(fn (string $type, string $name): array => $this->dns[$type . ' ' . $name] ?? []));
    }

    public function testAHealthyServerIsAllClear(): void
    {
        $this->dns = ['PTR 7.113.0.203.in-addr.arpa' => ['mail.host.test.'], 'A mail.host.test' => ['203.0.113.7']];
        $page = $this->request('GET', '/mail/reputation')->body();
        self::assertStringContainsString('The reverse name is mail.host.test.', $page);
        self::assertStringContainsString('mail.host.test points at 203.0.113.7.', $page);
        self::assertSame(4, substr_count($page, 'Not listed.'));
        self::assertStringNotContainsString('is-bad', $page);
    }

    public function testMissingReverseNameAndAListingAreReported(): void
    {
        $this->dns = ['A mail.host.test' => ['198.51.100.9'], 'A 7.113.0.203.zen.spamhaus.org' => ['127.255.255.254'], 'A 7.113.0.203.bl.spamcop.net' => ['127.0.0.2']];
        $page = $this->request('GET', '/mail/reputation')->body();
        self::assertStringContainsString('The address has no reverse name', $page);
        self::assertStringContainsString('points at 198.51.100.9, not at 203.0.113.7', $page);
        self::assertStringContainsString('Listed (127.0.0.2)', $page);
        self::assertStringContainsString('does not answer these lookups', $page, 'a refusal is unknown, not clean and not listed');
    }

    public function testACustomerCannotOpenIt(): void
    {
        $this->seedUser('cust', 'customer');
        $this->login('cust');
        self::assertStringNotContainsString('Blocklists', $this->request('GET', '/mail/reputation')->body());
    }
}
