<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ContainersTest extends HttpTestCase
{
    private const SECRET = 'hunter2-very-secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('op', 'operator');
        $this->seedUser('res', 'reseller');
        $this->seedUser('cust', 'customer');
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function live(array $over = []): array
    {
        return $over + [
            'engine' => 'docker', 'id' => '0123456789ab', 'name' => 'web1', 'image' => 'nginx:1.27', 'state' => 'running', 'running' => true, 'paused' => false,
            'exit_code' => 0, 'health' => 'healthy', 'created' => '2026-09-01T12:00:00Z', 'started_at' => '2026-09-01T12:00:05Z', 'restart' => 'unless-stopped',
            'restart_count' => 1, 'cpus' => 1.5, 'memory_mb' => 512, 'network' => 'bridge', 'addresses' => ['172.17.0.2'],
            'ports' => [['host_ip' => '127.0.0.1', 'host_port' => 8080, 'container_port' => 80, 'proto' => 'tcp'], ['host_ip' => '0.0.0.0', 'host_port' => 8443, 'container_port' => 443, 'proto' => 'tcp']],
            'mounts' => [['source' => 'data1', 'target' => '/data', 'read_only' => false]], 'env_names' => ['DB_PASSWORD', 'MODE'], 'command' => ['nginx'],
            'workdir' => '', 'user' => '', 'owner' => '1', 'site' => '', 'labels' => [], 'managed' => true,
        ];
    }

    private function row(string $name = 'web1', string $status = 'ready', string $runtime = 'docker'): int
    {
        $uid = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'");
        $this->db()->run("INSERT INTO containers (server_id, owner_user_id, runtime, name, image, job_id, status, created_at, updated_at) VALUES (1, ?, ?, ?, 'nginx:1.27', 'aaaaaaaaaaaaaaaa', ?, ?, ?)", [$uid, $runtime, $name, $status, gmdate('c'), gmdate('c')]);
        return $this->db()->lastInsertId();
    }

    public function testOnlyPeopleWithTheContainersPermissionUseIt(): void
    {
        $id = $this->row();
        $this->agent->succeed('container.list', ['containers' => [$this->live()]]);
        foreach (['op', 'res', 'cust'] as $who) {
            $this->login($who);
            foreach (['/containers', '/containers/create', "/containers/$id"] as $path) {
                self::assertContains($this->request('GET', $path)->status(), [302, 403], "$who $path");
            }
            foreach (['/containers/create', "/containers/$id/stop", "/containers/$id/remove", "/containers/$id/rename"] as $path) {
                self::assertContains($this->post($path, ['name' => 'x', 'image' => 'y'])->status(), [302, 403], "$who $path");
            }
        }
        foreach (['container.create', 'container.stop', 'container.remove', 'container.rename'] as $a) {
            self::assertNull($this->lastCallOrNull($a), $a);
        }
    }

    public function testEmptyListInvitesTheFirstContainer(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/containers')->body();
        self::assertStringContainsString('No containers yet', $page);
        self::assertStringContainsString('Create the first container', $page);
    }

    public function testListShowsLiveStateAndFlagsPortsOnTheRuntimesAnswer(): void
    {
        $this->login('admin');
        $this->row('web1');
        $this->row('gone');
        $this->agent->succeed('container.list', ['containers' => [$this->live()]]);
        $page = $this->request('GET', '/containers')->body();
        foreach (['web1', 'nginx:1.27', 'running', '127.0.0.1:8080', 'not found'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringNotContainsString(self::SECRET, $page);
    }

    public function testARuntimeThatDoesNotAnswerIsShownNotHidden(): void
    {
        $this->login('admin');
        $this->row('web1');
        $this->agent->fail('container.list', 409, 'failed', 'Docker is installed but is not answering. <b>Start</b> it.');
        $page = $this->request('GET', '/containers')->body();
        self::assertStringContainsString('Docker is not answering', $page);
        self::assertStringContainsString('&lt;b&gt;Start&lt;/b&gt;', $page);
        // Rows are kept and not marked missing just because the runtime is down.
        self::assertStringNotContainsString('not found', $page);
    }

    public function testCreateSendsSafeDefaultsKeepsSecretsOutOfTheRecordsAndTracksTheJob(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true, 'version' => '27']]]);
        $this->agent->succeed('container.create', ['job_id' => '0123456789abcdef']);
        $res = $this->post('/containers/create', [
            'runtime' => 'docker', 'name' => 'web1', 'image' => 'nginx:1.27', 'ports' => "8080:80\n5353:53/udp",
            'env_text' => "DB_PASSWORD=" . self::SECRET . "\nMODE=prod", 'mounts' => "data1:/data\ndata:site:/files:ro", 'restart' => 'unless-stopped',
            'command' => 'nginx -g "daemon off;"', 'memory' => '512m', 'cpus' => '1.5',
        ]);
        self::assertContains($res->status(), [302, 303]);
        $call = $this->lastCall('container.create');
        self::assertSame('docker', $call['engine']);
        self::assertSame('web1', $call['name']);
        self::assertFalse($call['allow_public']);
        self::assertSame('127.0.0.1', $call['ports'][0]['host_ip']);
        self::assertSame(['host_ip' => '127.0.0.1', 'host_port' => 5353, 'container_port' => 53, 'proto' => 'udp'], $call['ports'][1]);
        self::assertSame([['name' => 'DB_PASSWORD', 'value' => self::SECRET], ['name' => 'MODE', 'value' => 'prod']], $call['env']);
        self::assertSame(['nginx', '-g', 'daemon off;'], $call['command']);
        self::assertSame([['source' => 'data1', 'target' => '/data', 'read_only' => false], ['source' => 'data:site', 'target' => '/files', 'read_only' => true]], array_map(static fn ($m) => $m, $call['mounts']) ?: []);
        self::assertSame('creating', $this->db()->scalar("SELECT status FROM containers WHERE name = 'web1'"));
        self::assertSame('0123456789abcdef', $this->db()->scalar("SELECT job_id FROM containers WHERE name = 'web1'"));
        // The secret value is nowhere in the panel's database.
        foreach (['containers', 'audit_logs', 'agent_jobs'] as $table) {
            $dump = json_encode($this->db()->fetchAll("SELECT * FROM $table"));
            self::assertStringNotContainsString(self::SECRET, (string) $dump, $table);
        }
        $audit = (string) json_encode($this->db()->fetchAll("SELECT * FROM audit_logs WHERE action = 'container.create'"));
        self::assertStringContainsString('DB_PASSWORD', $audit);
    }

    public function testPublicPortsNeedBothBoxes(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true]]]);
        $this->agent->succeed('container.create', ['job_id' => '0123456789abcdef']);
        $res = $this->post('/containers/create', ['runtime' => 'docker', 'name' => 'web1', 'image' => 'nginx:1.27', 'ports' => '8080:80', 'public' => '1']);
        self::assertSame(422, $res->status());
        self::assertStringContainsString('tick the confirmation', $res->body());
        self::assertNull($this->lastCallOrNull('container.create'));
        $this->post('/containers/create', ['runtime' => 'docker', 'name' => 'web1', 'image' => 'nginx:1.27', 'ports' => '8080:80', 'public' => '1', 'public_confirm' => '1']);
        $call = $this->lastCall('container.create');
        self::assertTrue($call['allow_public']);
        self::assertSame('0.0.0.0', $call['ports'][0]['host_ip']);
        self::assertSame(1, (int) $this->db()->scalar("SELECT public_ports FROM containers WHERE name = 'web1'"));
    }

    public function testBadInputIsExplainedOnTheFormAndNothingReachesTheAgent(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true]]]);
        $base = ['runtime' => 'docker', 'name' => 'web1', 'image' => 'nginx:1.27'];
        $cases = [
            'runtime' => [['runtime' => 'lxd'] + $base, 'Choose Docker or Podman'],
            'empty name' => [['name' => ''] + $base, 'needs a name and an image'],
            'port' => [$base + ['ports' => 'eighty'], 'Port line 1'],
            'env' => [$base + ['env_text' => 'NOEQUALS'], 'Environment line 1'],
            'mounts' => [$base + ['mounts' => 'x'], 'Storage line 1'],
        ];
        foreach ($cases as $why => [$body, $msg]) {
            $res = $this->post('/containers/create', $body);
            self::assertSame(422, $res->status(), $why);
            self::assertStringContainsString($msg, $res->body(), $why);
        }
        self::assertNull($this->lastCallOrNull('container.create'));
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM containers'));
    }

    public function testASecretTypedInTheFormIsNotEchoedBackWhenTheFormIsShownAgain(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true]]]);
        $res = $this->post('/containers/create', ['runtime' => 'docker', 'name' => 'web1', 'image' => 'nginx:1.27', 'ports' => 'bad', 'env_text' => 'TOKEN=' . self::SECRET]);
        self::assertSame(422, $res->status());
        self::assertStringNotContainsString(self::SECRET, $res->body());
    }

    public function testTheAgentsRefusalIsShownOnTheFormAndNoRecordIsKept(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true]]]);
        $this->agent->fail('container.create', 400, 'invalid_params', 'Port 8080 would be reachable from other computers.');
        $res = $this->post('/containers/create', ['runtime' => 'docker', 'name' => 'web1', 'image' => 'nginx:1.27', 'ports' => '8080:80']);
        self::assertSame(422, $res->status());
        self::assertStringContainsString('would be reachable', $res->body());
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM containers'));
    }

    public function testADuplicateNameIsRefusedBeforeTheAgentIsAsked(): void
    {
        $this->login('admin');
        $this->row('web1');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true]]]);
        $res = $this->post('/containers/create', ['runtime' => 'docker', 'name' => 'web1', 'image' => 'nginx:1.27']);
        self::assertSame(422, $res->status());
        self::assertStringContainsString('already exists', $res->body());
        self::assertNull($this->lastCallOrNull('container.create'));
    }

    public function testNoRuntimeMeansAPointerToTheRuntimePage(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'installed' => false, 'reachable' => false]]]);
        $page = $this->request('GET', '/containers/create')->body();
        self::assertStringContainsString('Install or start Docker or Podman', $page);
        self::assertStringNotContainsString('name="image"', $page);
    }

    public function testDetailsShowNamesOfVariablesNeverValuesAndEscapeTheLog(): void
    {
        $this->login('admin');
        $id = $this->row();
        $this->agent->succeed('container.inspect', $this->live());
        $this->agent->succeed('container.logs', ['name' => 'web1', 'tail' => 100, 'log' => "2026-09-01T12:00:00Z <script>alert(1)</script> listening\n"]);
        $page = $this->request('GET', "/containers/$id")->body();
        foreach (['web1', 'nginx:1.27', 'DB_PASSWORD, MODE', '512 MB memory', '127.0.0.1:8080', 'reachable from other computers', 'data1', 'listening', 'Remove container'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page);
        self::assertStringNotContainsString('<script>alert(1)', $page);
        self::assertStringContainsString('Restart', $page);
        self::assertStringNotContainsString('>Start<', $page);
    }

    public function testAStoppedContainerOffersStartAndAPausedOneResume(): void
    {
        $this->login('admin');
        $id = $this->row();
        $this->agent->succeed('container.logs', ['log' => '']);
        $this->agent->succeed('container.inspect', $this->live(['state' => 'exited', 'running' => false]));
        self::assertStringContainsString('>Start<', $this->request('GET', "/containers/$id")->body());
        $this->agent->succeed('container.inspect', $this->live(['state' => 'paused', 'paused' => true]));
        self::assertStringContainsString('>Resume<', $this->request('GET', "/containers/$id")->body());
    }

    public function testControlCallsTheAgentAndIsAudited(): void
    {
        $this->login('admin');
        $id = $this->row();
        foreach (['start' => 'started', 'stop' => 'stopped', 'restart' => 'restarted', 'pause' => 'paused', 'unpause' => 'resumed'] as $verb => $done) {
            $this->agent->succeed('container.' . $verb, $this->live());
            $this->post("/containers/$id/$verb", []);
            $call = $this->lastCall('container.' . $verb);
            self::assertSame(['engine' => 'docker', 'name' => 'web1'], $call, $verb);
            self::assertStringContainsString("web1 was $done", (string) $this->flash('success'), $verb);
        }
        self::assertGreaterThanOrEqual(5, (int) $this->db()->scalar("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'container.%'"));
    }

    public function testUnknownVerbsAndRecordsNeverReachTheAgent(): void
    {
        $this->login('admin');
        $id = $this->row();
        $this->post("/containers/$id/kill", []);
        self::assertNotNull($this->flash('error'));
        self::assertSame(404, $this->post('/containers/9999/stop', [])->status());
        self::assertSame(404, $this->request('GET', '/containers/abc')->status());
        self::assertNull($this->lastCallOrNull('container.kill'));
        self::assertNull($this->lastCallOrNull('container.stop'));
    }

    public function testRemoveKeepsStorageAndNeedsForceForARunningContainer(): void
    {
        $this->login('admin');
        $id = $this->row();
        $this->agent->succeed('container.remove', ['removed' => 'web1']);
        $this->post("/containers/$id/remove", ['force' => '1']);
        self::assertTrue($this->lastCall('container.remove')['force']);
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM containers'));
        self::assertStringContainsString('kept', (string) $this->flash('success'));
    }

    public function testARunningContainerThatTheAgentWillNotRemoveStaysRecorded(): void
    {
        $this->login('admin');
        $id = $this->row();
        $this->agent->fail('container.remove', 409, 'conflict', 'The container is running. Stop it first, or confirm the forced removal.');
        $this->post("/containers/$id/remove", []);
        self::assertFalse($this->lastCall('container.remove')['force']);
        self::assertStringContainsString('is running', (string) $this->flash('error'));
        self::assertSame(1, (int) $this->db()->scalar('SELECT COUNT(*) FROM containers'));
    }

    public function testAFailedCreationShowsItsReasonAndIsRemovedWithoutTouchingTheRuntime(): void
    {
        $this->login('admin');
        $id = $this->row('web2', 'creating');
        $this->agent->succeed('container.list', ['containers' => []]);
        $this->agent->succeed('jobs.get', ['status' => 'failed', 'error' => 'The image could not be found or needs a login.']);
        $this->request('GET', '/containers');
        self::assertSame('failed', $this->db()->scalar("SELECT status FROM containers WHERE name = 'web2'"));
        $this->agent->fail('container.inspect', 404, 'not_found', 'There is no container named web2.');
        $this->agent->fail('container.logs', 404, 'not_found', 'There is no container named web2.');
        self::assertStringContainsString('needs a login', $this->request('GET', "/containers/$id")->body());
        $this->post("/containers/$id/remove", []);
        self::assertNull($this->lastCallOrNull('container.remove'));
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM containers'));
    }

    public function testRenameChecksForClashesAndFollowsTheAgent(): void
    {
        $this->login('admin');
        $id = $this->row('web1');
        $this->row('web2');
        $this->post("/containers/$id/rename", ['new_name' => 'web2']);
        self::assertStringContainsString('already exists', (string) $this->flash('error'));
        self::assertNull($this->lastCallOrNull('container.rename'));
        $this->agent->succeed('container.rename', $this->live(['name' => 'web3']));
        $this->post("/containers/$id/rename", ['new_name' => 'web3']);
        self::assertSame('web3', $this->lastCall('container.rename')['new_name']);
        self::assertSame('web3', $this->db()->scalar('SELECT name FROM containers WHERE id = ' . $id));
    }

    public function testASuccessfulCreationBecomesReadyWhenTheRuntimeShowsIt(): void
    {
        $this->login('admin');
        $this->row('web1', 'creating');
        $this->agent->succeed('container.list', ['containers' => [$this->live()]]);
        $this->request('GET', '/containers');
        self::assertSame('ready', $this->db()->scalar("SELECT status FROM containers WHERE name = 'web1'"));
    }
}
