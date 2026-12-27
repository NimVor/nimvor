<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Repositories\ComposeAppRepository;
use NimVor\Support\UserFacingException;

/**
 * Disaster recovery: applications that a backup storage holds and this server does not, brought back for an account.
 */
final class ContainerRecoveryService
{
    public function __construct(
        private readonly Connection $db,
        private readonly AgentClient $agent,
        private readonly ComposeAppRepository $apps,
        private readonly ContainerQuota $quota,
        private readonly ContainerBackupCopies $copies,
        private readonly JobTracker $jobs,
        private readonly AuditLogger $audit,
        private readonly ServerContext $server,
    ) {
    }

    /**
     * The applications in one storage that are not on this server, each with its copies, newest first.
     *
     * @return array{apps: array<string, list<array<string, mixed>>>, unreadable: int}
     * @throws AgentException
     */
    public function missing(int $storageId): array
    {
        $res = (array) json_decode((string) json_encode($this->agent->call('compose.remote_backups', ['targets' => [$this->copies->target($storageId)]], 300)), true);
        $here = array_flip(array_column($this->db->fetchAll('SELECT name FROM compose_apps WHERE server_id = ?', [$this->server->id()]), 'name'));
        $apps = [];
        foreach ((array) ($res['backups'] ?? []) as $b) {
            if (!isset($here[$b['app']])) {
                $apps[(string) $b['app']][] = $b;
            }
        }
        ksort($apps);
        return ['apps' => $apps, 'unreadable' => (int) ($res['unreadable'] ?? 0)];
    }

    /** @return list<array{id: int, username: string}> active hosting accounts an application can be given to */
    public function accounts(): array
    {
        return array_map(
            static fn (array $u): array => ['id' => (int) $u['id'], 'username' => (string) $u['username']],
            $this->db->fetchAll("SELECT u.id, u.username FROM users u JOIN roles r ON r.id = u.role_id WHERE r.scope = 'own' AND u.is_active = 1 AND u.suspended_at IS NULL ORDER BY u.username"),
        );
    }

    /**
     * Recreates an application for an account from one copy. It counts against the account's plan like a new one.
     *
     * @return int the new application's record
     */
    public function recover(int $storageId, string $name, string $file, int $ownerId, int $actorId): int
    {
        $found = $this->missing($storageId)['apps'][$name] ?? [];
        $copy = null;
        foreach ($found as $b) {
            if ($b['file'] === $file) {
                $copy = $b;
            }
        }
        if ($copy === null) {
            throw new UserFacingException('The storage has no such backup of an application this server is missing.');
        }
        if (!in_array($ownerId, array_column($this->accounts(), 'id'), true)) {
            throw new UserFacingException('Choose an active hosting account that is not suspended.');
        }
        $meta = (array) ($copy['meta'] ?? []);
        $slug = (string) ($meta['template'] ?? '');
        $resources = $this->quota->allowedApps($ownerId)[$slug] ?? null;
        if ($resources === null) {
            throw new UserFacingException('That account\'s plan does not offer this application' . ($slug !== '' ? " ($slug)" : '') . '.', '', 'Offer it on the plan, or choose another account.');
        }
        $ports = array_values(array_map('intval', array_filter(explode(',', (string) ($meta['ports'] ?? '')))));
        $sid = $this->server->id();
        $id = $this->quota->reserve($sid, $ownerId, $slug, (string) ($meta['version'] ?? ''), $name, max(1, (int) ($meta['containers'] ?? 1)), $ports);
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('compose.recover', [
                'name' => $name, 'file' => $file, 'owner' => (string) $ownerId, 'limits' => $resources, 'targets' => [$this->copies->target($storageId)],
            ], 60)), true);
        } catch (\Throwable $e) {
            $this->apps->delete($id);
            throw $e;
        }
        $job = (string) ($res['job_id'] ?? '');
        $this->db->run('UPDATE compose_apps SET job_id = ?, backup_schedule = ?, backup_keep = ? WHERE id = ?', [
            $job, isset(ContainerBackupService::SCHEDULES[$meta['backup_schedule'] ?? '']) ? (string) ($meta['backup_schedule'] ?? '') : '', max(1, min(ContainerBackupService::MAX_KEEP, (int) ($meta['backup_keep'] ?? 3))), $id,
        ]);
        $this->jobs->track($job, 'Recover ' . $name, 'compose', $name, $actorId);
        $this->audit->record('compose.recover', 'compose', $name, AuditLogger::SUCCESS, ['file' => $file, 'account' => $ownerId, 'storage' => $storageId]);
        return $id;
    }
}
