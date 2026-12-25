<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ContainerRecoverTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('op', 'operator');
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }

    private function container(string $name): int
    {
        $uid = (int) $this->db()->scalar("SELECT id FROM users WHERE username = 'admin'");
        $this->db()->run("INSERT INTO containers (server_id, owner_user_id, runtime, name, image, job_id, status, created_at, updated_at) VALUES (1, ?, 'docker', ?, 'nginx:1.27', 'aaaaaaaaaaaaaaaa', 'ready', ?, ?)", [$uid, $name, gmdate('c'), gmdate('c')]);
        return $this->db()->lastInsertId();
    }

    private function inspect(string $name): void
    {
        $this->agent->succeed('container.inspect', ['name' => $name, 'image' => 'nginx:1.26', 'state' => 'exited', 'running' => false, 'paused' => false, 'ports' => [], 'mounts' => [], 'env_names' => []]);
        $this->agent->succeed('container.logs', ['log' => '']);
    }

    public function testALeftoverIsOfferedAndTheChoiceGoesToTheAgent(): void
    {
        $this->login('admin');
        $id = $this->container('web');
        $this->inspect('web-old');
        $body = $this->request('GET', "/containers/$id")->body();
        self::assertStringContainsString('A replacement of this container was interrupted', $body);
        self::assertStringContainsString("/containers/$id/recover", $body);
        $this->agent->succeed('container.recover', []);
        self::assertSame(303, $this->post("/containers/$id/recover", ['keep' => 'old'])->status());
        $call = $this->lastCall('container.recover');
        self::assertSame('web', $call['name']);
        self::assertSame('old', $call['keep']);
        self::assertStringContainsString('container.recover', (string) json_encode($this->db()->fetchAll('SELECT action FROM audit_logs')));
    }

    public function testNothingIsOfferedWithoutALeftoverAndNothingElseIsAccepted(): void
    {
        $this->login('admin');
        $id = $this->container('web');
        $this->inspect('web');
        self::assertStringNotContainsString('was interrupted', $this->request('GET', "/containers/$id")->body());
        $this->post("/containers/$id/recover", ['keep' => 'old']);
        $this->inspect('web-old');
        $this->post("/containers/$id/recover", ['keep' => 'everything']);
        // A container of its own called web-old is not a leftover.
        $this->container('web-old');
        $this->post("/containers/$id/recover", ['keep' => 'old']);
        self::assertStringNotContainsString('/v1/actions/container.recover', (string) json_encode(array_column($this->agent->requests, 'path'), JSON_UNESCAPED_SLASHES));
    }

    public function testRecoverNeedsThePermission(): void
    {
        $id = $this->container('web');
        $this->login('op');
        self::assertContains($this->post("/containers/$id/recover", ['keep' => 'old'])->status(), [302, 403]);
        self::assertSame([], array_values(array_filter($this->agent->requests, static fn (array $r): bool => str_contains($r['path'], 'container.recover'))));
    }
}
