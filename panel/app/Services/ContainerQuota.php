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
    /** Templates never offered to customers: administration tools that reach other services, and ones with no login. */
    public const NEVER_FOR_CUSTOMERS = ['postgresql', 'mariadb', 'mysql', 'redis', 'mongodb', 'adminer', 'phpmyadmin', 'prometheus', 'node-red', 'rabbitmq'];

    public function __construct(private readonly Connection $db, private readonly PlanLimits $limits)
    {
    }

    /**
     * The applications the account may deploy now: offered, not deprecated, never one of NEVER_FOR_CUSTOMERS, and
     * listed by every plan above the account that lists applications at all.
     *
     * @return array<string, array{cpu_percent: int, memory_mb: int}>
     */
    public function allowedApps(int $ownerId): array
    {
        $rows = $this->db->fetchAll('SELECT slug, cpu_percent, memory_mb FROM container_catalog WHERE customer_enabled = 1 AND deprecated = 0');
        $out = [];
        foreach ($rows as $r) {
            if (!in_array($r['slug'], self::NEVER_FOR_CUSTOMERS, true)) {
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
     * @param int $services how many containers the template runs
     * @return int the new compose_apps row
     */
    public function reserve(int $serverId, int $ownerId, string $template, string $version, string $name, int $services): int
    {
        return $this->db->transaction(function () use ($serverId, $ownerId, $template, $version, $name, $services): int {
            // Take the write lock before reading what is used.
            $this->db->run('UPDATE users SET id = id WHERE id = ?', [$ownerId]);
            $app = $this->allowedApps($ownerId)[$template] ?? null;
            if ($app === null) {
                throw new UserFacingException('That application is not available on your plan.', '', 'Choose another application, or ask your provider to add it.', 403);
            }
            $need = ['containers' => max(1, $services), 'running' => max(1, $services), 'cpu_percent' => $app['cpu_percent'], 'memory_mb' => $app['memory_mb']];
            $this->assertFits($ownerId, $need);
            if ($this->db->scalar('SELECT COUNT(*) FROM compose_apps WHERE server_id = ? AND name = ?', [$serverId, $name]) > 0) {
                throw new UserFacingException('An application with that name already exists.', '', 'Choose another name.', 409);
            }
            $now = gmdate('c');
            $this->db->run(
                "INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, template, version, containers, cpu_percent, memory_mb, created_at, updated_at)
                 VALUES (?, ?, ?, '', 'deploying', ?, ?, ?, ?, ?, ?, ?)",
                [$serverId, $ownerId, $name, $template, $version, $need['containers'], $need['cpu_percent'], $need['memory_mb'], $now, $now]
            );
            return $this->db->lastInsertId();
        });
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
