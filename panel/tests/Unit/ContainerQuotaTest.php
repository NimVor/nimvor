<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use NimVor\Services\ContainerQuota;
use NimVor\Services\ContainerTemplateCatalog;
use NimVor\Services\PlanLimits;
use NimVor\Support\UserFacingException;
use NimVor\Tests\Support\DatabaseTestCase;

final class ContainerQuotaTest extends DatabaseTestCase
{
    private function quota(): ContainerQuota
    {
        return new ContainerQuota($this->db, new PlanLimits($this->db));
    }

    private function plan(int $containers, int $memory, int $running = 0, int $cpu = 0): int
    {
        $this->db->run('INSERT INTO plans (name, max_containers, container_memory_mb, max_running_containers, container_cpu_percent, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)', ['p' . bin2hex(random_bytes(3)), $containers, $memory, $running, $cpu, gmdate('c'), gmdate('c')]);
        return $this->db->lastInsertId();
    }

    private function user(string $name, ?int $plan, ?int $parent = null): int
    {
        $id = $this->createUser($name, 'customer');
        $this->db->run('UPDATE users SET plan_id = ?, parent_id = ? WHERE id = ?', [$plan, $parent, $id]);
        return $id;
    }

    private function offer(string $slug, int $cpu = 50, int $memory = 512, int $enabled = 1, int $deprecated = 0): void
    {
        $this->db->run('INSERT INTO container_catalog (slug, customer_enabled, deprecated, cpu_percent, memory_mb, updated_at) VALUES (?, ?, ?, ?, ?, ?)', [$slug, $enabled, $deprecated, $cpu, $memory, gmdate('c')]);
    }

