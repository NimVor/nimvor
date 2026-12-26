<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;

/**
 * What hosting accounts' applications use over time, and the alerts about it. The scheduler samples every tenant
 * application with one agent call; a week of samples is kept.
 */
final class ContainerUsageService
{
    public const KEEP_SECONDS = 7 * 86400;

    /** Memory above this share of its limit, three samples in a row, is worth a warning. */
    private const MEMORY_PERCENT = 90.0;

    /** The same for the CPU limit. */
    private const CPU_PERCENT = 90.0;

    /** This many restarts between two samples means something is crashing. */
    private const RESTARTS = 3;

    public function __construct(
        private readonly Connection $db,
        private readonly AgentClient $agent,
        private readonly ContainerQuota $quota,
        private readonly NotificationService $notifications,
        private readonly ServerContext $server,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * One scheduler pass.
     *
     * @return list<string> log lines
     */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $this->db->run('DELETE FROM container_usage WHERE sampled_at < ?', [$now - self::KEEP_SECONDS]);
        $apps = [];
        foreach ($this->db->fetchAll('SELECT * FROM compose_apps WHERE server_id = ? AND containers > 0 AND deployed = 1', [$this->server->id()]) as $app) {
            $apps[(string) $app['name']] = $app;
        }
        if ($apps === []) {
            return [];
        }
        try {
            $seen = self::plain($this->agent->call('compose.stats', [], 90));
        } catch (AgentException $e) {
            // An agent from before this version has nothing to say.
            return $e->errorCode() === 'unknown_action' ? [] : ['Container use not sampled: ' . $e->getMessage()];
        }
        foreach ((array) ($seen['apps'] ?? []) as $stat) {
            $app = $apps[(string) ($stat['name'] ?? '')] ?? null;
            if ($app !== null) {
                $this->sample($app, array_values((array) ($stat['services'] ?? [])), $now);
            }
        }
        $this->storage(array_values($apps), $now);
        return [];
    }

    /**
     * How one application's containers are doing right now.
     *
     * @param array<string, mixed> $app
     * @return list<array<string, mixed>>
     * @throws AgentException
     */
    public function live(array $app): array
    {
        $res = self::plain($this->agent->call('compose.stats', ['name' => $app['name'], 'tenant_owner' => (string) $app['owner_user_id']], 90));
        return array_values((array) ($res['apps'][0]['services'] ?? []));
    }

    /**
     * Samples since a moment, averaged into at most $points steps.
     *
     * @return list<array{t: int, cpu: float, mem_mb: float}>
     */
    public function history(int $appId, int $since, ?int $now = null, int $points = 120): array
    {
        $step = max(1, intdiv(($now ?? time()) - $since, $points));
        return array_map(
            static fn (array $r): array => ['t' => (int) $r['t'], 'cpu' => round((float) $r['cpu'], 2), 'mem_mb' => round((float) $r['mem'] / 1048576, 1)],
            $this->db->fetchAll('SELECT MIN(sampled_at) AS t, AVG(cpu_percent) AS cpu, AVG(mem_bytes) AS mem FROM container_usage WHERE app_id = ? AND sampled_at >= ? GROUP BY (sampled_at - ?) / ? ORDER BY t', [$appId, $since, $since, $step])
        );
    }

