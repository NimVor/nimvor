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
        return $this->request('GET', '/server/kernel')->body();
    }

    public function testAMissingClientShowsInstructionsAndALinkNeverAnInstallButton(): void
    {
        $this->login('admin');
        $body = $this->page(['reboot_required' => true, 'reboot_kernel_only' => true, 'reboot_required_by' => ['linux-image-6.8.0-151-generic']], ['covered' => false, 'provider' => '', 'running_kernel' => '6.8.0-60-generic', 'providers' => [
            ['id' => 'kernelcare', 'label' => 'KernelCare (TuxCare)', 'installed' => false, 'active' => false, 'state' => '', 'set_up_hint' => 'KernelCare is not installed. NimVor does not install or remove it: follow TuxCare\'s official instructions.', 'docs_url' => 'https://docs.tuxcare.com/', 'can_set_up' => false],
            ['id' => 'livepatch', 'label' => 'Canonical Livepatch (Ubuntu)', 'installed' => false, 'active' => false, 'state' => '', 'can_set_up' => false, 'docs_url' => 'https://ubuntu.com/security/livepatch', 'set_up_hint' => 'The Canonical Livepatch client is not installed. NimVor does not install or remove it: follow Canonical\'s official instructions.'],
        ]]);
        foreach (['Live kernel patching', 'not active', 'Only the kernel asks for it', 'NimVor does not install or remove it', 'data-lp-install-help="livepatch"', 'data-lp-install-help="kernelcare"', 'href="https://ubuntu.com/security/livepatch"', 'href="https://docs.tuxcare.com/"', 'Official documentation'] as $want) {
            self::assertStringContainsString($want, $body, $want);
        }
        self::assertStringNotContainsString('name="provider" value="kernelcare"', $body, 'no form before the client is installed');
        self::assertStringNotContainsString('name="provider" value="livepatch"', $body, 'no form before the client is installed');
        self::assertStringNotContainsString('Install and enable', $body);
        self::assertStringNotContainsString('type="password" name="token"', $body);
    }

    public function testAnInstalledClientShowsTheTokenFormWithEnable(): void
    {
        $this->login('admin');
        $body = $this->page(['reboot_required' => false], ['covered' => false, 'provider' => '', 'running_kernel' => '6.8.0-60-generic', 'providers' => [
            ['id' => 'livepatch', 'label' => 'Canonical Livepatch (Ubuntu)', 'installed' => true, 'active' => false, 'state' => 'not set up (no token yet)', 'can_set_up' => true],
        ]]);
        self::assertStringContainsString('name="provider" value="livepatch"', $body);
        self::assertStringContainsString('type="password" name="token"', $body, 'the token is not shown on screen');
        self::assertStringContainsString('>Enable<', $body);
        self::assertStringNotContainsString('Install and enable', $body);
        self::assertStringNotContainsString('data-lp-install-help', $body);
    }

    public function testADocsLinkIsOnlyRenderedForHttps(): void
    {
        $this->login('admin');
        $body = $this->page(['reboot_required' => false], ['covered' => false, 'provider' => '', 'running_kernel' => '', 'providers' => [
            ['id' => 'kpatch', 'label' => 'kpatch', 'installed' => false, 'active' => false, 'state' => '', 'can_set_up' => false, 'set_up_hint' => 'kpatch is not installed.', 'docs_url' => 'javascript:alert(1)'],
        ]]);
        self::assertStringContainsString('kpatch is not installed.', $body);
        self::assertStringNotContainsString('javascript:', $body);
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
        self::assertStringContainsString('no bootable kernel found', $body);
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

    public function testCaveatsAndInventoryNotesAreShownNotHidden(): void
    {
        $this->login('admin');
        $caveat = 'update-notifier-common is not installed, so this server never writes /run/reboot-required and restarts needed for reasons other than the kernel cannot be detected.';
        $lp = self::lp(['level' => 'required', 'reasons' => [['code' => 'kernel_not_running', 'kernel' => true, 'text' => 'A newer kernel (6.8.0-151-generic) is installed; the server is still running 6.8.0-60-generic.'], ['code' => 'other_causes_unknown', 'kernel' => false, 'text' => 'Restarts needed for reasons other than the kernel cannot be detected on this server, so the kernel cannot be assumed to be the only reason.']], 'caveats' => [$caveat]], [self::provider('patch_applied', 'Patch applied', true)], true);
        $lp['kernel']['inventory'] = ['source' => 'boot_only', 'confirmed' => false, 'notes' => ['The package database could not confirm any kernel, so the kernel files in /boot are shown unconfirmed: one of them may be a leftover of a removed kernel.']];
        $body = $this->page(['reboot_required' => false], $lp);
        self::assertStringContainsString('A restart is required', $body);
        self::assertStringNotContainsString('A restart is optional', $body);
        self::assertStringContainsString('cannot be assumed to be the only reason', $body);
        self::assertStringContainsString($caveat, $body);
        self::assertStringContainsString('unconfirmed', $body);
        self::assertStringContainsString('id="kernel-notes"', $body);
        self::assertStringContainsString('may be a leftover of a removed kernel', $body);
    }

    public function testACaveatIsShownEvenWhenNothingIsFlagged(): void
    {
        $this->login('admin');
        $lp = self::lp(['level' => 'none', 'reasons' => [], 'caveats' => ['needs-restarting is not installed (it comes with dnf-utils / yum-utils), so restarts needed for reasons other than the kernel cannot be detected on this server.']], [self::provider('', 'Installed; status not confirmed by the provider')]);
        $lp['kernel']['reboot']['kernel_behind'] = false;
        $body = $this->page(['reboot_required' => false], $lp);
        self::assertStringContainsString('dnf-utils', $body);
    }

    public function testCredentialHandlingIsDescribedWithoutOverclaiming(): void
    {
        $this->login('admin');
        $prov = self::provider('', 'Installed; status not confirmed by the provider') + ['credential' => ['method' => 'argument', 'verified' => false, 'detail' => 'The key is passed to the client as a command argument. Whether the client can read it from standard input or a file was not verified.']];
        $lp = self::lp(['level' => 'none', 'reasons' => []], [$prov]);
        $lp['credentials'] = ['process_list_hidden' => false, 'notes' => ['Root can always read a running command and the service manager\'s record of it; NimVor does not claim a credential is protected from root-level inspection.']];
        $body = $this->page(['reboot_required' => false], $lp);
        self::assertStringContainsString('id="credential-notes"', $body);
        self::assertStringContainsString('was not verified', $body);
        self::assertStringContainsString('does not claim a credential is protected from root-level inspection', $body);
        self::assertStringContainsString('process list is not hidden', $body);
        self::assertStringNotContainsString('never stored or logged', $body);
        $lp['credentials']['process_list_hidden'] = null;
        self::assertStringContainsString('could not be read', $this->page(['reboot_required' => false], $lp));
        $lp['credentials']['process_list_hidden'] = true;
        self::assertStringNotContainsString('process list is not hidden', $this->page(['reboot_required' => false], $lp));
    }

    public function testTheUpdateButtonNeedsAnInstalledRegisteredKernelCare(): void
    {
        $this->login('admin');
        $kc = static fn (array $over): array => $over + ['id' => 'kernelcare', 'label' => 'KernelCare (TuxCare)', 'installed' => true, 'active' => false, 'state' => 'x', 'kernel' => '', 'can_set_up' => true];
        $page = fn (array $p): string => $this->page(['reboot_required' => false], ['covered' => false, 'provider' => '', 'running_kernel' => '6.8.0-60-generic', 'providers' => [$p]]);
        self::assertStringContainsString('Update patches now', $page($kc(['can_update' => true])), 'registered, even with no patch applied yet');
        self::assertStringNotContainsString('Update patches now', $page($kc(['can_update' => false, 'active' => true])), 'the agent says it cannot update');
        self::assertStringNotContainsString('Update patches now', $page($kc(['installed' => false, 'can_update' => false, 'set_up_hint' => 'KernelCare is not installed. NimVor does not install or remove it.', 'docs_url' => 'https://docs.tuxcare.com/'])));
    }

    public function testTheUpdateMessageClaimsOnlyWhatKernelCareConfirms(): void
    {
        $this->login('admin');
        $this->agent->succeed('server.livepatch_update', ['update' => ['command_succeeded' => true, 'confirmed' => true, 'state_after' => 'patch is applied', 'output' => 'Done']]);
        $this->post('/server/livepatch/update', []);
        self::assertStringContainsString('reports: patch is applied', (string) $this->flash('success'));
        $this->agent->succeed('server.livepatch_update', ['update' => ['command_succeeded' => true, 'confirmed' => false, 'state_after' => 'patch is not applied', 'output' => 'Nothing to do']]);
        $this->post('/server/livepatch/update', []);
        $msg = (string) $this->flash('success');
        self::assertStringContainsString('does not confirm', $msg);
        self::assertStringContainsString('Nothing is assumed to be applied', $msg);
        self::assertStringNotContainsString('patches updated', $msg);
        $audit = (string) $this->db->scalar("SELECT details FROM audit_logs WHERE action = 'server.livepatch_update' ORDER BY id DESC LIMIT 1");
        self::assertStringContainsString('false', $audit);
        self::assertStringNotContainsString('Nothing to do', $audit, 'the client output is not audited');
    }
}
