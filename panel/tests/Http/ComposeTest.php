<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ComposeTest extends HttpTestCase
{
    private const SECRET = 'hunter2-compose-secret';
    private const YAML = "services:\n  web:\n    image: nginx:1.27\n    ports:\n      - \"127.0.0.1:8080:80\"\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('op', 'operator');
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

    private function row(string $name = 'shop', string $status = 'ready', int $deployed = 1): int
    {
        $uid = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'");
        $this->db()->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, deployed, created_at, updated_at) VALUES (1, ?, ?, 'aaaaaaaaaaaaaaaa', ?, ?, ?, ?)", [$uid, $name, $status, $deployed, gmdate('c'), gmdate('c')]);
        return $this->db()->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function info(): array
    {
        return ['name' => 'shop', 'yaml' => self::YAML, 'env_names' => ['DB_PASSWORD'], 'running' => 1, 'total' => 1, 'owner' => '1',
            'services' => [['name' => 'web', 'state' => 'running', 'health' => '', 'exit_code' => 0, 'image' => 'nginx:1.27', 'ports' => ['127.0.0.1:8080 → 80/tcp']]]];
    }

    public function testOnlyPeopleWithTheContainersPermissionUseIt(): void
    {
        $id = $this->row();
        foreach (['op', 'cust'] as $who) {
            $this->login($who);
            foreach (['/containers/compose', '/containers/compose/new', "/containers/compose/$id"] as $p) {
                self::assertContains($this->request('GET', $p)->status(), [302, 403], "$who $p");
            }
            foreach (['/containers/compose/new', '/containers/compose/check', "/containers/compose/$id/deploy", "/containers/compose/$id/remove", "/containers/compose/$id/stop", "/containers/compose/$id/check"] as $p) {
                self::assertContains($this->post($p, ['name' => 'x', 'yaml' => self::YAML])->status(), [302, 403], "$who $p");
            }
        }
        foreach (['compose.deploy', 'compose.remove', 'compose.stop', 'compose.validate'] as $a) {
            self::assertNull($this->lastCallOrNull($a), $a);
        }
    }

    public function testEmptyListAndListWithLiveState(): void
    {
        $this->login('admin');
        // The list is the Containers dashboard now; the old address leads there.
        self::assertSame('/containers', $this->request('GET', '/containers/compose')->header('Location'));
        self::assertStringContainsString('No applications yet', $this->request('GET', '/containers')->body());
        $this->row('shop');
        $this->agent->succeed('compose.list', ['applications' => [$this->info()]]);
        $page = $this->request('GET', '/containers')->body();
        foreach (['shop', '1/1 running'] as $w) {
            self::assertStringContainsString($w, $page, $w);
        }
    }

    public function testCheckShowsTheResultAndDeploysNothing(): void
    {
        $this->login('admin');
        $this->agent->succeed('compose.validate', ['errors' => ['Service web: privileged containers are not allowed.'], 'warnings' => ['Service web uses an image without a fixed version.'], 'services' => [], 'ports' => []]);
        $res = $this->post('/containers/compose/check', ['name' => 'shop', 'yaml' => self::YAML, 'env' => 'A=' . self::SECRET]);
        self::assertSame(200, $res->status());
        foreach (['It cannot be deployed', 'privileged containers are not allowed', 'without a fixed version'] as $w) {
            self::assertStringContainsString($w, $res->body(), $w);
        }
        self::assertNull($this->lastCallOrNull('compose.deploy'));
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM compose_apps'));
        self::assertSame('shop', $this->lastCall('compose.validate')['name']);
        $this->agent->succeed('compose.validate', ['errors' => [], 'warnings' => [], 'services' => ['web'], 'ports' => ['web: 127.0.0.1:8080 → 80']]);
        $ok = $this->post('/containers/compose/check', ['name' => 'shop', 'yaml' => self::YAML])->body();
        self::assertStringContainsString('valid and safe to deploy', $ok);
        self::assertStringContainsString('127.0.0.1:8080 → 80', $ok);
    }

    public function testDeployCreatesTheRecordTracksTheJobAndKeepsSecretsOutOfTheRecords(): void
    {
        $this->login('admin');
        $this->agent->succeed('compose.deploy', ['job_id' => '0123456789abcdef']);
        $res = $this->post('/containers/compose/new', ['name' => 'shop', 'yaml' => self::YAML, 'env' => "DB_PASSWORD=" . self::SECRET . "\nMODE=prod"]);
        self::assertContains($res->status(), [302, 303]);
        $c = $this->lastCall('compose.deploy');
        self::assertSame('shop', $c['name']);
        self::assertFalse($c['allow_public']);
        self::assertSame("DB_PASSWORD=" . self::SECRET . "\nMODE=prod", $c['env']);
        self::assertSame('deploying', $this->db()->scalar("SELECT status FROM compose_apps WHERE name = 'shop'"));
        foreach (['compose_apps', 'audit_logs', 'agent_jobs'] as $t) {
            self::assertStringNotContainsString(self::SECRET, (string) json_encode($this->db()->fetchAll("SELECT * FROM $t")), $t);
        }
        self::assertStringContainsString('DB_PASSWORD', (string) json_encode($this->db()->fetchAll("SELECT * FROM audit_logs WHERE action = 'compose.deploy'")));
    }

    public function testRefusalsStayOnTheFormWithoutARecord(): void
    {
        $this->login('admin');
        $this->row('shop');
        $res = $this->post('/containers/compose/new', ['name' => 'shop', 'yaml' => self::YAML]);
        self::assertSame(422, $res->status());
        self::assertStringContainsString('already exists', $res->body());
        $res = $this->post('/containers/compose/new', ['name' => 'blog', 'yaml' => self::YAML, 'public' => '1']);
        self::assertSame(422, $res->status());
        self::assertStringContainsString('tick the confirmation', $res->body());
        $this->agent->fail('compose.deploy', 400, 'invalid_params', 'The application name may use lower-case letters, digits, dashes and underscores (40 characters at most).');
        $res = $this->post('/containers/compose/new', ['name' => 'Bad Name', 'yaml' => self::YAML]);
        self::assertSame(422, $res->status());
        self::assertStringContainsString('lower-case letters', $res->body());
        self::assertSame(1, (int) $this->db()->scalar('SELECT COUNT(*) FROM compose_apps'));
    }

    public function testPublicPortsNeedBothBoxes(): void
    {
        $this->login('admin');
        $this->agent->succeed('compose.deploy', ['job_id' => '0123456789abcdef']);
        $this->post('/containers/compose/new', ['name' => 'blog', 'yaml' => self::YAML, 'public' => '1', 'public_confirm' => '1']);
        self::assertTrue($this->lastCall('compose.deploy')['allow_public']);
        self::assertSame(1, (int) $this->db()->scalar("SELECT public_ports FROM compose_apps WHERE name = 'blog'"));
    }

    public function testTheShowPageListsServicesNamesOfVariablesWithTheKeepMarkerAndEscapes(): void
    {
        $this->login('admin');
        $id = $this->row();
        $this->agent->succeed('compose.status', $this->info());
        $this->agent->succeed('compose.logs', ['log' => "web-1 | <script>x</script> up\n"]);
        $page = $this->request('GET', "/containers/compose/$id")->body();
        foreach (['web', 'nginx:1.27', '127.0.0.1:8080 → 80/tcp', 'DB_PASSWORD=*****', 'Update images', 'Remove application', 'data-bs-target="#remove-app"', 'id="remove-app"', 'Edit and deploy'] as $w) {
            self::assertStringContainsString($w, $page, $w);
        }
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $page);
        self::assertStringNotContainsString('<script>x', $page);
    }

    public function testRedeployKeepsApprovedPublicPortsAndShowsTheJobOutcome(): void
    {
        $this->login('admin');
        $id = $this->row();
        $this->db()->run('UPDATE compose_apps SET public_ports = 1 WHERE id = ?', [$id]);
        $this->agent->succeed('compose.deploy', ['job_id' => 'fedcba9876543210']);
        $this->post("/containers/compose/$id/deploy", ['yaml' => self::YAML, 'env' => 'DB_PASSWORD=*****']);
        $c = $this->lastCall('compose.deploy');
        self::assertTrue($c['allow_public']);
        self::assertSame('DB_PASSWORD=*****', $c['env']);
        self::assertSame('deploying', $this->db()->scalar("SELECT status FROM compose_apps WHERE id = $id"));
        // The job failed: an application that ran before is still ready, with the reason; a first deployment is failed.
        $this->agent->succeed('jobs.get', ['status' => 'failed', 'error' => 'The update was not applied and the previous version is running again.']);
        $this->agent->succeed('compose.status', $this->info());
        $this->agent->succeed('compose.logs', ['log' => '']);
        $page = $this->request('GET', "/containers/compose/$id")->body();
        self::assertStringContainsString('The last update was not applied', $page);
        self::assertSame('ready', $this->db()->scalar("SELECT status FROM compose_apps WHERE id = $id"));
        $first = $this->row('fresh', 'deploying', 0);
        $this->agent->fail('compose.status', 404, 'not_found', 'There is no application named fresh.');
        $this->agent->fail('compose.logs', 404, 'not_found', 'There is no application named fresh.');
        self::assertStringContainsString('first deployment failed', $this->request('GET', "/containers/compose/$first")->body());
        self::assertSame('failed', $this->db()->scalar("SELECT status FROM compose_apps WHERE id = $first"));
    }

    public function testControlCallsTheAgentAndUnknownVerbsDoNot(): void
    {
        $this->login('admin');
        $id = $this->row();
        foreach (['start', 'stop', 'restart', 'update'] as $verb) {
            $this->agent->succeed('compose.' . $verb, ['job_id' => '0123456789abcdef']);
            $this->post("/containers/compose/$id/$verb", []);
            self::assertSame(['name' => 'shop'], $this->lastCall('compose.' . $verb), $verb);
        }
        $this->post("/containers/compose/$id/explode", []);
        self::assertNotNull($this->flash('error'));
        self::assertSame(404, $this->post('/containers/compose/9999/stop', [])->status());
        self::assertSame(404, $this->request('GET', '/containers/compose/abc')->status());
    }

    public function testRemoveKeepsVolumesUnlessTheNameIsTyped(): void
    {
        $this->login('admin');
        $id = $this->row();
        $this->agent->succeed('compose.remove', ['job_id' => '0123456789abcdef']);
        $this->post("/containers/compose/$id/remove", ['volumes' => '1', 'confirm_name' => 'oops']);
        self::assertStringContainsString('type its name', (string) $this->flash('error'));
        self::assertNull($this->lastCallOrNull('compose.remove'));
        self::assertSame(1, (int) $this->db()->scalar('SELECT COUNT(*) FROM compose_apps'));
        $this->post("/containers/compose/$id/remove", []);
        self::assertFalse($this->lastCall('compose.remove')['volumes']);
        self::assertStringContainsString('volumes are kept', (string) $this->flash('success'));
        $id2 = $this->row('other');
        $this->post("/containers/compose/$id2/remove", ['volumes' => '1', 'confirm_name' => 'other']);
        self::assertTrue($this->lastCall('compose.remove')['volumes']);
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM compose_apps'));
    }

    public function testCheckingAnEditedFileOfAnExistingApplication(): void
    {
        $this->login('admin');
        $id = $this->row();
        $this->agent->succeed('compose.status', $this->info());
        $this->agent->succeed('compose.validate', ['errors' => ['Service web: "cap_add" is not supported.'], 'warnings' => [], 'services' => [], 'ports' => []]);
        $res = $this->post("/containers/compose/$id/check", ['yaml' => "services:\n  web:\n    cap_add: [ALL]\n", 'env' => 'DB_PASSWORD=*****']);
        self::assertStringContainsString('cap_add', $res->body());
        self::assertStringContainsString('cap_add: [ALL]', $res->body());
        self::assertSame('shop', $this->lastCall('compose.validate')['name']);
        self::assertNull($this->lastCallOrNull('compose.deploy'));
    }
}
