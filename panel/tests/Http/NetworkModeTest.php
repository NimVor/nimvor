<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Services\NetworkModeService;
use NimVor\Tests\Support\HttpTestCase;

final class NetworkModeTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('res', 'reseller');
        $this->seedUser('cust', 'customer');
    }

    /** @return array<string, mixed> */
    private function netStatus(array $over = []): array
    {
        return $over + [
            'supported' => true,
            'detected' => ['kind' => 'all', 'port' => 8443, 'addresses' => ['*']],
            'port' => 8443, 'listens' => ['8443', '[::]:8443'], 'hostname' => 'devbox', 'ipv6' => true,
            'configured' => null, 'note' => 'No mode has been chosen: this server keeps the way the panel was installed and NimVor changes nothing until you choose one.',
            'interfaces' => [
                ['name' => 'eth0', 'default' => true, 'eligible' => true, 'addresses' => [['address' => '192.168.1.10', 'prefix' => 24, 'subnet' => '192.168.1.0/24', 'class' => 'private']]],
                ['name' => 'wan0', 'default' => false, 'eligible' => false, 'addresses' => [['address' => '203.0.113.5', 'prefix' => 24, 'subnet' => '203.0.113.0/24', 'class' => 'public']]],
            ],
            'mdns' => ['installed' => false, 'active' => false],
            'certificate' => ['file' => '/etc/ssl/p.crt', 'names' => ['devbox'], 'days_left' => 700, 'self_signed' => true, 'local_ca' => false],
            'local_ca' => ['exists' => false, 'trusted' => false, 'trust_state' => 'no_ca'],
            'firewall' => ['backend' => 'ufw', 'anywhere' => true, 'from' => []],
            'listeners' => [['address' => '0.0.0.0', 'port' => 8443, 'process' => 'nginx']],
            'urls' => ['https://192.168.1.10:8443', 'https://localhost:8443'],
        ];
    }

    private function plan(array $over = []): array
    {
        return $over + [
            'mode' => 'lan', 'current' => ['kind' => 'all'], 'target' => ['kind' => 'lan'], 'listen' => ['8443'],
            'changes' => ['Nginx refuses every client that is not this computer or on 192.168.1.0/24.', 'Firewall (ufw): allow 8443/tcp from 192.168.1.0/24 only.'],
            'warnings' => ['Avahi (mDNS) is not installed: other computers must use the IP address.'], 'blockers' => [],
            'urls' => ['https://192.168.1.10:8443', 'https://localhost:8443'], 'needs_acknowledgement' => true, 'names' => ['localhost'],
        ];
    }

    public function testOnlyAdministratorsSeeIt(): void
    {
        $this->agent->succeed('netmode.status', $this->netStatus());
        foreach (['res', 'cust'] as $who) {
            $this->login($who);
            self::assertContains($this->request('GET', '/server/network')->status(), [302, 403], $who);
            self::assertContains($this->post('/server/network/apply', ['mode' => 'public', 'confirm' => '1', 'acknowledge_exposure' => '1'])->status(), [302, 403], $who);
        }
        self::assertNull($this->lastCallOrNull('netmode.apply'));
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    public function testAListenerWhoseProgramNameTheAgentCannotSeeIsNotAConflictAndDoesNotBreakThePage(): void
    {
        // The agent leaves "process" out when it is shown no program name (its sandbox): the panel's own Nginx socket.
        $this->login('admin');
        $this->agent->succeed('netmode.status', $this->netStatus(['listeners' => [['address' => '0.0.0.0', 'port' => 8443]]]));
        $res = $this->request('GET', '/server/network');
        self::assertSame(200, $res->status());
        self::assertStringNotContainsString('Another program', $res->body());
    }

    public function testAnotherProgramOnThePanelsPortIsStillReported(): void
    {
        $this->login('admin');
        $this->agent->succeed('netmode.status', $this->netStatus(['listeners' => [['address' => '0.0.0.0', 'port' => 8443, 'process' => 'sshd']]]));
        $res = $this->request('GET', '/server/network');
        self::assertSame(200, $res->status());
        self::assertStringContainsString('Another program', $res->body());
        self::assertStringContainsString('sshd', $res->body());
    }

    public function testPageShowsHowThePanelIsReachedAndTheInterfaces(): void
    {
        $this->login('admin');
        $this->agent->succeed('netmode.status', $this->netStatus());
        $page = $this->request('GET', '/server/network')->body();
        foreach (['Every address', 'on port', 'none yet', 'https://192.168.1.10:8443', '192.168.1.10/24', 'default route', 'public', 'ufw: port 8443 is open to everyone', 'Avahi is not installed', 'Preview the change', 'This computer only', 'Local network'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        // Only an interface with a private address can be chosen for the local network.
        self::assertStringContainsString('value="eth0"', $page);
        self::assertStringNotContainsString('value="wan0"', $page);
        self::assertStringNotContainsString('Apply and check', $page);
    }

    public function testPageSaysWhenItCannotApply(): void
    {
        $this->login('admin');
        $this->agent->succeed('netmode.status', ['supported' => false, 'reason' => 'The panel is not served over HTTPS by Nginx on this server (it was installed without --public-https).', 'interfaces' => []]);
        $page = $this->request('GET', '/server/network')->body();
        self::assertStringContainsString('without --public-https', $page);
        self::assertStringNotContainsString('Preview the change', $page);
    }

    public function testPreviewShowsThePlanAndChangesNothing(): void
    {
        $this->login('admin');
        $this->agent->succeed('netmode.status', $this->netStatus());
        $this->agent->succeed('netmode.plan', $this->plan());
        $page = $this->request('GET', '/server/network', query: ['mode' => 'lan', 'interface' => 'eth0', 'manage_firewall' => '1'])->body();
        $call = $this->lastCall('netmode.plan');
        self::assertSame(['lan', 'eth0', true], [$call['mode'], $call['interface'], $call['manage_firewall']]);
        self::assertNull($this->lastCallOrNull('netmode.apply'));
        foreach (['What the change would do', 'refuses every client', 'allow 8443/tcp from 192.168.1.0/24 only', 'Avahi (mDNS) is not installed', 'Afterwards, open the panel at', 'Apply and check', 'other computers will be able to reach'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
    }

    public function testBlockersHideTheApplyButton(): void
    {
        $this->login('admin');
        $this->agent->succeed('netmode.status', $this->netStatus());
        $this->agent->succeed('netmode.plan', $this->plan(['blockers' => ['Port 9000 is in use by php-fpm.']]));
        $page = $this->request('GET', '/server/network', query: ['mode' => 'localhost', 'port' => '9000'])->body();
        self::assertStringContainsString('Port 9000 is in use by php-fpm.', $page);
        self::assertStringNotContainsString('Apply and check', $page);
    }

    public function testSwitchingToLocalhostWarnsWhoIsConnectedThroughTheNetwork(): void
    {
        $this->login('admin');
        $this->agent->succeed('netmode.status', $this->netStatus());
        $this->agent->succeed('netmode.plan', $this->plan(['mode' => 'localhost', 'needs_acknowledgement' => false, 'warnings' => [], 'changes' => ['Nginx listens for the panel on: 127.0.0.1:8443.']]));
        $page = $this->request('GET', '/server/network', query: ['mode' => 'localhost'], headers: ['host' => '192.168.1.10:8443'])->body();
        self::assertStringContainsString('After this change that address stops working', $page);
        self::assertStringNotContainsString('other computers will be able to reach', $page);
        $local = $this->request('GET', '/server/network', query: ['mode' => 'localhost'], headers: ['host' => 'localhost:8443'])->body();
        self::assertStringNotContainsString('After this change that address stops working', $local);
    }

    public function testApplyNeedsConfirmationThenSendsTheWish(): void
    {
        $this->login('admin');
        $this->post('/server/network/apply', ['mode' => 'lan', 'interface' => 'eth0']);
        self::assertNotEmpty($this->flash('error'));
        self::assertNull($this->lastCallOrNull('netmode.apply'));
        $this->agent->succeed('netmode.apply', ['mode' => 'lan', 'verified' => true, 'changed' => true, 'notes' => ['Firewall: 8443/tcp allowed from 192.168.1.0/24 only.'], 'urls' => ['https://192.168.1.10:8443']]);
        $this->post('/server/network/apply', ['mode' => 'lan', 'interface' => 'eth0', 'port' => '8443', 'certificate' => 'local_ca', 'create_ca' => '1', 'manage_firewall' => '1', 'acknowledge_exposure' => '1', 'confirm' => '1']);
        $call = $this->lastCall('netmode.apply');
        self::assertSame(['lan', 'eth0', 8443, 'local_ca', true, true, true], [$call['mode'], $call['interface'], $call['port'], $call['certificate'], $call['create_ca'], $call['manage_firewall'], $call['acknowledge_exposure']]);
        $ok = (string) $this->flash('success');
        self::assertStringContainsString('the result was checked', $ok);
        self::assertStringContainsString('https://192.168.1.10:8443', $ok);
        $db = $this->app->container->get(Connection::class);
        self::assertSame('success', $db->scalar("SELECT result FROM audit_logs WHERE action = 'network.mode'"));
    }

    public function testExposureIsNeverAcknowledgedByDefault(): void
    {
        $this->login('admin');
        $this->agent->succeed('netmode.apply', ['verified' => true, 'notes' => [], 'urls' => []]);
        $this->post('/server/network/apply', ['mode' => 'public', 'confirm' => '1']);
        self::assertFalse($this->lastCall('netmode.apply')['acknowledge_exposure']);
    }

    public function testAFailedChangeIsReportedAndAudited(): void
    {
        $this->login('admin');
        $this->agent->fail('netmode.apply', 409, 'failed', 'The new network mode did not work as expected, so the previous configuration was restored.', 'The panel does not answer on 192.0.2.2: it still accepts connections there');
        $this->post('/server/network/apply', ['mode' => 'localhost', 'confirm' => '1']);
        self::assertStringContainsString('previous configuration was restored', (string) $this->flash('error'));
        self::assertEmpty($this->flash('success'));
        $db = $this->app->container->get(Connection::class);
        self::assertSame('failure', $db->scalar("SELECT result FROM audit_logs WHERE action = 'network.mode'"));
    }

    public function testTheScheduledPassFollowsAChangedAddress(): void
    {
        $svc = $this->app->container->get(NetworkModeService::class);
        $this->agent->succeed('netmode.reconcile', ['changed' => false, 'reason' => 'The panel is not in LAN mode.']);
        self::assertSame([], $svc->run());
        $this->agent->succeed('netmode.reconcile', ['changed' => true, 'from' => '192.168.1.10', 'to' => '192.168.1.77']);
        $lines = $svc->run();
        self::assertCount(1, $lines);
        self::assertStringContainsString('192.168.1.77', $lines[0]);
        // A read-only agent, or a refused change, never fails the pass.
        $this->agent->fail('netmode.reconcile', 403, 'forbidden', 'Write actions are disabled.');
        self::assertSame([], $svc->run());
    }
}