    /** @return array<int, array<string, mixed>> the newest sample of each application that has a recent one */
    public function latest(?int $now = null): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT * FROM container_usage WHERE sampled_at >= ? ORDER BY sampled_at', [($now ?? time()) - 1800]) as $r) {
            $out[(int) $r['app_id']] = $r;
        }
        return $out;
    }

    /** Remembers a measurement, so the usage line can show it without walking every volume again. */
    public function measured(int $appId, float $totalMb, ?int $now = null): void
    {
        $this->db->run('UPDATE compose_apps SET storage_mb = ?, storage_at = ? WHERE id = ?', [$totalMb, $now ?? time(), $appId]);
    }

    /**
     * @param array<string, mixed> $app
     * @param list<array<string, mixed>> $services
     */
    private function sample(array $app, array $services, int $now): void
    {
        $cpu = $mem = $peak = $busy = $rx = $tx = $restarts = 0;
        // It should be running and something is not: a container that ended successfully did what it was for.
        $expected = $app['status'] === 'ready' && (int) $app['running'] === 1 && (int) $app['suspended'] === 0;
        $broken = $expected && $services === [] ? 'it has no containers' : '';
        foreach ($services as $s) {
            $cpu += (float) ($s['cpu_percent'] ?? 0);
            $mem += (int) ($s['mem_bytes'] ?? 0);
            $peak = max($peak, (float) ($s['mem_percent'] ?? 0));
            // As a share of what one container may use; an application without a CPU limit has none.
            if ((int) $app['cpu_percent'] > 0) {
                $busy = max($busy, (float) ($s['cpu_percent'] ?? 0) * 100 / (int) $app['cpu_percent']);
            }
            $rx += (int) ($s['net_rx_bytes'] ?? 0);
            $tx += (int) ($s['net_tx_bytes'] ?? 0);
            $restarts += (int) ($s['restarts'] ?? 0);
            $state = (string) ($s['state'] ?? '');
            if ($expected && (($state !== 'running' && !($state === 'exited' && (int) ($s['exit_code'] ?? 0) === 0)) || ($s['health'] ?? '') === 'unhealthy')) {
                $broken = ($s['service'] ?? '') . ' is ' . (($s['health'] ?? '') === 'unhealthy' ? 'unhealthy' : $state);
            }
        }
        $id = (int) $app['id'];
        $before = $this->db->fetchAll('SELECT down, restarts, mem_peak_percent, cpu_peak_percent FROM container_usage WHERE app_id = ? ORDER BY sampled_at DESC LIMIT 2', [$id]);
        $this->db->run(
            'INSERT INTO container_usage (app_id, sampled_at, cpu_percent, mem_bytes, mem_peak_percent, cpu_peak_percent, net_rx_bytes, net_tx_bytes, down, restarts) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $now, $cpu, $mem, $peak, $busy, $rx, $tx, $broken === '' ? 0 : 1, $restarts]
        );
        // Twice in a row, so a restart that happens to be sampled is not reported.
        if ($broken !== '' && (int) ($before[0]['down'] ?? 0) === 1) {
            $this->alert($app, 'down', $now, "{$app['name']} is not running properly", "The service {$broken}.");
        }
        if ($before !== [] && $restarts - (int) $before[0]['restarts'] >= self::RESTARTS) {
            $this->alert($app, 'restarts', $now, "{$app['name']} keeps restarting", 'Its recent output may say why.');
        }
        if (count($before) === 2 && min($peak, (float) $before[0]['mem_peak_percent'], (float) $before[1]['mem_peak_percent']) >= self::MEMORY_PERCENT) {
            $this->alert($app, 'memory', $now, "{$app['name']} is close to its memory limit", 'A container that reaches its limit is stopped and started again.');
        }
        if (count($before) === 2 && min($busy, (float) $before[0]['cpu_peak_percent'], (float) $before[1]['cpu_peak_percent']) >= self::CPU_PERCENT) {
            $this->alert($app, 'cpu', $now, "{$app['name']} is using all of its CPU", 'It runs slower than it could. More CPU per container can be chosen on its page, within your plan.');
        }
    }

    /** @param array<string, mixed> $app */
    private function alert(array $app, string $what, int $now, string $title, string $body): void
    {
        $this->notifications->notify("container-{$what}-{$app['id']}-" . gmdate('Y-m-d', $now), 'container', 'warning', $title, [
            'owner_id' => (int) $app['owner_user_id'], 'body' => $body, 'link' => '/my-containers/' . (int) $app['id'],
        ]);
    }

    /**
     * Volumes are measured once a day, and an account close to its plan's storage is told.
     *
     * @param list<array<string, mixed>> $apps
     */
    private function storage(array $apps, int $now): void
    {
        $owners = [];
        foreach ($apps as $app) {
            if ((int) $app['storage_at'] > $now - 86400) {
                continue;
            }
            try {
                $res = self::plain($this->agent->call('compose.storage', ['name' => $app['name'], 'tenant_owner' => (string) $app['owner_user_id']], 90));
            } catch (AgentException) {
                continue;
            }
            $this->measured((int) $app['id'], (float) ($res['total_mb'] ?? 0), $now);
            $owners[(int) $app['owner_user_id']] = true;
        }
        foreach (array_keys($owners) as $owner) {
            foreach ($this->quota->storageCaps($owner) as [$cap, $counted]) {
                $this->storageWarning($owner, $cap, $counted, $now);
            }
        }
        if ($this->quota->stopsOverStorage()) {
            $this->stopOverStorage($apps, $now);
        }
    }

    /** @param list<int> $counted */
    private function storageWarning(int $owner, int $cap, array $counted, int $now): void
    {
        $in = implode(',', array_map('intval', $counted ?: [0]));
        $used = (float) $this->db->scalar("SELECT COALESCE(SUM(storage_mb), 0) FROM compose_apps WHERE server_id = ? AND containers > 0 AND owner_user_id IN ({$in})", [$this->server->id()]);
        $share = $used * 100 / $cap;
        // Each step is told once a week.
        $level = match (true) {
            $share >= 100 => 100,
            $share >= 95 => 95,
            $share >= 85 => 85,
            $share >= 70 => 70,
            default => 0,
        };
        if ($level === 0) {
            return;
        }
        $title = match ($level) {
            100 => 'Container storage is full',
            70 => 'Container storage is 70% used',
            default => 'Container storage is almost used up',
        };
        $this->notifications->notify("container-storage-{$owner}-{$cap}-{$level}-" . gmdate('o-W', $now), 'container', $level === 70 ? 'info' : 'warning', $title, [
            'owner_id' => $owner, 'body' => (int) ceil($used) . " of {$cap} MB. When it is full, nothing new can be deployed. Nothing is deleted.", 'link' => '/my-containers',
        ]);
    }

    /**
     * The administrator's choice: applications of an account over its storage are stopped. Their data is kept.
     *
     * @param list<array<string, mixed>> $apps
     */
    private function stopOverStorage(array $apps, int $now): void
    {
        foreach ($apps as $app) {
            $owner = (int) $app['owner_user_id'];
            if ((int) $app['running'] !== 1 || $app['status'] !== 'ready' || !$this->quota->overStorage($owner, $this->server->id())) {
                continue;
            }
            try {
                $this->agent->call('compose.stop', ['name' => $app['name'], 'tenant_owner' => (string) $owner], 60);
            } catch (AgentException) {
                continue;
            }
            $this->db->run('UPDATE compose_apps SET running = 0 WHERE id = ?', [(int) $app['id']]);
            $this->audit->record('compose.stop', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['reason' => 'over storage']);
            $this->alert($app, 'over-storage', $now, "{$app['name']} was stopped: storage is full", 'Its data is kept. Ask your provider for more storage, or remove an application you no longer need.');
        }
    }

    /** @return array<string, mixed> */
    private static function plain(mixed $res): array
    {
        return (array) json_decode((string) json_encode($res), true);
    }
}
