<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Services\ContainerTemplateCatalog;
use NimVor\Tests\Support\HttpTestCase;

final class ContainerTemplatesTest extends HttpTestCase
{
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

    /** @return array<string, string> */
    private function values(string $slug, array $over = []): array
    {
        $t = ContainerTemplateCatalog::find($slug);
        $out = ['name' => $slug];
        $port = 24100;
        foreach ($t['fields'] as $f) {
            $out['f_' . $f['key']] = match ($f['type']) { 'password' => substr('AbCdEfGhJkLmNpQr23456789AbCdEfGh', 0, (int) ($f['length'] ?? 24)), 'port' => (string) $port++, 'select' => (string) array_key_first($f['options']), default => ($f['default'] !== '' ? $f['default'] : 'db.example.com') };
        }
        return $over + $out;
    }

    public function testOnlyPeopleWithTheContainersPermissionUseIt(): void
    {
        foreach (['op', 'cust'] as $who) {
            $this->login($who);
            self::assertContains($this->request('GET', '/containers/templates')->status(), [302, 403], $who);
            self::assertContains($this->request('GET', '/containers/templates/redis')->status(), [302, 403], $who);
            self::assertContains($this->post('/containers/templates/redis', $this->values('redis'))->status(), [302, 403], $who);
        }
        self::assertNull($this->lastCallOrNull('compose.deploy'));
    }

    public function testTheCatalogListsSearchesAndFiltersWithLogosOnlyWhereThereAreSome(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/containers/templates')->body();
        foreach (['WordPress', 'Nextcloud', 'Vaultwarden', 'Metabase', 'RabbitMQ', 'Docker'] as $w) {
            self::assertStringContainsString($w, $page, $w);
        }
        self::assertStringContainsString('/assets/img/apps/wordpress.png', $page);
        self::assertStringContainsString('bi-activity', $page);
        $found = $this->request('GET', '/containers/templates', query: ['q' => 'grafana'])->body();
        self::assertStringContainsString('Grafana', $found);
        self::assertStringNotContainsString('/containers/templates/wordpress', $found);
        self::assertStringContainsString('/containers/templates/grafana', $found);
        $cat = $this->request('GET', '/containers/templates', query: ['category' => 'database'])->body();
        self::assertStringContainsString('PostgreSQL', $cat);
        self::assertStringNotContainsString('/containers/templates/jellyfin', $cat);
        self::assertStringContainsString('Nothing matches', $this->request('GET', '/containers/templates', query: ['q' => 'zzzz'])->body());
    }

    public function testTheFormGeneratesPasswordsAndAsksTheAgentForFreePorts(): void
    {
        $this->login('admin');
        $this->agent->succeed('container.free_ports', ['ports' => [20000, 20001]]);
        $page = $this->request('GET', '/containers/templates/rabbitmq')->body();
        self::assertSame(2, $this->lastCall('container.free_ports')['count']);
        self::assertStringContainsString('value="20000"', $page);
        self::assertStringContainsString('value="20001"', $page);
        self::assertMatchesRegularExpression('/name="f_MQ_PASSWORD" value="[A-Za-z0-9]{24}"/', $page);
        self::assertStringContainsString('NimVor does not show it again', $page);
        self::assertStringContainsString('127.0.0.1', $page);
        $again = $this->request('GET', '/containers/templates/rabbitmq')->body();
        preg_match('/name="f_MQ_PASSWORD" value="([A-Za-z0-9]{24})"/', $page, $a);
        preg_match('/name="f_MQ_PASSWORD" value="([A-Za-z0-9]{24})"/', $again, $b);
        self::assertNotSame($a[1], $b[1]);
        self::assertSame(404, $this->request('GET', '/containers/templates/nope')->status());
    }

    public function testTheFormStillWorksWhenTheAgentCannotSuggestPorts(): void
    {
        $this->login('admin');
        $this->agent->fail('container.free_ports', 503, 'unavailable', 'down');
        $page = $this->request('GET', '/containers/templates/redis')->body();
        self::assertStringContainsString('name="f_REDIS_PORT" value=""', $page);
    }

