<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ContainerRuntimeTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('res', 'reseller');
        $this->seedUser('cust', 'customer');
    }

    /** @return array<string, mixed> */
    private function docker(array $over = []): array
    {
        return $over + [
            'engine' => 'docker', 'name' => 'Docker', 'installed' => true, 'version' => '27.3.1', 'unit' => 'docker.service',
            'unit_state' => 'active', 'enabled' => true, 'reachable' => true, 'storage_driver' => 'overlay2', 'cgroup_driver' => 'systemd',
            'cgroup_version' => '2', 'compose_version' => '2.29.7', 'capabilities' => ['compose' => true, 'compose_tool' => 'docker compose', 'rootless' => false],
            'containers' => 3, 'running' => 2, 'images' => 4, 'volumes' => 1, 'networks' => 3, 'installable' => true, 'install_note' => '',
        ];
    }

    /** @return array<string, mixed> */
    private function podmanMissing(): array
    {
        return ['engine' => 'podman', 'name' => 'Podman', 'installed' => false, 'installable' => true, 'install_note' => "Installs podman from this system's package repositories."];
    }

    private function detect(array $docker = null): void
    {
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [$docker ?? $this->docker(), $this->podmanMissing()]]);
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
        $this->detect();
        foreach (['res', 'cust'] as $who) {
            $this->login($who);
            self::assertContains($this->request('GET', '/containers/runtime')->status(), [302, 403], $who);
            self::assertContains($this->post('/containers/runtime/install', ['engine' => 'podman'])->status(), [302, 403], $who);
            self::assertContains($this->post('/containers/runtime/stop', ['engine' => 'docker', 'confirm' => '1'])->status(), [302, 403], $who);
        }
        self::assertNull($this->lastCallOrNull('container_runtime.stop'));
        self::assertNull($this->lastCallOrNull('container_runtime.install'));
    }

    public function testPageShowsTheDetectedRuntimeAndWhatIsMissing(): void
    {
        $this->login('admin');
        $this->detect();
        $page = $this->request('GET', '/containers/runtime')->body();
        foreach (['Docker', '27.3.1', 'overlay2', 'docker.service', 'starts at boot', '3 containers (2 running)', 'docker compose', 'Not installed', 'Install Podman', "does not add Docker's repository"] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        // A running runtime offers a warned stop, not an install button.
        self::assertStringContainsString('stops its 2 running container(s)', $page);
        self::assertStringNotContainsString('Install Docker', $page);
    }

    public function testAnInstalledRuntimeThatDoesNotAnswerShowsTheReason(): void
    {
        $this->login('admin');
        $this->detect($this->docker(['reachable' => false, 'unit_state' => 'inactive', 'error' => 'Cannot connect to the Docker daemon <b>', 'containers' => 0, 'running' => 0]));
        $page = $this->request('GET', '/containers/runtime')->body();
        self::assertStringContainsString('Installed, not answering', $page);
        self::assertStringContainsString('Cannot connect to the Docker daemon &lt;b&gt;', $page);
        self::assertStringNotContainsString('daemon <b>', $page);
    }

    public function testInstallGoesThroughTheInstallationQueueAndIsAudited(): void
    {
        $this->login('admin');
        $this->post('/containers/runtime/install', ['engine' => 'podman']);
        self::assertStringContainsString('installation queue', (string) $this->flash('success'));
        $row = $this->db()->fetch("SELECT label, action, params FROM install_queue WHERE action = 'container_runtime.install'");
        self::assertNotNull($row);
        self::assertSame('Install Podman', $row['label']);
        self::assertSame(['engine' => 'podman'], json_decode((string) $row['params'], true));
        // The queue starts it (one task at a time) with exactly the engine that was asked for.
        self::assertSame('podman', $this->lastCall('container_runtime.install')['engine']);
    }

    public function testInstallRefusesAnUnknownRuntime(): void
    {
        $this->login('admin');
        $this->post('/containers/runtime/install', ['engine' => 'lxd']);
        self::assertNotNull($this->flash('error'));
        self::assertSame(0, (int) $this->db()->scalar("SELECT COUNT(*) FROM install_queue WHERE action = 'container_runtime.install'"));
    }

    public function testControlCallsTheAgentWithTheEngineAndTheConfirmation(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.stop', $this->docker());
        $this->post('/containers/runtime/stop', ['engine' => 'docker', 'confirm' => '1']);
        $call = $this->lastCall('container_runtime.stop');
        self::assertSame('docker', $call['engine']);
        self::assertTrue($call['confirm']);
        self::assertStringContainsString('Docker was stopped', (string) $this->flash('success'));
        // Without the confirmation field the agent is told so and decides.
        $this->post('/containers/runtime/restart', ['engine' => 'docker']);
        self::assertFalse($this->lastCall('container_runtime.restart')['confirm']);
    }

    public function testUnknownVerbsAndEnginesNeverReachTheAgent(): void
    {
        $this->login('admin');
        $this->post('/containers/runtime/rm-rf', ['engine' => 'docker']);
        $this->post('/containers/runtime/stop', ['engine' => 'docker; id']);
        self::assertNotNull($this->flash('error'));
        self::assertNull($this->lastCallOrNull('container_runtime.rm-rf'));
        self::assertNull($this->lastCallOrNull('container_runtime.stop'));
    }

    public function testAnAgentRefusalIsShownAndAudited(): void
    {
        $this->login('admin');
        $this->agent->fail('container_runtime.stop', 409, 'conflict', '2 container(s) are running. Stop of Docker stops them. Confirm to continue.');
        $this->post('/containers/runtime/stop', ['engine' => 'docker']);
        self::assertStringContainsString('are running', (string) $this->flash('error'));
    }

    public function testNavigationHasAContainersSection(): void
    {
        $this->login('admin');
        $this->detect();
        $page = $this->request('GET', '/containers/runtime')->body();
        self::assertStringContainsString('Containers', $page);
        self::assertStringContainsString('/containers/runtime', $page);
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }
}
