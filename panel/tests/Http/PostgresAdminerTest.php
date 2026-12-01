<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Tests\Support\HttpTestCase;

/** PostgreSQL databases opened in Adminer: who may, which databases, what is asked of the agent, and what the pages say. */
final class PostgresAdminerTest extends HttpTestCase
{
    private Connection $db;
    private const TOKEN = '/dbtools/adminer/nimvor-signon.php?t=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('alice', 'customer');
        $this->seedUser('bob', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        $this->agent->succeed('pg.status', ['installed' => true, 'running' => true, 'managed' => true, 'version' => '16.4', 'port' => 5432]);
        $this->agent->succeed('pg.overview', ['databases' => [], 'roles' => [], 'version' => '16.4', 'max_connections' => 100, 'active_connections' => 1]);
        foreach (['pg.role_create', 'pg.database_create', 'pg.grant_set'] as $a) {
            $this->agent->succeed($a, ['ok' => true]);
        }
        $this->agent->succeed('dbtools.signon', ['path' => self::TOKEN . str_repeat('cd', 16), 'expires_in' => 60]);
        $this->adminer('supported');
    }

    /** What the agent reports about Adminer: missing, installed without the PostgreSQL extension, or ready. */
    private function adminer(string $state): void
    {
        $tools = [['id' => 'phpmyadmin', 'name' => 'phpMyAdmin', 'description' => 'MySQL manager.', 'installed' => true, 'installed_at' => '', 'path' => '/dbtools/phpmyadmin/']];
        $adminer = ['id' => 'adminer', 'name' => 'Adminer', 'description' => 'Database manager in one file.', 'installed' => $state !== 'missing', 'installed_at' => '', 'path' => '/dbtools/adminer/'];
        if ($state === 'supported') {
            $adminer['postgres'] = ['supported' => true, 'php' => '8.3'];
        } elseif ($state === 'no_extension') {
            $adminer['postgres'] = ['supported' => false, 'php' => '8.3', 'hint' => 'Adminer runs in PHP 8.3, which has no PostgreSQL extension. Turn on "PostgreSQL (pgsql, PDO)" for PHP 8.3 in the PHP manager.'];
        }
        $this->agent->succeed('dbtools.status', ['tools' => [$tools[0], $adminer], 'php' => '8.3', 'panel_https' => true]);
    }

    private function createDatabase(string $who, string $name): int
    {
        $this->login($who);
        $this->post('/postgres/databases', ['name' => $name]);
        return (int) $this->db->scalar('SELECT id FROM pg_databases WHERE name = ?', [$who . '_' . $name]);
    }

    public function testTheButtonIsOfferedOnlyWhenAdminerCanOpenPostgreSql(): void
    {
        $id = $this->createDatabase('alice', 'shop');
        $page = $this->request('GET', '/postgres')->body();
        self::assertStringContainsString('action="/postgres/tools/adminer/open"', $page);
        self::assertStringContainsString('name="id" value="' . $id . '"', $page);
        self::assertStringContainsString('target="_blank"', $page);
        self::assertStringContainsString('Open Adminer signed in to alice_shop', $page);
        self::assertStringContainsString('/postgres/browse?db=' . $id, $page, 'the built-in browser stays');

        foreach (['missing', 'no_extension'] as $state) {
            $this->adminer($state);
            self::assertStringNotContainsString('/postgres/tools/adminer/open', $this->request('GET', '/postgres')->body(), $state);
        }
    }

    public function testADatabaseOnARegisteredRemoteServerHasNoAdminerButton(): void
    {
        $this->createDatabase('alice', 'shop');
        $local = (int) $this->db->scalar("SELECT pg_server_id FROM pg_databases WHERE name = 'alice_shop'");
        $now = '2026-01-01 00:00:00';
        $this->db->run("INSERT INTO pg_servers (server_id, name, connection_type, host, port, username, credential_enc, ssl_mode, created_at, updated_at) SELECT server_id, 'far', 'remote', 'db.example.net', 5432, 'x', '', 'require', ?, ? FROM pg_servers WHERE id = ?", [$now, $now, $local]);
        $remote = (int) $this->db->scalar("SELECT id FROM pg_servers WHERE name = 'far'");
        $aliceId = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'alice'");
        $this->db->run("INSERT INTO pg_databases (pg_server_id, owner_id, name, created_at, updated_at) VALUES (?, ?, 'alice_far', ?, ?)", [$remote, $aliceId, $now, $now]);
        $farId = (int) $this->db->scalar("SELECT id FROM pg_databases WHERE name = 'alice_far'");
        $page = $this->request('GET', '/postgres')->body();
        self::assertStringContainsString('name="id" value="' . (int) $this->db->scalar("SELECT id FROM pg_databases WHERE name = 'alice_shop'") . '"', $page);
        self::assertStringNotContainsString('name="id" value="' . $farId . '"><button class="btn btn-sm btn-outline-secondary" title="Open Adminer', $page);
        // And a request for it is refused here as well, whatever the page showed.
        $before = $this->calls('dbtools.signon');
        $this->post('/postgres/tools/adminer/open', ['id' => $farId]);
        self::assertSame($before, $this->calls('dbtools.signon'), 'a remote database never reaches the agent');
        self::assertStringContainsString('registered remote server', (string) $this->flash('error'));
    }

