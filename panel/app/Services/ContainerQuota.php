<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;
use NimVor\Support\UserFacingException;

/**
 * What a hosting account may run in containers, and the reservation of it.
 *
 * Unlike the other plan limits, 0 means none: containers run under a root-owned runtime, so an account gets them only
 * when its plan says how many and how much. A reseller's plan bounds the reseller and their customers together, as
 * elsewhere. A reservation is written before anything is deployed, inside a transaction that takes the write lock
 * first, so two requests at once cannot both pass the check.
 */
final class ContainerQuota
{
    public function __construct(private readonly Connection $db, private readonly PlanLimits $limits)
    {
    }

    /**
     * The applications the account may deploy now: offered, not deprecated, never one the catalog keeps from accounts, and
     * listed by every plan above the account that lists applications at all.
     *
     * @return array<string, array{cpu_percent: int, memory_mb: int}>
     */
    public function allowedApps(int $ownerId): array
    {
        $rows = $this->db->fetchAll('SELECT slug, cpu_percent, memory_mb FROM container_catalog WHERE customer_enabled = 1 AND deprecated = 0');
        $out = [];
        foreach ($rows as $r) {
            if (!isset(ContainerTemplateCatalog::NOT_FOR_ACCOUNTS[$r['slug']])) {
                $out[(string) $r['slug']] = ['cpu_percent' => (int) $r['cpu_percent'], 'memory_mb' => (int) $r['memory_mb']];
            }
        }
        foreach ($this->levels($ownerId) as [$plan]) {
            if ($plan === null) {
                return [];
            }
            $listed = array_column($this->db->fetchAll('SELECT slug FROM plan_container_apps WHERE plan_id = ?', [(int) $plan['id']]), 'slug');
            if ($listed !== []) {
                $out = array_intersect_key($out, array_flip($listed));
            }
        }
        return $out;
    }