    public function testDeployingSendsTheTemplateAsAComposeApplicationAndRecordsIt(): void
    {
        $this->login('admin');
        $this->agent->succeed('compose.deploy', ['job_id' => '0123456789abcdef']);
        $res = $this->post('/containers/templates/postgresql', $this->values('postgresql', ['name' => 'mydb']));
        self::assertContains($res->status(), [302, 303]);
        $c = $this->lastCall('compose.deploy');
        self::assertSame('mydb', $c['name']);
        self::assertSame(ContainerTemplateCatalog::find('postgresql')['compose'], $c['yaml']);
        self::assertSame("DB_PORT=24100\nDB_USER=postgres\nDB_PASSWORD=AbCdEfGhJkLmNpQr23456789\n", $c['env']);
        self::assertFalse($c['allow_public']);
        self::assertSame('deploying', $this->db()->scalar("SELECT status FROM compose_apps WHERE name = 'mydb'"));
        self::assertStringContainsString('does not show them again', (string) $this->flash('success'));
        foreach (['compose_apps', 'audit_logs', 'agent_jobs'] as $t) {
            self::assertStringNotContainsString('AbCdEfGhJkLmNpQr23456789', (string) json_encode($this->db()->fetchAll("SELECT * FROM $t")), $t);
        }
        self::assertStringContainsString('DB_PASSWORD', (string) json_encode($this->db()->fetchAll("SELECT * FROM audit_logs WHERE action = 'compose.deploy'")));
    }

    public function testBadValuesStayOnTheFormAndNothingIsDeployed(): void
    {
        $this->login('admin');
        $this->db()->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, created_at, updated_at) VALUES (1, 1, 'taken', 'aaaaaaaaaaaaaaaa', 'ready', ?, ?)", [gmdate('c'), gmdate('c')]);
        foreach ([
            ['over' => ['name' => 'Bad Name'], 'msg' => 'lower-case letters'],
            ['over' => ['name' => 'taken'], 'msg' => 'already exists'],
            ['over' => ['f_DB_PORT' => '80'], 'msg' => 'from 1024 to 65535'],
            ['over' => ['f_DB_PORT' => ''], 'msg' => 'from 1024 to 65535'],
            ['over' => ['f_DB_PASSWORD' => 'short'], 'msg' => '12 to 64 letters and digits'],
            ['over' => ['f_DB_USER' => 'a b; id'], 'msg' => 'not valid'],
        ] as $c) {
            $res = $this->post('/containers/templates/postgresql', $this->values('postgresql', $c['over']));
            self::assertSame(422, $res->status(), $c['msg']);
            self::assertStringContainsString($c['msg'], $res->body(), $c['msg']);
        }
        self::assertNull($this->lastCallOrNull('compose.deploy'));
        self::assertSame(1, (int) $this->db()->scalar('SELECT COUNT(*) FROM compose_apps'));
    }

    public function testEveryTemplateDeploysWithItsDefaultsAndTheAgentsRefusalIsShown(): void
    {
        $this->login('admin');
        $this->agent->succeed('compose.deploy', ['job_id' => '0123456789abcdef']);
        foreach (array_keys(ContainerTemplateCatalog::all()) as $slug) {
            $res = $this->post('/containers/templates/' . $slug, $this->values($slug));
            self::assertContains($res->status(), [302, 303], $slug);
            self::assertSame($slug, $this->lastCall('compose.deploy')['name']);
        }
        $this->agent->fail('compose.deploy', 409, 'failed', 'Docker Compose is not installed.');
        $res = $this->post('/containers/templates/redis', $this->values('redis', ['name' => 'again']));
        self::assertSame(422, $res->status());
        self::assertStringContainsString('Docker Compose is not installed', $res->body());
        self::assertNull($this->db()->scalar("SELECT id FROM compose_apps WHERE name = 'again'"));
    }
}
