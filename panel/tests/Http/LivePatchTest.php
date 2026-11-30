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
            self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM {$t} WHERE CAST(" . ($t === 'agent_jobs' ? 'label' : 'details') . " AS TEXT) LIKE '%abcd1234efgh5678ijkl%'"), $t);
        }
    }

    public function testOnlyAnAdministratorMaySetItUp(): void
    {
        $this->login('cust');
        self::assertContains($this->post('/server/livepatch', ['provider' => 'livepatch', 'token' => 'abcd1234efgh5678'])->status(), [302, 403]);
        self::assertSame([], $this->calls('server.livepatch_enable'));
        self::assertSame([], $this->calls('server.livepatch_update'));
        $this->post('/server/livepatch/update', []);
        self::assertSame([], $this->calls('server.livepatch_update'));
    }
}
