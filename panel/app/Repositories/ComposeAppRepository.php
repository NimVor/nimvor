<?php

declare(strict_types=1);

namespace NimVor\Repositories;

use NimVor\Database\Connection;

/** SQL for the Compose applications created through NimVor. No environment value is ever stored. */
final class ComposeAppRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function visible(int $serverId, ?int $ownerId): array
    {
        $sql = 'SELECT a.*, u.username AS owner_name FROM compose_apps a LEFT JOIN users u ON u.id = a.owner_user_id WHERE a.server_id = ?';
        $params = [$serverId];
        if ($ownerId !== null) {
            $sql .= ' AND a.owner_user_id = ?';
            $params[] = $ownerId;
        }
        return $this->db->fetchAll($sql . ' ORDER BY a.name', $params);
    }

    /** @return array<string, mixed>|null */
    public function find(int $serverId, int $id): ?array
    {
        return $this->db->fetch('SELECT a.*, u.username AS owner_name FROM compose_apps a LEFT JOIN users u ON u.id = a.owner_user_id WHERE a.server_id = ? AND a.id = ?', [$serverId, $id]);
    }

    public function exists(int $serverId, string $name): bool
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM compose_apps WHERE server_id = ? AND name = ?', [$serverId, $name]) > 0;
    }

    public function create(int $serverId, int $ownerId, string $name, string $jobId, bool $publicPorts): int
    {
        $now = gmdate('c');
        $this->db->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, public_ports, created_at, updated_at) VALUES (?, ?, ?, ?, 'deploying', ?, ?, ?)", [$serverId, $ownerId, $name, $jobId, $publicPorts ? 1 : 0, $now, $now]);
        return $this->db->lastInsertId();
    }

    public function deploying(int $id, string $jobId, bool $publicPorts): void
    {
        $this->db->run("UPDATE compose_apps SET status = 'deploying', job_id = ?, public_ports = ?, running = 1, updated_at = ? WHERE id = ?", [$jobId, $publicPorts ? 1 : 0, gmdate('c'), $id]);
    }

    /** A job is working on it (a backup, restore or update); whether it should be running does not change. */
    public function busy(int $id, string $jobId, string $pendingVersion = ''): void
    {
        $this->db->run("UPDATE compose_apps SET status = 'deploying', job_id = ?, pending_version = ?, updated_at = ? WHERE id = ?", [$jobId, $pendingVersion, gmdate('c'), $id]);
    }

    public function settled(int $id, string $status, bool $deployed, string $error): void
    {
        // A first deployment that failed was stopped: it no longer counts as running.
        $this->db->run("UPDATE compose_apps SET status = ?, deployed = ?, error = ?, running = CASE WHEN ? = 'failed' THEN 0 ELSE running END, version = CASE WHEN ? = '' AND pending_version <> '' THEN pending_version ELSE version END, pending_version = '', updated_at = ? WHERE id = ?", [$status, $deployed ? 1 : 0, mb_substr($error, 0, 800), $status, $error, gmdate('c'), $id]);
    }

    public function running(int $id, bool $running): void
    {
        $this->db->run('UPDATE compose_apps SET running = ?, updated_at = ? WHERE id = ?', [$running ? 1 : 0, gmdate('c'), $id]);
    }

    public function delete(int $id): void
    {
        $this->db->run('DELETE FROM container_usage WHERE app_id = ?', [$id]);
        $this->db->run('DELETE FROM compose_apps WHERE id = ?', [$id]);
    }
}
