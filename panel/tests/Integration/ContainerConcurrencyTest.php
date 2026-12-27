<?php

declare(strict_types=1);

namespace NimVor\Tests\Integration;

use NimVor\Database\Connection;
use NimVor\Tests\Support\HttpTestCase;

/** Deployments asked for at the same moment by separate processes, as separate web requests are. */
final class ContainerConcurrencyTest extends HttpTestCase
{
    private function db(): Connection
    {
        return $this->app->container->get(Connection::class);
    }

    private function account(string $name, int $containers): int
    {
        $now = gmdate('c');
        $this->db()->run('INSERT INTO plans (name, max_containers, container_memory_mb, created_at, updated_at) VALUES (?, ?, 100000, ?, ?)', [$name, $containers, $now, $now]);
        $plan = $this->db()->lastInsertId();
        $id = $this->seedUser($name, 'customer');
        $this->db()->run('UPDATE users SET plan_id = ? WHERE id = ?', [$plan, $id]);
        return $id;
    }

    /**
     * @param list<array{int, string, int}> $asks account, name, port
     * @return list<string> what each process was told
     */
    private function together(array $asks): array
    {
        $at = microtime(true) + 1.0;
        $running = [];
        foreach ($asks as [$owner, $name, $port]) {
            $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/reserve_worker.php', $this->dir . '/test.sqlite', (string) $owner, $name, (string) $port, (string) $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($p);
            $running[] = [$p, $pipes];
        }
        $said = [];
        foreach ($running as [$p, $pipes]) {
            $said[] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            proc_close($p);
        }
        return $said;
    }

    public function testSimultaneousDeploymentsCannotPassTheQuotaOrShareAPort(): void
    {
        $this->db()->run('INSERT INTO container_catalog (slug, customer_enabled, cpu_percent, memory_mb, updated_at) VALUES (?, 1, 50, 512, ?)', ['wordpress', gmdate('c')]);
        // Room for three applications of two containers each.
        $ann = $this->account('ann', 6);
        $said = $this->together(array_map(static fn (int $i): array => [$ann, "ann-$i", 21000 + $i], range(1, 10)));
        self::assertSame(3, count(array_keys($said, 'ok', true)), implode("\n", $said));
        self::assertSame(7, count(array_filter($said, static fn (string $s): bool => str_contains($s, 'at most 6 containers'))), implode("\n", $said));
        self::assertSame(6, (int) $this->db()->scalar('SELECT SUM(containers) FROM compose_apps WHERE owner_user_id = ?', [$ann]));

        // Different accounts wanting the same local port: one gets it.
        $others = [$this->account('bob', 6), $this->account('cat', 6), $this->account('dan', 6), $this->account('eve', 6)];
        $said = $this->together(array_map(static fn (int $id): array => [$id, "u$id", 22000], $others));
        self::assertSame(1, count(array_keys($said, 'ok', true)), implode("\n", $said));
        self::assertSame(1, (int) $this->db()->scalar("SELECT COUNT(*) FROM compose_apps WHERE ports = ',22000,'"));
        // Nothing half made: every record has its account and its size.
        self::assertSame(0, (int) $this->db()->scalar('SELECT COUNT(*) FROM compose_apps WHERE containers = 0 OR owner_user_id IS NULL'));
    }
}
