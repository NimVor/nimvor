<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

/**
 * The agent leaves out every JSON field that is empty (Go's `omitempty`), so a page that reads such a field as if it
 * were always there works with a test fixture and fails on a real server (the Network access page did, in 2.52.1:
 * "Undefined array key process" on the panel's own Nginx socket).
 *
 * For each page that shows agent output, this takes the usual fixture of that page's own test, removes the fields the
 * agent can omit, all at once and one at a time, and requires the page to still show without a PHP notice or warning.
 *
 * Which fields can be omitted is read from the agent's Go sources: a field is removed from a block of data only when a
 * Go struct that could hold that whole block declares the field with `omitempty`. So a name two structs share (one
 * omits it, the other always sets it) is removed only where it can really be missing, and a new `omitempty` field is
 * covered without editing this test.
 *
 * Limit: a result the agent builds as a map and fills conditionally (its top level, for example) has no struct, so it
 * is covered only by its page's own tests.
 */
final class SparseAgentOutputTest extends HttpTestCase
{
    private const PACKAGES = ['netmode', 'localdns', 'mailcatch', 'recovery', 'localca', 'containers'];
    private const ID = '20260901T120000-00001a1b2c3d';

    /** @var list<array<string, bool>>|null every Go struct of the packages: JSON field => may be omitted */
    private static ?array $structs = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
    }

    /** @return list<array<string, bool>> */
    private static function structs(): array
    {
        if (self::$structs !== null) {
            return self::$structs;
        }
        $out = [];
        foreach (self::PACKAGES as $pkg) {
            foreach (glob(dirname(__DIR__, 3) . '/agent/internal/' . $pkg . '/*.go') ?: [] as $file) {
                if (str_ends_with($file, '_test.go')) {
                    continue;
                }
                preg_match_all('/type\s+\w+\s+struct\s*\{(.*?)\n\}/s', (string) file_get_contents($file), $blocks);
                foreach ($blocks[1] as $body) {
                    preg_match_all('/json:"([a-z_0-9]+)(,omitempty)?"/', $body, $f, PREG_SET_ORDER);
                    $fields = [];
                    foreach ($f as $m) {
                        $fields[$m[1]] = ($m[2] ?? '') !== '';
                    }
                    if ($fields !== []) {
                        $out[] = $fields;
                    }
                }
            }
        }
        return self::$structs = $out;
    }

    /** @return list<string> every field some struct may omit */
    private static function omittable(): array
    {
        $names = [];
        foreach (self::structs() as $fields) {
            foreach ($fields as $name => $omit) {
                if ($omit) {
                    $names[$name] = true;
                }
            }
        }
        return array_keys($names);
    }

    /** May $key be missing from this block of data, i.e. does a Go struct that can hold the whole block omit it? */
    private static function canBeMissing(array $block, string $key): bool
    {
        if ($block === [] || array_is_list($block)) {
            return false;
        }
        foreach (self::structs() as $fields) {
            if (($fields[$key] ?? false) === true && array_diff(array_keys($block), array_keys($fields)) === []) {
                return true;
            }
        }
        return false;
    }

    /**
     * The data without the fields the agent may omit.
     *
     * @param array<mixed> $data
     * @param string|null $only remove just this field (null: every omittable field)
     * @return array<mixed>
     */
    private static function sparse(array $data, ?string $only = null): array
    {
        $drop = [];
        foreach ($only === null ? self::omittable() : [$only] as $key) {
            if (self::canBeMissing($data, $key)) {
                $drop[$key] = true;
            }
        }
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && isset($drop[$k])) {
                continue;
            }
            $out[$k] = is_array($v) ? self::sparse($v, $only) : $v;
        }
        return $out;
    }

    /**
     * The omittable fields that are present, where they may be missing, in this data.
     *
     * @param array<mixed> $data
     * @return list<string>
     */
    private static function present(array $data): array
    {
        $found = [];
        $walk = static function (array $block) use (&$walk, &$found): void {
            foreach (self::omittable() as $key) {
                if (array_key_exists($key, $block) && self::canBeMissing($block, $key)) {
                    $found[$key] = true;
                }
            }
            foreach ($block as $v) {
                if (is_array($v)) {
                    $walk($v);
                }
            }
        };
        $walk($data);
        return array_keys($found);
    }

    /** The usual fixture of another page test, taken from it so the two cannot drift apart. */
    private static function fixture(string $class, string $method, mixed ...$args): array
    {
        $test = new $class('fixture');
        $m = new \ReflectionMethod($test, $method);
        $m->setAccessible(true);
        return (array) $m->invoke($test, ...$args);
    }

    /** @return array<string, array{0: array<string, array<mixed>>, 1: string, 2: array<string, string>}> */
    public static function pages(): array
    {
        $plan = ['mode' => 'lan', 'current' => ['kind' => 'all'], 'target' => ['kind' => 'lan'], 'listen' => ['8443'], 'changes' => ['Nginx refuses every client that is not on 192.168.1.0/24.'],
            'warnings' => ['Avahi is not installed.'], 'blockers' => [], 'urls' => ['https://192.168.1.10:8443'], 'needs_acknowledgement' => true, 'names' => ['localhost']];
        $dnsPlan = ['name' => 'api.shop.test', 'address' => '127.0.0.1', 'wildcard' => false, 'method' => 'hosts', 'exists' => false, 'warnings' => ['Only this computer sees this name.'], 'blockers' => [], 'stack' => []];
        $message = self::fixture(MailInboxTest::class, 'message');
        $inbox = self::fixture(MailInboxTest::class, 'inboxStatus');
        return [
            'network' => [['netmode.status' => self::fixture(NetworkModeTest::class, 'netStatus'), 'netmode.plan' => $plan], '/server/network', ['mode' => 'lan', 'interface' => 'eth0']],
            'local domains' => [['localdns.status' => self::fixture(LocalDomainsTest::class, 'dnsStatus'), 'localdns.plan' => $dnsPlan], '/server/local-domains', ['name' => 'api.shop.test']],
            'mail inbox list' => [['mailcatch.status' => $inbox, 'mailcatch.list' => ['messages' => [$message], 'total' => 1, 'bytes' => 2048]], '/server/mail-inbox', []],
            'mail message' => [['mailcatch.status' => $inbox, 'mailcatch.get' => $message], '/server/mail-inbox/' . self::ID, []],
            'sleep and recovery' => [['recovery.status' => self::fixture(RecoveryTest::class, 'recStatus')], '/server/recovery', []],
            'container runtime' => [['container_runtime.detect' => ['runtimes' => [self::fixture(ContainerRuntimeTest::class, 'docker'), self::fixture(ContainerRuntimeTest::class, 'podmanMissing')]]], '/containers/runtime', []],
            'containers list' => [['container.list' => ['containers' => [self::fixture(ContainersTest::class, 'live')]]], '/containers', []],
            'container details' => [['container.inspect' => self::fixture(ContainersTest::class, 'live'), 'container.logs' => ['log' => "line\n"]], '/containers/1', []],
            'container images' => [['container_runtime.detect' => ['runtimes' => [self::fixture(ContainerRuntimeTest::class, 'docker')]], 'image.list' => ['images' => [['id' => 'bf8527eb54c3', 'tags' => ['alpine:3.20'], 'size_mb' => 7.4, 'used_by' => ['web1']]]], 'image.search' => ['results' => [['name' => 'wordpress', 'description' => 'CMS', 'stars' => 3, 'official' => true]]]], '/containers/images', ['q' => 'wp']],
            'container wizard review' => [['container_runtime.detect' => ['runtimes' => [self::fixture(ContainerRuntimeTest::class, 'docker')]], 'container.plan' => ['ok' => true]], '/containers/create', []],
            'compose applications' => [['compose.list' => ['applications' => [['name' => 'shop', 'running' => 1, 'total' => 1, 'services' => [['name' => 'web', 'state' => 'running']]]]]], '/containers/compose', []],
            'compose application' => [['compose.status' => ['name' => 'shop', 'yaml' => "services: {}\n", 'services' => [['name' => 'web', 'state' => 'running']]], 'compose.logs' => ['log' => 'x']], '/containers/compose/1', []],
            'catalog' => [[], '/containers/templates', []],
            'catalog template' => [['container.free_ports' => ['ports' => [20000]]], '/containers/templates/redis', []],
            'container volumes' => [['container_runtime.detect' => ['runtimes' => [self::fixture(ContainerRuntimeTest::class, 'docker')]], 'volume.list' => ['volumes' => [['name' => 'data1', 'used_by' => ['web1'], 'backups' => 1]]], 'volume.backups' => ['backups' => [['file' => 'data1--20260901-120000.tar.gz', 'volume' => 'data1', 'at' => '2026-09-01 12:00:00', 'size_mb' => 1.2]]]], '/containers/volumes', []],
            'container networks' => [['container_runtime.detect' => ['runtimes' => [self::fixture(ContainerRuntimeTest::class, 'docker')]], 'network.list' => ['networks' => [['name' => 'appnet', 'managed' => true, 'internal' => true, 'subnets' => ['10.77.0.0/24'], 'containers' => [['name' => 'web1', 'ip' => '10.77.0.2']]]]], 'container.list' => ['containers' => [['name' => 'web1']]]], '/containers/networks', []],
            'container overview' => [['container.overview' => ['runtime' => ['engine' => 'docker', 'installed' => true, 'reachable' => true, 'version' => '27'], 'total' => 2, 'running' => 1, 'paused' => 0, 'stopped' => 1, 'restarting' => 0, 'unhealthy' => 0, 'cpu_percent' => 1.5, 'mem_bytes' => 1000, 'net_rx_bytes' => 1, 'net_tx_bytes' => 2, 'disk' => [['type' => 'Images', 'count' => 1, 'active' => 1, 'size_bytes' => 10, 'reclaimable_bytes' => 5]], 'busiest' => [['name' => 'web1', 'cpu_percent' => 1.5, 'mem_bytes' => 1000]]]], '/containers/overview', []],
            'container stats' => [['container.stats' => ['stats' => [['name' => 'web1', 'cpu_percent' => 1.5, 'mem_bytes' => 1000, 'mem_limit_bytes' => 5000, 'mem_percent' => 20, 'net_rx_bytes' => 1, 'net_tx_bytes' => 2, 'block_read_bytes' => 3, 'block_write_bytes' => 4, 'pids' => 2]]]], '/containers/1/stats', []],
            'container log' => [['container.logs' => ['log' => "line\n", 'at' => '2026-09-01T12:00:00Z']], '/containers/1/logs', []],
            'container history' => [[], '/containers/history', []],
            'local ca' => [['localca.status' => self::fixture(LocalCaTest::class, 'caStatus', true, 'trusted')], '/ssl/local', []],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function testAPageStillShowsWhenTheAgentLeavesOutItsEmptyFields(array $actions, string $path, array $query): void
    {
        self::assertGreaterThan(10, count(self::omittable()), 'the agent sources were not found, so nothing was checked');
        $this->login('admin');
        if (str_starts_with($path, '/containers/compose')) {
            $uid = (int) $this->app->container->get(\NimVor\Database\Connection::class)->scalar("SELECT id FROM users WHERE username = 'admin'");
            $this->app->container->get(\NimVor\Database\Connection::class)->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, deployed, created_at, updated_at) VALUES (1, ?, 'shop', 'aaaaaaaaaaaaaaaa', 'ready', 1, ?, ?)", [$uid, gmdate('c'), gmdate('c')]);
        } elseif (str_starts_with($path, '/containers')) {
            $uid = (int) $this->app->container->get(\NimVor\Database\Connection::class)->scalar("SELECT id FROM users WHERE username = 'admin'");
            $this->app->container->get(\NimVor\Database\Connection::class)->run("INSERT INTO containers (server_id, owner_user_id, runtime, name, image, job_id, status, created_at, updated_at) VALUES (1, ?, 'docker', 'web1', 'nginx:1.27', 'aaaaaaaaaaaaaaaa', 'ready', ?, ?)", [$uid, gmdate('c'), gmdate('c')]);
        }

        $show = function (array $answers) use ($path, $query, $actions): void {
            foreach (array_keys($actions) as $action) {
                $this->agent->succeed($action, $answers[$action]);
            }
            // A notice or warning in a view is an error in production (the panel turns it into one), so it is one here.
            set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
                throw new \ErrorException($msg, 0, $no, $file, $line);
            });
            try {
                $res = $this->request('GET', $path, query: $query);
            } finally {
                restore_error_handler();
            }
            self::assertSame(200, $res->status(), $path);
            self::assertStringNotContainsString('Unexpected error', $res->body(), $path);
        };

        $show($actions); // the usual fixture works
        $show(array_map(static fn (array $d): array => self::sparse($d), $actions));
        foreach (self::present($actions) as $key) {
            try {
                $show(array_map(static fn (array $d): array => self::sparse($d, $key), $actions));
            } catch (\Throwable $e) {
                self::fail($path . ' breaks when the agent leaves out "' . $key . '": ' . $e->getMessage());
            }
        }
    }
}
