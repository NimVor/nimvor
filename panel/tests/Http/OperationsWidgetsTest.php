<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** Backup health, system updates, DNS & mail, deployments and WordPress dashboard widgets. */
final class OperationsWidgetsTest extends HttpTestCase
{
    private Connection $conn;
    /** @var array<string, int> */
    private array $site = [];

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $this->conn = $this->app->container->get(Connection::class);
        $users = $this->app->container->get(UserRepository::class);
        $sites = $this->app->container->get(WebsiteService::class);
        foreach (['safe.test', 'stale.test'] as $d) {
            $this->site[$d] = $sites->create(['domain' => $d, 'kind' => 'static'], (array) $users->find($admin));
        }
    }

    /** @return array<string, mixed> */
    private function widget(string $id): array
    {
        $res = $this->request('GET', '/dashboard/widgets/' . $id, [], ['accept' => 'application/json', 'x-requested-with' => 'XMLHttpRequest']);
        self::assertSame(200, $res->status(), $res->body());
        return (array) json_decode($res->body(), true);
    }

    /** The hover card of a Software tile (/dashboard/popover/KEY): its HTML. */
    private function tile(string $key): string
    {
        $res = $this->request('GET', '/dashboard/popover/' . $key, [], ['accept' => 'application/json', 'x-requested-with' => 'XMLHttpRequest']);
        self::assertSame(200, $res->status(), $res->body());
        return (string) ((array) json_decode($res->body(), true))['html'];
    }

    private function backup(string $domain, string $status, int $ageHours, string $error = '', ?int $storage = null): void
    {
        $this->conn->run(
            "INSERT INTO backups (server_id, website_id, kind, domain, backup_id, size, encrypted, storage_id, status, error, created_at) VALUES (1, ?, 'site', ?, ?, 1048576, 1, ?, ?, ?, ?)",
            [$this->site[$domain], $domain, uniqid('b', true), $storage, $status, $error, gmdate('c', time() - $ageHours * 3600)]
        );
    }

    public function testBackupHealthNamesWhatIsNotCoveredAndTheLastFailure(): void
    {
        $this->backup('safe.test', 'completed', 5);
        $this->backup('stale.test', 'completed', 24 * 10);
        $this->backup('stale.test', 'failed', 3, 'disk full');
        $this->login('admin');
        $w = $this->widget('backup_health');
        self::assertSame('ok', $w['state']);
        self::assertStringContainsString('1 / 2', $w['html']);
        self::assertStringContainsString('stale.test', $w['html']);
        self::assertStringContainsString('disk full', $w['html']);
        self::assertStringContainsString('Test restores are not tracked', $w['html']);
    }

    public function testSystemUpdatesAndRestart(): void
    {
        $this->agent->succeed('packages.updates', ['count' => 12, 'security' => 3, 'index_stale' => true, 'index_refreshed' => '2026-11-01T00:00:00Z']);
        $this->agent->succeed('server.settings', ['reboot_required' => true, 'reboot_required_by' => ['linux-image']]);
        $this->login('admin');
        $html = $this->widget('system_updates')['html'];
        foreach (['>12<', '>3<', 'A restart is needed', 'linux-image', 'not refreshed'] as $s) {
            self::assertStringContainsString($s, $html);
        }
    }

    public function testAKernelOnlyRestartCoveredByLivePatchingIsSaidToBeOptional(): void
    {
        $this->agent->succeed('packages.updates', ['count' => 2, 'security' => 2]);
        $this->agent->succeed('server.settings', ['reboot_required' => true, 'reboot_kernel_only' => true, 'reboot_required_by' => ['linux-image-6.8.0-151-generic', 'linux-base']]);
        $this->agent->succeed('server.livepatch', ['covered' => true, 'provider' => 'kernelcare', 'providers' => [['id' => 'kernelcare', 'label' => 'KernelCare (TuxCare)', 'installed' => true, 'active' => true]]]);
        $this->login('admin');
        $html = $this->widget('system_updates')['html'];
        self::assertStringContainsString('applied live by KernelCare (TuxCare); a restart is optional', $html);
        self::assertStringNotContainsString('A restart is needed', $html);
    }

    public function testARestartIsStillNeededWhenLivePatchingDoesNotCoverTheKernelOrSomethingElseAsksForIt(): void
    {
        $this->agent->succeed('packages.updates', ['count' => 2, 'security' => 2]);
        $this->agent->succeed('server.settings', ['reboot_required' => true, 'reboot_kernel_only' => true, 'reboot_required_by' => ['linux-image']]);
        $this->agent->succeed('server.livepatch', ['covered' => false, 'provider' => '', 'providers' => [['id' => 'livepatch', 'label' => 'Canonical Livepatch (Ubuntu)', 'installed' => true, 'active' => false]]]);
        $this->login('admin');
        self::assertStringContainsString('A restart is needed', $this->widget('system_updates')['html'], 'installed but not covering this kernel');
        $this->conn->run('DELETE FROM widget_cache');
        $this->agent->succeed('server.settings', ['reboot_required' => true, 'reboot_kernel_only' => false, 'reboot_required_by' => ['linux-image', 'libc6']]);
        $this->agent->succeed('server.livepatch', ['covered' => true, 'provider' => 'kernelcare', 'providers' => [['id' => 'kernelcare', 'label' => 'KernelCare', 'installed' => true, 'active' => true]]]);
        self::assertStringContainsString('A restart is needed', $this->widget('system_updates')['html'], 'libc6 is not covered by a kernel patch');
    }

    public function testTheAgentsRestartLevelDecidesTheTileAndRequiredShowsWhy(): void
    {
        $this->agent->succeed('packages.updates', ['count' => 1, 'security' => 1]);
        $this->agent->succeed('server.settings', ['reboot_required' => true, 'reboot_kernel_only' => true, 'reboot_required_by' => ['linux-image']]);
        $this->agent->succeed('server.livepatch', ['covered' => false, 'provider' => '', 'providers' => [], 'kernel' => ['reboot' => ['level' => 'required', 'reasons' => [['text' => 'A newer kernel (6.8.0-151-generic) is installed; the server is still running 6.8.0-60-generic.'], ['text' => 'These packages were updated and need a restart: libc6.']]]]]);
        $this->login('admin');
        $html = $this->widget('system_updates')['html'];
        self::assertStringContainsString('A restart is needed', $html);
        self::assertStringContainsString('still running 6.8.0-60-generic', $html);
        self::assertStringNotContainsString('a restart is optional', $html);
        $this->conn->run('DELETE FROM widget_cache');
        $this->agent->succeed('server.livepatch', ['covered' => true, 'provider' => 'livepatch', 'providers' => [['id' => 'livepatch', 'label' => 'Canonical Livepatch (Ubuntu)', 'installed' => true, 'active' => true]], 'kernel' => ['reboot' => ['level' => 'optional', 'reasons' => [['text' => 'x']]]]]);
        $html = $this->widget('system_updates')['html'];
        self::assertStringContainsString('applied live by Canonical Livepatch (Ubuntu); a restart is optional', $html);
    }

    public function testUpdatesThatCannotBeReadAreUnavailableAndAnUnknownRestartIsSaid(): void
    {
        $this->login('admin');
        self::assertSame('unavailable', $this->widget('system_updates')['state']);
        $this->conn->run('DELETE FROM widget_cache');
        $this->agent->succeed('packages.updates', ['count' => 0, 'security' => 0]);
        $html = $this->widget('system_updates')['html'];
        self::assertStringContainsString('could not be read', $html);
    }

    public function testDnsAndMail(): void
    {
        $this->agent->succeed('dns.status', ['backend_label' => 'PowerDNS', 'installed' => true, 'running' => true, 'zones' => [['name' => 'a.test'], ['name' => 'b.test']], 'signed' => ['a.test']]);
        $this->agent->succeed('mail.server_status', ['services' => [['name' => 'Postfix', 'active' => true, 'installed' => true], ['name' => 'Dovecot', 'active' => false, 'installed' => true], ['name' => 'Rspamd', 'active' => false, 'installed' => false]]]);
        $this->agent->succeed('mail.queue', ['total' => 7, 'counts' => ['deferred' => 5, 'active' => 2]]);
        $this->login('admin');
        $dns = $this->tile('dns');
        foreach (['PowerDNS', '2 zones', '1 signed'] as $s) {
            self::assertStringContainsString($s, $dns);
        }
        self::assertStringNotContainsString('Postfix', $dns, 'the DNS card shows the nameserver only');
        $html = $this->tile('mail');
        foreach (['Postfix', 'stopped', '7 messages', '5 deferred'] as $s) {
            self::assertStringContainsString($s, $html);
        }
        self::assertStringNotContainsString('PowerDNS', $html, 'the email card shows mail only');
        self::assertStringNotContainsString('Rspamd', $html, 'a service that is not installed is not listed');
    }

    public function testDeploymentsAreEmptyThenCounted(): void
    {
        $this->login('admin');
        self::assertSame('empty', $this->widget('deployments')['state']);
        $now = gmdate('c');
        $a = $this->site['safe.test'];
        $this->conn->run('DELETE FROM widget_cache');
        $this->conn->run("INSERT INTO deployments (website_id, trigger, status, created_at) VALUES (?, 'manual', 'succeeded', ?)", [$a, $now]);
        $this->conn->run("INSERT INTO deployments (website_id, trigger, status, error, created_at) VALUES (?, 'webhook', 'failed', 'composer failed', ?)", [$a, $now]);
        $w = $this->widget('deployments');
        self::assertSame('ok', $w['state']);
        self::assertStringContainsString('composer failed', $w['html']);
        self::assertStringContainsString('>2<', $w['html']);
    }

    public function testWordPress(): void
    {
        $this->login('admin');
        self::assertSame('empty', $this->widget('wordpress')['state']);
        $this->conn->run('DELETE FROM widget_cache');
        $this->conn->run("INSERT INTO wordpress_installs (server_id, website_id, path, version, latest, plugin_updates, theme_updates, issues, scanned_at) VALUES (1, ?, '/', '6.3', '6.8', 4, 1, 2, ?)", [$this->site['safe.test'], '2026-11-20T10:00:00+00:00']);
        $this->conn->run("INSERT INTO wordpress_installs (server_id, website_id, path, version, latest, plugin_updates, theme_updates, issues, scanned_at) VALUES (1, ?, '/', '6.8', '6.8', 0, 0, 0, ?)", [$this->site['stale.test'], '2026-11-21T10:00:00+00:00']);
        $html = $this->widget('wordpress')['html'];
        foreach (['safe.test', 'runs 6.3, latest is 6.8', '>4<', '2 open issues', '2026-11-20 10:00 UTC'] as $s) {
            self::assertStringContainsString($s, $html);
        }
        self::assertStringNotContainsString('stale.test', $html, 'a current install is not listed as out of date');
    }
}