    private function refused(callable $fn, string $needle): void
    {
        try {
            $fn();
            self::fail('expected a refusal containing: ' . $needle);
        } catch (UserFacingException $e) {
            self::assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testNoPlanOrAPlanThatAllocatesNothingMeansNoContainers(): void
    {
        $this->offer('wordpress');
        $none = $this->user('a', null);
        self::assertSame([], $this->quota()->allowedApps($none));
        foreach ([$none, $this->user('b', $this->plan(0, 4096)), $this->user('c', $this->plan(10, 0))] as $u) {
            $this->refused(fn () => $this->quota()->reserve(1, $u, 'wordpress', '1', 'app' . $u, 2), 'not');
        }
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM compose_apps'));
    }

    public function testOnlyOfferedApplicationsThePlanListsCanBeReserved(): void
    {
        $this->offer('wordpress');
        $this->offer('ghost', enabled: 0);
        $this->offer('gitea', deprecated: 1);
        $this->offer('n8n');
        $this->offer('adminer');
        $plan = $this->plan(10, 8192);
        $u = $this->user('a', $plan);
        self::assertSame(['wordpress', 'n8n'], array_keys($this->quota()->allowedApps($u)));
        $this->db->run("INSERT INTO plan_container_apps (plan_id, slug) VALUES (?, 'n8n')", [$plan]);
        self::assertSame(['n8n'], array_keys($this->quota()->allowedApps($u)));
        foreach (['wordpress', 'ghost', 'gitea', 'adminer', 'nope'] as $slug) {
            $this->refused(fn () => $this->quota()->reserve(1, $u, $slug, '1', 'x-' . $slug, 1), 'not available');
        }
    }

    public function testReservationsStopAtEveryLimit(): void
    {
        $this->offer('wordpress', cpu: 60, memory: 1000);
        $count = $this->user('count', $this->plan(3, 100000));
        $this->quota()->reserve(1, $count, 'wordpress', '1', 'one', 2);
        $this->refused(fn () => $this->quota()->reserve(1, $count, 'wordpress', '1', 'two', 2), 'at most 3 containers');

        $memory = $this->user('mem', $this->plan(10, 1500));
        $this->quota()->reserve(1, $memory, 'wordpress', '1', 'three', 1);
        $this->refused(fn () => $this->quota()->reserve(1, $memory, 'wordpress', '1', 'four', 1), '1500 MB of memory');

        $cpu = $this->user('cpu', $this->plan(10, 100000, 0, 100));
        $this->quota()->reserve(1, $cpu, 'wordpress', '1', 'five', 1);
        $this->refused(fn () => $this->quota()->reserve(1, $cpu, 'wordpress', '1', 'six', 1), '100% of CPU');

        $running = $this->user('run', $this->plan(10, 100000, 2));
        $id = $this->quota()->reserve(1, $running, 'wordpress', '1', 'seven', 2);
        $this->refused(fn () => $this->quota()->reserve(1, $running, 'wordpress', '1', 'eight', 1), 'running containers');
        $this->db->run('UPDATE compose_apps SET running = 0 WHERE id = ?', [$id]);
        $this->quota()->reserve(1, $running, 'wordpress', '1', 'eight', 1);
    }

    public function testAResellersPlanBoundsTheirCustomersTogether(): void
    {
        $this->offer('wordpress', memory: 100);
        $reseller = $this->user('res', $this->plan(2, 100000));
        $a = $this->user('a', $this->plan(5, 100000), $reseller);
        $b = $this->user('b', $this->plan(5, 100000), $reseller);
        $this->quota()->reserve(1, $a, 'wordpress', '1', 'one', 1);
        $this->quota()->reserve(1, $b, 'wordpress', '1', 'two', 1);
        $this->refused(fn () => $this->quota()->reserve(1, $a, 'wordpress', '1', 'three', 1), "provider's plan allows at most 2");
    }

    public function testANameIsTakenOnceAndNothingIsLeftByARefusal(): void
    {
        $this->offer('wordpress', memory: 100);
        $u = $this->user('a', $this->plan(10, 100000));
        $this->quota()->reserve(1, $u, 'wordpress', '6.8', 'shop', 2);
        $this->refused(fn () => $this->quota()->reserve(1, $u, 'wordpress', '6.8', 'shop', 2), 'already exists');
        self::assertSame(['containers' => 2, 'running' => 2, 'cpu_percent' => 100, 'memory_mb' => 200], $this->quota()->used([$u]));
    }

    public function testTheTemplateReviewNamesRealTemplatesAndCoversEveryOne(): void
    {
        $all = array_keys(ContainerTemplateCatalog::all());
        foreach ([ContainerTemplateCatalog::NOT_FOR_ACCOUNTS, ContainerTemplateCatalog::ACCOUNT_NOTES, ContainerTemplateCatalog::MAIN_IMAGE] as $map) {
            self::assertSame([], array_values(array_diff(array_keys($map), $all)));
        }
        self::assertSame([], array_values(array_diff($all, array_keys(ContainerTemplateCatalog::MAIN_IMAGE))));
        foreach (ContainerTemplateCatalog::all() as $slug => $t) {
            $changed = ContainerTemplateCatalog::withVersion($slug, $t['compose'], '9.9-test');
            self::assertSame(1, substr_count($changed, ':9.9-test'), $slug);
            self::assertSame($t['compose'], ContainerTemplateCatalog::withVersion($slug, $t['compose'], 'x; rm'), $slug);
        }
    }

    /** Separate processes on one database file, all asking at once: they queue, and exactly what the plan allows gets through. */
    public function testRequestsAtTheSameTimeCannotBothTakeTheLastPlace(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'nimquota');
        $this->db = \NimVor\Database\Connection::sqlite($file);
        (new \NimVor\Database\Migrator($this->db, dirname(__DIR__, 2) . '/database/migrations'))->migrate();
        $this->roles = new \NimVor\Repositories\RoleRepository($this->db);
        $this->roles->syncDefaults();
        $this->users = new \NimVor\Repositories\UserRepository($this->db);
        $this->offer('wordpress', memory: 100);
        $u = $this->user('a', $this->plan(5, 100000));
        $code = sprintf(
            'require %s; $db = \NimVor\Database\Connection::sqlite($argv[1]); $q = new \NimVor\Services\ContainerQuota($db, new \NimVor\Services\PlanLimits($db));'
            . ' while (microtime(true) < (float) $argv[3]) { usleep(1000); }'
            . ' try { $q->reserve(1, %d, "wordpress", "1", "app" . $argv[2], 1); echo "ok"; } catch (\Throwable $e) { echo "no"; }',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            $u
        );
        $start = (string) (microtime(true) + 1.5);
        $procs = [];
        for ($i = 0; $i < 8; $i++) {
            $pipes = [];
            $procs[] = [proc_open([PHP_BINARY, '-r', $code, '--', $file, (string) $i, $start], [1 => ['pipe', 'w']], $pipes), $pipes[1]];
        }
        $answers = [];
        foreach ($procs as [$proc, $pipe]) {
            $answers[] = (string) stream_get_contents($pipe);
            fclose($pipe);
            proc_close($proc);
        }
        $count = (int) $this->db->scalar('SELECT COUNT(*) FROM compose_apps');
        @unlink($file);
        self::assertSame(5, $count, implode(',', $answers));
        self::assertSame(5, count(array_keys($answers, 'ok', true)), implode(',', $answers));
    }
}