    /**
     * What the account (and, for a reseller, their customers) already holds.
     *
     * @param list<int> $owners
     * @return array{containers: int, running: int, cpu_percent: int, memory_mb: int}
     */
    public function used(array $owners): array
    {
        $in = implode(',', array_map('intval', $owners ?: [0]));
        $r = (array) $this->db->fetch("SELECT COALESCE(SUM(containers), 0) AS containers,
            COALESCE(SUM(CASE WHEN running = 1 AND suspended = 0 THEN containers ELSE 0 END), 0) AS running,
            COALESCE(SUM(cpu_percent), 0) AS cpu_percent, COALESCE(SUM(memory_mb), 0) AS memory_mb
            FROM compose_apps WHERE owner_user_id IN ({$in})");
        return ['containers' => (int) $r['containers'], 'running' => (int) $r['running'], 'cpu_percent' => (int) $r['cpu_percent'], 'memory_mb' => (int) $r['memory_mb']];
    }

    /**
     * Reserves an application for the account and records it as deploying.
     *
     * @param int       $services how many containers the template runs; each gets the catalog's CPU and memory
     * @param list<int> $ports    the local ports chosen for it
     * @param array{cpu_percent?: int, memory_mb?: int} $chosen per container, where the account wants more than the catalog's
     * @return int the new compose_apps row
     */
    public function reserve(int $serverId, int $ownerId, string $template, string $version, string $name, int $services, array $ports = [], array $chosen = []): int
    {
        return $this->db->transaction(function () use ($serverId, $ownerId, $template, $version, $name, $services, $ports, $chosen): int {
            // Take the write lock before reading what is used.
            $this->db->run('UPDATE users SET id = id WHERE id = ?', [$ownerId]);
            $app = $this->allowedApps($ownerId)[$template] ?? null;
            if ($app === null) {
                throw new UserFacingException('That application is not available on your plan.', '', 'Choose another application, or ask your provider to add it.', 403);
            }
            $app = $this->limitsFor($app, $chosen);
            $n = max(1, $services);
            $need = ['containers' => $n, 'running' => $n, 'cpu_percent' => $app['cpu_percent'] * $n, 'memory_mb' => $app['memory_mb'] * $n];
            $this->assertFits($ownerId, $need);
            if ($this->db->scalar('SELECT COUNT(*) FROM compose_apps WHERE server_id = ? AND name = ?', [$serverId, $name]) > 0) {
                throw new UserFacingException('An application with that name already exists.', '', 'Choose another name.', 409);
            }
            foreach ($ports as $port) {
                if ((int) $this->db->scalar('SELECT COUNT(*) FROM compose_apps WHERE server_id = ? AND ports LIKE ?', [$serverId, '%,' . (int) $port . ',%']) > 0) {
                    throw new UserFacingException('Another deployment just took the same local port.', '', 'Deploy again.', 409);
                }
            }
            $now = gmdate('c');
            $this->db->run(
                "INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, template, version, containers, cpu_percent, memory_mb, ports, created_at, updated_at)
                 VALUES (?, ?, ?, '', 'deploying', ?, ?, ?, ?, ?, ?, ?, ?)",
                [$serverId, $ownerId, $name, $template, $version, $need['containers'], $need['cpu_percent'], $need['memory_mb'], $ports === [] ? '' : ',' . implode(',', array_map('intval', $ports)) . ',', $now, $now]
            );
            return $this->db->lastInsertId();
        });
    }

    /**
     * The limits each container gets: what was asked for, never below what the application needs.
     *
     * @param array{cpu_percent: int, memory_mb: int} $least
     * @param array{cpu_percent?: int, memory_mb?: int} $chosen
     * @return array{cpu_percent: int, memory_mb: int}
     */
    public function limitsFor(array $least, array $chosen): array
    {
        $out = $least;
        foreach (['cpu_percent' => [6400, '% CPU'], 'memory_mb' => [262144, ' MB of memory']] as $k => [$most, $unit]) {
            $v = (int) ($chosen[$k] ?? 0);
            if ($v === 0) {
                continue;
            }
            if ($v < $least[$k] || $v > $most) {
                throw new UserFacingException("Each container of this application needs between {$least[$k]} and {$most}{$unit}.");
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /**
     * Holds room for an application's new limits while they are applied: the larger of old and new stays reserved until
     * the job says which of the two is real.
     *
     * @param array<string, mixed> $app its compose_apps row
     * @param array{cpu_percent: int, memory_mb: int} $each per container
     */
    public function resize(array $app, array $each): void
    {
        $owner = (int) $app['owner_user_id'];
        $this->db->transaction(function () use ($app, $owner, $each): void {
            $this->db->run('UPDATE users SET id = id WHERE id = ?', [$owner]);
            $row = (array) $this->db->fetch('SELECT * FROM compose_apps WHERE id = ?', [(int) $app['id']]);
            if ($row === [] || $row['pending_limits'] !== '' || in_array($row['status'], ['deploying', 'removing'], true)) {
                throw new UserFacingException('It is still busy.', '', 'Try again when that has finished.', 409);
            }
            $n = max(1, (int) $row['containers']);
            $old = [(int) $row['cpu_percent'], (int) $row['memory_mb']];
            $new = [$each['cpu_percent'] * $n, $each['memory_mb'] * $n];
            $this->assertFits($owner, ['cpu_percent' => max(0, $new[0] - $old[0]), 'memory_mb' => max(0, $new[1] - $old[1]), 'running' => (int) $row['running'] === 1 ? 0 : $n]);
            $this->db->run('UPDATE compose_apps SET cpu_percent = ?, memory_mb = ?, pending_limits = ? WHERE id = ?', [max($old[0], $new[0]), max($old[1], $new[1]), json_encode(['old' => $old, 'new' => $new]), (int) $row['id']]);
        });
    }

    /** Ends a resize: the new limits when it worked, the old ones when it did not. */
    public function resized(int $appId, bool $applied): void
    {
        $pending = json_decode((string) $this->db->scalar('SELECT pending_limits FROM compose_apps WHERE id = ?', [$appId]), true);
        if (!is_array($pending)) {
            return;
        }
        [$cpu, $memory] = $pending[$applied ? 'new' : 'old'];
        $this->db->run("UPDATE compose_apps SET cpu_percent = ?, memory_mb = ?, pending_limits = '' WHERE id = ?", [(int) $cpu, (int) $memory, $appId]);
    }

    /**
     * Refuses a change that would take the account (or the reseller above it) past its plan.
     *
     * @param array{containers?: int, running?: int, cpu_percent?: int, memory_mb?: int} $adding
     */
    public function assertFits(int $ownerId, array $adding): void
    {
        $columns = ['containers' => ['max_containers', 'containers'], 'running' => ['max_running_containers', 'running containers'], 'cpu_percent' => ['container_cpu_percent', 'CPU'], 'memory_mb' => ['container_memory_mb', 'memory']];
        foreach ($this->levels($ownerId) as [$plan, $owners, $own]) {
            $whose = $own ? 'Your plan' : 'Your provider\'s plan';
            if ($plan === null || (int) $plan['max_containers'] <= 0 || (int) $plan['container_memory_mb'] <= 0) {
                throw new UserFacingException($whose . ' does not include containers.', '', 'Ask your provider to upgrade the plan.', 403);
            }
            $used = $this->used($owners);
            foreach ($columns as $key => [$column, $label]) {
                $limit = (int) $plan[$column];
                // Containers and memory must be allocated (checked above); no running or CPU figure means no extra cap.
                if ($limit > 0 && ($adding[$key] ?? 0) > 0 && $used[$key] + $adding[$key] > $limit) {
                    $unit = $key === 'memory_mb' ? ' MB of' : ($key === 'cpu_percent' ? '% of' : '');
                    throw new UserFacingException("{$whose} allows at most {$limit}{$unit} {$label}.", "In use: {$used[$key]}; this needs {$adding[$key]} more.", 'Remove an application or ask your provider to upgrade the plan.', 403);
                }
            }
        }
    }

    /**
     * Refuses another website for an application when a plan caps how many there may be (0: no further cap).
     */
    public function assertDomainFits(int $ownerId): void
    {
        foreach ($this->levels($ownerId) as [$plan, $owners]) {
            $limit = (int) ($plan['max_container_domains'] ?? 0);
            $in = implode(',', array_map('intval', $owners ?: [0]));
            if ($limit > 0 && (int) $this->db->scalar("SELECT COUNT(*) FROM container_sites s JOIN compose_apps a ON a.id = s.ref_id WHERE s.kind = 'compose' AND a.containers > 0 AND a.owner_user_id IN ({$in})") >= $limit) {
                throw new UserFacingException("The plan allows at most {$limit} application domain(s).", '', 'Unpublish one, or ask your provider to upgrade the plan.', 403);
            }
        }
    }

    /**
     * The backup space that bounds an account. Unlike storage, 0 means none, at every level.
     *
     * @return list<array{0: int, 1: list<int>}> empty when the account may not keep backups
     */
    public function backupCaps(int $ownerId): array
    {
        $caps = [];
        foreach ($this->levels($ownerId) as [$plan, $owners]) {
            if ((int) ($plan['container_backup_mb'] ?? 0) <= 0) {
                return [];
            }
            $caps[] = [(int) $plan['container_backup_mb'], $owners ?: [$ownerId]];
        }
        return $caps;
    }

    /** Whether every plan that bounds the account lets it update its applications. */
    public function updatesAllowed(int $ownerId): bool
    {
        foreach ($this->levels($ownerId) as [$plan]) {
            if ((int) ($plan['container_updates'] ?? 0) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * The storage caps that bound an account, each with the accounts it counts.
     *
     * @return list<array{0: int, 1: list<int>}>
     */
    public function storageCaps(int $ownerId): array
    {
        $caps = [];
        foreach ($this->levels($ownerId) as [$plan, $owners]) {
            if ((int) ($plan['container_storage_mb'] ?? 0) > 0) {
                $caps[] = [(int) $plan['container_storage_mb'], $owners];
            }
        }
        return $caps;
    }

    /** Whether applications of an account over its storage are stopped, not only kept from growing in number. */
    public function stopsOverStorage(): bool
    {
        return (int) $this->db->scalar('SELECT stop_over_storage FROM container_enforcement WHERE id = 1') === 1;
    }

    public function setStopOverStorage(bool $stop): void
    {
        $this->db->run('INSERT INTO container_enforcement (id, stop_over_storage) VALUES (1, ?) ON CONFLICT (id) DO UPDATE SET stop_over_storage = excluded.stop_over_storage', [$stop ? 1 : 0]);
    }

    /** Whether the last measurements put the account, or its reseller, over the plan's storage. */
    public function overStorage(int $ownerId, int $serverId): bool
    {
        foreach ($this->storageCaps($ownerId) as [$cap, $owners]) {
            $in = implode(',', array_map('intval', $owners ?: [0]));
            if ((float) $this->db->scalar("SELECT COALESCE(SUM(storage_mb), 0) FROM compose_apps WHERE server_id = ? AND containers > 0 AND owner_user_id IN ({$in})", [$serverId]) >= $cap) {
                return true;
            }
        }
        return false;
    }

    /**
     * The plans that bound an account: its own, and its reseller's.
     *
     * @return list<array{0: array<string, mixed>|null, 1: list<int>, 2: bool}> plan, the accounts it counts, whether it is the account's own
     */
    private function levels(int $ownerId): array
    {
        $levels = [[$this->limits->planFor($ownerId), $this->limits->owners($ownerId), true]];
        $parent = $this->db->scalar('SELECT parent_id FROM users WHERE id = ?', [$ownerId]);
        if ($parent !== null) {
            $levels[] = [$this->limits->planFor((int) $parent), $this->limits->owners((int) $parent), false];
        }
        return $levels;
    }
}
