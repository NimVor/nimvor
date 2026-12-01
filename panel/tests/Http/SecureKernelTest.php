<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

/** Secure Kernel: its own page under Server (kernel, restart, live patching), no longer a section of the Server page. */
final class SecureKernelTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('cust', 'customer');
        $this->agent->succeed('system.info', ['system' => ['hostname' => 'srv1'], 'os' => ['pretty_name' => 'Ubuntu 24.04', 'supported' => true]]);
        $this->agent->succeed('system.metrics', []);
        $this->agent->succeed('discovery.firewall', []);
        $this->agent->succeed('server.timezones', ['UTC']);
        $this->agent->succeed('server.graphical', []);
        $this->agent->succeed('server.settings', ['hostname' => 'srv1', 'timezone' => 'UTC', 'reboot_required' => true, 'reboot_required_by' => ['linux-image-6.8.0-151-generic'], 'reboot_kernel_only' => true]);
        $this->agent->succeed('server.livepatch_enable', ['job_id' => 'abcdefabcdefabcd']);
        $this->agent->succeed('server.livepatch_update', ['update' => ['confirmed' => false, 'state_after' => 'patch is not applied']]);
        $this->agent->succeed('server.livepatch', [
            'covered' => false, 'provider' => '', 'running_kernel' => '6.8.0-60-generic',
            'providers' => [['id' => 'livepatch', 'label' => 'Canonical Livepatch (Ubuntu)', 'installed' => true, 'active' => false, 'state' => 'not set up (no token yet)', 'kernel' => '', 'can_set_up' => true,
                'state_code' => '', 'state_label' => 'Installed; status not confirmed by the provider', 'state_explain' => 'x', 'unverified' => ['client_version']]],
            'kernel' => ['running' => '6.8.0-60-generic', 'installed' => ['6.8.0-60-generic', '6.8.0-151-generic'], 'newest_installed' => '6.8.0-151-generic', 'updates_known' => true, 'pending_updates' => [],
                'reboot' => ['level' => 'required', 'kernel_behind' => true, 'reasons' => [['code' => 'kernel_not_running', 'kernel' => true, 'text' => 'A newer kernel (6.8.0-151-generic) is installed; the server is still running 6.8.0-60-generic.']], 'caveats' => []]],
        ]);
    }

    public function testThePageHasItsOwnTabsForKernelAndLivePatching(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/kernel')->body();
        self::assertStringContainsString('Secure Kernel', $page);
        self::assertStringContainsString('data-nim-hash-tabs', $page);
        foreach (['kernel-tab-status' => 'Kernel and restart', 'kernel-tab-livepatch' => 'Live patching'] as $id => $label) {
            self::assertStringContainsString('data-bs-target="#' . $id . '"', $page, $id);
            self::assertStringContainsString('id="' . $id . '" role="tabpanel"', $page, $id);
            self::assertStringContainsString($label, $page, $label);
        }
        self::assertSame(1, preg_match_all('/class="tab-pane fade show active"/', $page), 'one tab is shown on load, the other waits for a click');
        self::assertMatchesRegularExpression('/class="tab-pane fade show active" id="kernel-tab-status"/', $page);
        foreach (['id="restart-status"', 'id="kernel-status"', 'A restart is required', 'A newer kernel (6.8.0-151-generic)', 'id="livepatch"', 'Canonical Livepatch (Ubuntu)', 'id="credential-notes"'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringContainsString('NimVor never restarts the server by itself', $page);
        self::assertStringContainsString('href="/server#settings"', $page, 'a link to where the restart is done');
    }

    public function testTheServerPageNoLongerCarriesTheKernelSection(): void
    {
        $this->login('admin');
        $before = $this->calls('server.livepatch');
        $page = $this->request('GET', '/server')->body();
        self::assertSame($before, $this->calls('server.livepatch'), 'the Server page does not ask for the live patching picture any more');
        foreach (['id="livepatch"', 'id="kernel-status"', 'id="restart-status"', 'id="credential-notes"', 'Live kernel patching'] as $gone) {
            self::assertStringNotContainsString($gone, $page, $gone);
        }
        // What stays: the plain notice, with a way to the new page.
        self::assertStringContainsString('A restart is required to finish installing updates', $page);
        self::assertStringContainsString('href="/server/kernel"', $page);
        self::assertStringContainsString('Secure Kernel', $page);
    }

    public function testTheSidebarListsSecureKernelUnderServer(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/server/swap')->body();
        self::assertMatchesRegularExpression('#href="/server/kernel"[^>]*>.*?Secure Kernel#s', $page);
        // After Swap, among the Server group's pages.
        self::assertGreaterThan((int) strpos($page, 'href="/server/swap"'), (int) strpos($page, 'href="/server/kernel"'));
    }

    public function testOnlyThoseWhoMayViewTheServerOpenIt(): void
    {
        $this->login('cust');
        $res = $this->request('GET', '/server/kernel');
        self::assertContains($res->status(), [302, 403]);
        self::assertStringNotContainsString('Canonical Livepatch', $res->body());
    }

    public function testASilentAgentIsSaidNotHidden(): void
    {
        $this->agent->fail('server.livepatch', 500, 'failed', 'the live patching service did not answer');
        $this->login('admin');
        $page = $this->request('GET', '/server/kernel')->body();
        self::assertStringContainsString('The kernel information is not available', $page);
        self::assertStringNotContainsString('data-nim-hash-tabs', $page);
    }

    public function testTheLivePatchingActionsComeBackToTheNewPage(): void
    {
        $this->login('admin');
        $res = $this->post('/server/livepatch', ['provider' => 'livepatch', 'token' => 'abcd1234efgh5678ijkl']);
        self::assertSame('/server/kernel#kernel-tab-livepatch', $res->header('Location'));
        $res = $this->post('/server/livepatch/update', []);
        self::assertSame('/server/kernel#kernel-tab-livepatch', $res->header('Location'));
    }

    public function testACaveatIsShownOnceAndNoRestartIsNotCalledCertainWhenItCannotBeSure(): void
    {
        $lp = fn (array $caveats) => ['covered' => false, 'provider' => '', 'running_kernel' => '6.8.0-60-generic', 'providers' => [], 'kernel' => [
            'running' => '6.8.0-60-generic', 'installed' => ['6.8.0-60-generic'], 'newest_installed' => '6.8.0-60-generic', 'updates_known' => true, 'pending_updates' => [],
            'reboot' => ['level' => 'none', 'kernel_behind' => false, 'reasons' => [], 'caveats' => $caveats]]];
        $this->login('admin');
        $this->agent->succeed('server.livepatch', $lp([]));
        $page = $this->request('GET', '/server/kernel')->body();
        self::assertStringContainsString('No restart is needed.', $page);
        self::assertStringContainsString('alert alert-success', $page);

        $caveat = 'needs-restarting is not installed (it comes with dnf-utils / yum-utils), so restarts needed for reasons other than the kernel cannot be detected on this server.';
        $this->agent->succeed('server.livepatch', $lp([$caveat]));
        $page = $this->request('GET', '/server/kernel')->body();
        self::assertSame(1, substr_count($page, 'dnf-utils'), 'the caveat is said once');
        self::assertStringContainsString('cannot report every reason', $page);
        self::assertStringNotContainsString('No restart is needed.', $page, 'not called certain when it cannot be');
        self::assertStringContainsString('alert alert-secondary', $page);
    }
}
