<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class LocalDomainsTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('res', 'reseller');
        $this->seedUser('cust', 'customer');
    }

    /** @return array<string, mixed> */
    private function dnsStatus(array $over = []): array
    {
        return $over + [
            'entries' => [
                ['name' => 'shop.test', 'address' => '127.0.0.1', 'wildcard' => false, 'method' => 'hosts', 'resolves' => true, 'certificate' => false],
                ['name' => 'site.test', 'address' => '127.0.0.1', 'wildcard' => true, 'method' => 'dnsmasq', 'resolves' => true, 'certificate' => true],
            ],
            'stack' => ['resolver' => 'systemd-resolved', 'nameservers' => ['127.0.0.53'], 'wildcard_supported' => false, 'wildcard_reason' => 'systemd-resolved cannot answer for a wildcard such as *.shop.test.'],
            'ca' => ['exists' => true, 'trusted' => true],
        ];
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    public function testOnlyAdministratorsUseIt(): void
    {
        $this->agent->succeed('localdns.status', $this->dnsStatus());
        foreach (['res', 'cust'] as $who) {
            $this->login($who);
            self::assertContains($this->request('GET', '/server/local-domains')->status(), [302, 403], $who);
            self::assertContains($this->post('/server/local-domains/add', ['name' => 'x.test', 'confirm' => '1'])->status(), [302, 403], $who);
            self::assertContains($this->post('/server/local-domains/remove', ['name' => 'shop.test'])->status(), [302, 403], $who);
        }
        self::assertNull($this->lastCallOrNull('localdns.add'));
        self::assertNull($this->lastCallOrNull('localdns.remove'));
    }

    public function testPageListsNamesTheResolverAndWhyAWildcardIsNotAvailable(): void
    {
        $this->login('admin');
        $this->agent->succeed('localdns.status', $this->dnsStatus());
        $page = $this->request('GET', '/server/local-domains')->body();
        foreach (['shop.test', '*.site.test', 'hosts file', 'dnsmasq (wildcard)', 'systemd-resolved', 'not available', 'cannot answer for a wildcard', 'local CA', 'Add a local domain', 'Preview'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
    }

    public function testPreviewShowsBlockersAndHidesTheApplyButton(): void
    {
        $this->login('admin');
        $this->agent->succeed('localdns.status', $this->dnsStatus());
        $plan = ['name' => 'shop.dev', 'address' => '127.0.0.1', 'wildcard' => false, 'method' => 'hosts', 'exists' => false, 'warnings' => [], 'stack' => [],
            'blockers' => ['"shop.dev" is not under a suffix reserved for local use.']];
        $this->agent->succeed('localdns.plan', $plan);
        $page = $this->request('GET', '/server/local-domains', query: ['name' => 'shop.dev'])->body();
        self::assertStringContainsString('not under a suffix reserved for local use', $page);
        self::assertStringNotContainsString('Add and check', $page);
        self::assertNull($this->lastCallOrNull('localdns.add'));
    }

    public function testApplyNeedsConfirmationThenSendsTheWish(): void
    {
        $this->login('admin');
        $this->post('/server/local-domains/add', ['name' => 'api.shop.test']);
        self::assertNotEmpty($this->flash('error'));
        self::assertNull($this->lastCallOrNull('localdns.add'));
        $this->agent->succeed('localdns.add', ['entry' => ['name' => 'api.shop.test'], 'notes' => ['api.shop.test now resolves to 127.0.0.1 on this computer.'], 'warnings' => []]);
        $this->post('/server/local-domains/add', ['name' => 'API.shop.test', 'address' => '127.0.0.1', 'wildcard' => '1', 'confirm' => '1']);
        $call = $this->lastCall('localdns.add');
        self::assertSame(['api.shop.test', '127.0.0.1', true, false], [$call['name'], $call['address'], $call['wildcard'], $call['allow_custom']]);
        self::assertStringContainsString('now resolves', (string) $this->flash('success'));
    }

    public function testRemoveAndCertificateSendOnlyTheName(): void
    {
        $this->login('admin');
        $this->agent->succeed('localdns.remove', ['entry' => ['name' => 'shop.test'], 'notes' => [], 'warnings' => []]);
        $this->post('/server/local-domains/remove', ['name' => 'Shop.test']);
        self::assertSame('shop.test', $this->lastCall('localdns.remove')['name']);
        $this->agent->succeed('localdns.certificate', ['id' => 'abc', 'issued' => true, 'names' => ['shop.test']]);
        $this->post('/server/local-domains/certificate', ['name' => 'shop.test', 'create_ca' => '1']);
        $call = $this->lastCall('localdns.certificate');
        self::assertSame(['shop.test', true], [$call['name'], $call['create_ca']]);
    }

    public function testAnAgentRefusalIsShownNotLost(): void
    {
        $this->login('admin');
        $this->agent->fail('localdns.add', 409, 'conflict', 'The local domain was not added: printer.office is already set in /etc/hosts.');
        $this->post('/server/local-domains/add', ['name' => 'printer.test', 'confirm' => '1']);
        self::assertStringContainsString('already set in /etc/hosts', (string) $this->flash('error'));
    }
}