    public function testOneClickSignInSendsTheBrowserToAdminerForThatDatabase(): void
    {
        $id = $this->createDatabase('alice', 'shop');
        $res = $this->post('/postgres/tools/adminer/open', ['id' => $id]);
        $call = $this->lastCall('dbtools.signon');
        self::assertSame(['tool' => 'adminer', 'database' => 'alice_shop', 'engine' => 'postgres'], $call);
        self::assertSame(self::TOKEN . str_repeat('cd', 16), $res->header('Location'));
        $audit = (string) $this->db->scalar("SELECT details FROM audit_logs WHERE action = 'dbtools.signon' ORDER BY id DESC LIMIT 1");
        self::assertStringContainsString('postgres', $audit);
        self::assertStringNotContainsString(str_repeat('cd', 16), $audit, 'the one-time token is not recorded');
    }

    public function testSignInIsRefusedForOtherPeoplesDatabasesAndForTheWrongTool(): void
    {
        $bobs = $this->createDatabase('bob', 'crm');
        $mine = $this->createDatabase('alice', 'shop');
        $before = $this->calls('dbtools.signon');
        $this->post('/postgres/tools/adminer/open', ['id' => $bobs]);
        self::assertStringContainsString('does not exist or you do not have access', (string) $this->flash('error'));
        $this->post('/postgres/tools/adminer/open', ['id' => 99999]);
        $this->post('/postgres/tools/phpmyadmin/open', ['id' => $mine]);
        self::assertStringContainsString('Adminer', (string) $this->flash('error'));
        $this->post('/postgres/tools/evil/open', ['id' => $mine]);
        self::assertSame($before, $this->calls('dbtools.signon'), 'none of these reaches the agent');
        // An administrator may open anyone's database, as in the built-in browser.
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('admin');
        $this->post('/postgres/tools/adminer/open', ['id' => $bobs]);
        self::assertSame('bob_crm', $this->lastCall('dbtools.signon')['database']);
    }

    public function testWhatTheAgentRefusesIsShownInPlainWords(): void
    {
        $id = $this->createDatabase('alice', 'shop');
        $this->agent->fail('dbtools.signon', 409, 'conflict', 'Adminer runs in PHP 8.3, which has no PostgreSQL extension. Turn on "PostgreSQL (pgsql, PDO)" for PHP 8.3 in the PHP manager.');
        $res = $this->post('/postgres/tools/adminer/open', ['id' => $id]);
        self::assertSame('/postgres', $res->header('Location'));
        self::assertStringContainsString('PostgreSQL (pgsql, PDO)', (string) $this->flash('error'));
    }

    public function testAWrongSignInLinkFromTheAgentIsNotFollowed(): void
    {
        $id = $this->createDatabase('alice', 'shop');
        $this->agent->succeed('dbtools.signon', ['path' => 'https://evil.example/x', 'expires_in' => 60]);
        $res = $this->post('/postgres/tools/adminer/open', ['id' => $id]);
        self::assertSame('/postgres', $res->header('Location'));
    }

    public function testTheToolsPageSaysWhetherAdminerCanOpenPostgreSql(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/databases/tools')->body();
        self::assertStringContainsString('id="adminer-postgres"', $page);
        self::assertStringContainsString('available', $page);

        $this->adminer('no_extension');
        $page = $this->request('GET', '/databases/tools')->body();
        self::assertStringContainsString('PHP extension missing', $page);
        self::assertStringContainsString('PostgreSQL (pgsql, PDO)', $page);
        self::assertStringContainsString('href="/php/8.3/modules"', $page, 'a link to the place where the extension is switched on');

        $this->adminer('missing');
        self::assertStringNotContainsString('id="adminer-postgres"', $this->request('GET', '/databases/tools')->body(), 'nothing is said about PostgreSQL before Adminer is installed');
    }

    /** MySQL and MariaDB keep working exactly as before. */
    public function testTheMySqlSignInIsUnchanged(): void
    {
        $server = (int) $this->db->scalar('SELECT id FROM servers ORDER BY id LIMIT 1');
        $cust = (int) $this->db->scalar("SELECT id FROM users WHERE username = 'alice'");
        $this->db->run("INSERT INTO databases (server_id, name, owner_id, created_at) VALUES (?, 'alice_mysql', ?, '2026-01-01')", [$server, $cust]);
        $id = (int) $this->db->scalar("SELECT id FROM databases WHERE name = 'alice_mysql'");
        $this->login('alice');
        $res = $this->post('/databases/' . $id . '/tools/adminer/open');
        self::assertSame(['tool' => 'adminer', 'database' => 'alice_mysql'], $this->lastCall('dbtools.signon'), 'no engine is sent for MySQL');
        self::assertSame(self::TOKEN . str_repeat('cd', 16), $res->header('Location'));
        self::assertMatchesRegularExpression('#action="/databases/\d+/tools/adminer/open"#', $this->request('GET', '/databases')->body());
    }
}
