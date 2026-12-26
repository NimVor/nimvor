<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;
use NimVor\Support\UserFacingException;

/**
 * Where application backups are copied off this server, and what hosting accounts may do with their backups. The
 * storages themselves (credentials, connection test) are those of Backups → Remote storage.
 */
final class ContainerBackupCopies
{
    public const MAX_DESTINATIONS = 5;
    public const MAX_KEEP = 365;

    public function __construct(
        private readonly Connection $db,
        private readonly BackupService $storage,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return array<int, int> storage id => copies of one application it keeps */
    public function destinations(): array
    {
        return array_map('intval', array_column($this->db->fetchAll('SELECT storage_id, keep FROM container_backup_destinations ORDER BY storage_id'), 'keep', 'storage_id'));
    }

    /**
     * @param array<int, int> $keep storage id => copies to keep (0: all)
     */
    public function save(array $keep, bool $download, bool $delete): void
    {
        if (count($keep) > self::MAX_DESTINATIONS) {
            throw new UserFacingException('Choose at most ' . self::MAX_DESTINATIONS . ' storages.');
        }
        $known = array_column($this->storage->storages(), 'id');
        foreach ($keep as $id => $n) {
            if (!in_array($id, $known, true) || $n < 0 || $n > self::MAX_KEEP) {
                throw new UserFacingException('Keep between 0 (everything) and ' . self::MAX_KEEP . ' copies in a storage that exists.');
            }
        }
        $this->db->transaction(function () use ($keep, $download, $delete): void {
            $this->db->run('DELETE FROM container_backup_destinations');
            foreach ($keep as $id => $n) {
                $this->db->run('INSERT INTO container_backup_destinations (storage_id, keep) VALUES (?, ?)', [$id, $n]);
            }
            $this->db->run('DELETE FROM container_backup_policy');
            $this->db->run('INSERT INTO container_backup_policy (id, customer_download, customer_delete) VALUES (1, ?, ?)', [$download ? 1 : 0, $delete ? 1 : 0]);
        });
        $this->audit->record('compose.backup_destinations', 'compose', '', AuditLogger::SUCCESS, ['storages' => array_keys($keep), 'download' => $download, 'delete' => $delete]);
    }

    /** @return array{download: bool, delete: bool} what accounts may do with their own backups */
    public function policy(): array
    {
        $row = $this->db->fetch('SELECT * FROM container_backup_policy WHERE id = 1');
        return ['download' => (int) ($row['customer_download'] ?? 0) === 1, 'delete' => (int) ($row['customer_delete'] ?? 1) === 1];
    }

    /**
     * The agent's description of one storage.
     *
     * @return array<string, mixed>
     */
    public function target(int $storageId, int $keep = 0): array
    {
        $name = (string) $this->db->scalar('SELECT name FROM backup_storages WHERE id = ?', [$storageId]);
        return ['id' => (string) $storageId, 'name' => mb_substr($name, 0, 60), 'keep' => $keep, 'remote' => $this->storage->storageConfig($storageId)];
    }

    /** @return list<array<string, mixed>> the storages that receive new copies */
    public function targets(): array
    {
        $out = [];
        foreach ($this->destinations() as $id => $keep) {
            if ($this->storage->storageActive($id)) {
                $out[] = $this->target($id, $keep);
            }
        }
        return $out;
    }

    /** @return list<array<string, mixed>> every chosen storage, also one that is turned off now: it may hold copies */
    public function chosen(): array
    {
        $out = [];
        foreach (array_keys($this->destinations()) as $id) {
            $out[] = $this->target($id);
        }
        return $out;
    }
}
