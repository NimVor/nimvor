<?php

declare(strict_types=1);

namespace NimVor\Repositories;

use NimVor\Database\Connection;

/** SQL for the containers created through NimVor. No environment value is ever stored. */
final class ContainerRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function visible(int $serverId, ?int $ownerId): array
    {
        if ($ownerId === null) {
            return $this->db->fetchAll('SELECT c.*, u.username AS owner_name FROM containers c LEFT JOIN users u ON u.id = c.owner_user_id WHERE c.server_id = ? ORDER BY c.id DESC', [$serverId]);
        }
        return $this->db->fetchAll('SELECT c.*, u.username AS owner_name FROM containers c LEFT JOIN users u ON u.id = c.owner_user_id WHERE c.server_id = ? AND c.owner_user_id = ? ORDER BY c.id DESC', [$serverId, $ownerId]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $serverId, int $id): ?array
    {
        return $this->db->fetch('SELECT c.*, u.username AS owner_name FROM containers c LEFT JOIN users u ON u.id = c.owner_user_id WHERE c.server_id = ? AND c.id = ?', [$serverId, $id]);
    }

    public function exists(int $serverId, string $runtime, string $name): bool
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM containers WHERE server_id = ? AND runtime = ? AND name = ?', [$serverId, $runtime, $name]) > 0;
    }

    public function create(int $serverId, int $ownerId, string $runtime, string $name, string $image, string $jobId, bool $publicPorts): int
    {
        $now = gmdate('c');
        $this->db->run(
            "INSERT INTO containers (server_id, owner_user_id, runtime, name, image, job_id, status, public_ports, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 'creating', ?, ?, ?)",
            [$serverId, $ownerId, $runtime, $name, $image, $jobId, $publicPorts ? 1 : 0, $now, $now]
        );
        return $this->db->lastInsertId();
    }

    public function setStatus(int $id, string $status, string $error = ''): void
    {
        $this->db->run('UPDATE containers SET status = ?, error = ?, updated_at = ? WHERE id = ?', [$status, mb_substr($error, 0, 600), gmdate('c'), $id]);
    }

    public function rename(int $id, string $name): void
    {
        $this->db->run('UPDATE containers SET name = ?, updated_at = ? WHERE id = ?', [$name, gmdate('c'), $id]);
    }

    public function delete(int $id): void
    {
        $this->db->run('DELETE FROM containers WHERE id = ?', [$id]);
    }
}
