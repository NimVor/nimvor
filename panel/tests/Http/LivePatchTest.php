<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Tests\Support\HttpTestCase;

/** Live kernel patching on the Server page: what is shown, who may set it up, and that a token is never kept. */
final class LivePatchTest extends HttpTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('cust', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        $this->agent->succeed('system.info', ['system' => ['hostname' => 'srv1'], 'os' => ['pretty_name' => 'Ubuntu 24.04', 'supported' => true]]);
        $this->agent->succeed('system.metrics', []);
        $this->agent->succeed('discovery.firewall', []);
        $this->agent->succeed('server.timezones', ['UTC']);
        $this->agent->succeed('server.graphical', []);
    }

    /** @param array<string, mixed> $lp */
    private function page(array $settings, array $lp): string
    {
        $this->agent->succeed('server.settings', $settings + ['hostname' => 'srv1', 'timezone' => 'UTC']);
        $this->agent->succeed('server.livepatch', $lp);
        return $this->request('GET', '/server')->body();
    }

    public function testNotInstalledShowsTheHintAndALivepatchSetupForm(): void
    {
        $this->login('admin');
        $body = $this->page(['reboot_required' => true, 'reboot_kernel_only' => true, 'reboot_required_by' => ['linux-image-6.8.0-151-generic']], ['covered' => false, 'provider' => '', 'running_kernel' => '6.8.0-60-generic', 'providers' => [
            ['id' => 'kernelcare', 'label' => 'KernelCare (TuxCare)', 'installed' => false, 'active' => false, 'state' => '', 'set_up_hint' => 'Install KernelCare with TuxCare\'s installer', 'can_set_up' => false],
            ['id' => 'livepatch', 'label' => 'Canonical Livepatch (Ubuntu)', 'installed' => false, 'active' => false, 'state' => '', 'can_set_up' => true, 'set_up_hint' => 'Needs an Ubuntu Pro token'],
        ]]);
        foreach (['Live kernel patching', 'not active', 'Only the kernel asks for it', 'name="provider" value="livepatch"', 'Install and enable', 'Install KernelCare with TuxCare'] as $want) {
            self::assertStringContainsString($want, $body, $want);
        }
        self::assertStringNotContainsString('name="provider" value="kernelcare"', $body, 'KernelCare cannot be set up before it is installed');
        self::assertStringContainsString('type="password" name="token"', $body, 'the token is not shown on screen');
    }

    public function testCoveredKernelMakesTheRestartOptional(): void
    {
        $this->login('admin');
        $body = $this->page(['reboot_required' => true, 'reboot_kernel_only' => true, 'reboot_required_by' => ['linux-image-6.8.0-151-generic', 'linux-base']], ['covered' => true, 'provider' => 'kernelcare', 'running_kernel' => '6.8.0-60-generic', 'providers' => [
            ['id' => 'kernelcare', 'label' => 'KernelCare (TuxCare)', 'installed' => true, 'active' => true, 'state' => 'patch is applied', 'kernel' => '6.8.0-60-generic', 'can_set_up' => true],
        ]]);
        self::assertStringContainsString('KernelCare (TuxCare) is applying its security fixes to the running kernel, so a restart is optional', $body);
        self::assertStringContainsString('covers this kernel', $body);
        self::assertStringContainsString('Update patches now', $body);
        self::assertStringNotContainsString('A restart is required to finish', $body);
    }

    /** @param array<string, mixed> $reboot @param list<array<string, mixed>> $providers @return array<string, mixed> */
    private static function lp(array $reboot, array $providers, bool $covered = false): array
    {
        return ['covered' => $covered, 'provider' => $covered ? 'kernelcare' : '', 'running_kernel' => '6.8.0-60-generic', 'providers' => $providers, 'kernel' => [
            'running' => '6.8.0-60-generic', 'installed' => ['6.8.0-60-generic', '6.8.0-151-generic'], 'newest_installed' => '6.8.0-151-generic', 'updates_known' => true,
            'pending_updates' => [['name' => 'linux-image-generic', 'current' => '6.8.0-60', 'new' => '6.8.0-160', 'security' => true]], 'reboot' => $reboot + ['kernel_behind' => true],
        ]];
    }

    /** @return array<string, mixed> */
    private static function provider(string $code, string $label, bool $active = false): array
    {
        return ['id' => 'kernelcare', 'label' => 'KernelCare (TuxCare)', 'installed' => $code !== 'not_installed', 'active' => $active, 'state' => '', 'kernel' => $active ? '6.8.0-60-generic' : '', 'can_set_up' => true,
            'state_code' => $code, 'state_label' => $label, 'state_explain' => 'What this means.', 'unverified' => ['client_version', 'connection', 'last_check', 'last_patch', 'cves', 'unapplied_updates', 'kernel_support']];
    }

    public function testTheAgentsRestartAssessmentIsShownWithItsReasons(): void
    {
        $this->login('admin');
        $body = $this->page(['reboot_required' => true], self::lp(['level' => 'required', 'reasons' => [['code' => 'kernel_not_running', 'kernel' => true, 'text' => 'A newer kernel (6.8.0-151-generic) is installed; the server is still running 6.8.0-60-generic.'], ['code' => 'package_restart', 'kernel' => false, 'text' => 'These packages were updated and need a restart: libc6.']], 'info' => ['Kernel updates are waiting to be installed (linux-image-generic).']], [self::provider('', 'Installed; status not confirmed by the provider')]));
        foreach (['A restart is required', 'still running 6.8.0-60-generic', 'libc6', 'waiting to be installed', 'NimVor never restarts the server by itself', 'id="kernel-status"', 'Newest installed kernel', '6.8.0-151-generic', 'not running', 'linux-image-generic'] as $want) {
            self::assertStringContainsString($want, $body, $want);
        }
        self::assertStringNotContainsString('A restart is optional', $body);
        self::assertStringContainsString('Installed; status not confirmed by the provider', $body, 'an unconfirmed provider is not shown as active');
    }

    public function testOptionalOnlyWhenTheAgentSaysSoAndConfirmedPatchesAreShown(): void
    {
        $this->login('admin');
        $body = $this->page(['reboot_required' => true], self::lp(['level' => 'optional', 'reasons' => [['code' => 'kernel_not_running', 'kernel' => true, 'text' => 'A newer kernel (6.8.0-151-generic) is installed; the server is still running 6.8.0-60-generic.']], 'info' => ['Live patching applies the security fixes of kernel updates to the running kernel. It does not replace a restart: the new kernel, and any other update that needs one, is only used after one.']], [self::provider('patch_applied', 'Patch applied', true)], true));
        foreach (['A restart is optional', 'does not replace a restart', 'Optional means only the kernel asks for it', 'Patch applied'] as $want) {
            self::assertStringContainsString($want, $body, $want);
        }
    }

    public function testNothingNimVorDoesNotReadIsShownAsAValue(): void
    {
        $this->login('admin');
        $body = $this->page(['reboot_required' => false], self::lp(['level' => 'none', 'reasons' => []], [self::provider('connected_operational', 'Connected and operational')]));
        self::assertStringContainsString('Provider information', $body);
        foreach (['Client version', 'Connection to the provider', 'Last successful check', 'Last applied patch', 'CVEs addressed', 'Security updates not applied or unsupported'] as $label) {
            self::assertStringContainsString($label, $body, $label);
        }
        self::assertGreaterThanOrEqual(6, substr_count($body, 'Not reported by NimVor yet'), 'each field that is not read says so (not "none")');
        self::assertStringContainsString('has not verified how against the vendor', $body);
        self::assertStringNotContainsString('A restart is required', $body, 'level none: no restart alert');
        self::assertStringNotContainsString('A restart is optional', $body);
    }

    public function testAnUnreadableKernelIsSaidNotShownAsBlank(): void
    {
        $this->login('admin');
        $lp = self::lp(['level' => 'none', 'reasons' => []], [self::provider('', 'Installed; status not confirmed by the provider')]);
        $lp['running_kernel'] = '';
        $lp['kernel']['running'] = '';
        $lp['kernel']['newest_installed'] = '';
        $body = $this->page(['reboot_required' => false], $lp);
        self::assertStringContainsString('unknown (not readable)', $body);
        self::assertStringContainsString('none found in /boot', $body);
        self::assertStringNotContainsString('kernel ()', $body);
    }

    public function testAKernelBehindIsShownEvenWhenTheFlagFileIsAbsent(): void
    {
        $this->login('admin');
        $body = $this->page(['reboot_required' => false], self::lp(['level' => 'required', 'reasons' => [['code' => 'kernel_not_running', 'kernel' => true, 'text' => 'A newer kernel (6.8.0-151-generic) is installed; the server is still running 6.8.0-60-generic.']]], [self::provider('', 'Installed; status not confirmed by the provider')]));
        self::assertStringContainsString('A restart is required', $body);
    }

    public function testEnablingSendsTheTokenOnceAndNeverAuditsIt(): void
    {
        $this->login('admin');
        $this->agent->succeed('server.livepatch_enable', ['job_id' => 'abcdefabcdefabcd']);
        $this->post('/server/livepatch', ['provider' => 'livepatch', 'token' => 'abcd1234efgh5678ijkl']);
        $call = $this->lastCall('server.livepatch_enable');
        self::assertSame(['livepatch', 'abcd1234efgh5678ijkl'], [$call['provider'], $call['token']]);
        self::assertSame('abcdefabcdefabcd', $this->flash('job'));
        $audit = (string) $this->db->scalar("SELECT details FROM audit_logs WHERE action = 'server.livepatch_enable'");
        self::assertStringContainsString('livepatch', $audit);
        self::assertStringNotContainsString('abcd1234efgh5678ijkl', $audit, 'the token is not in the audit log');
        foreach (['agent_jobs', 'audit_logs'] as $t) {
            self::assertStringNotContainsString('abcd1234efgh5678ijkl', (string) json_encode($this->db->fetchAll("SELECT * FROM {$t}")), $t . ' never holds the token');
        }
    }

    public function testOnlyAnAdministratorMaySetItUp(): void
    {
        $this->login('cust');
        self::assertContains($this->post('/server/livepatch', ['provider' => 'livepatch', 'token' => 'abcd1234efgh5678'])->status(), [302, 403]);
        self::assertSame(0, $this->calls('server.livepatch_enable'));
        self::assertSame(0, $this->calls('server.livepatch_update'));
        $this->post('/server/livepatch/update', []);
        self::assertSame(0, $this->calls('server.livepatch_update'));
    }
}
