<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Repositories\ComposeAppRepository;
use NimVor\Support\UserFacingException;

/**
 * Backups of a hosting account's applications: the file, settings and volumes in one archive kept by the agent. Every
 * method takes an application found for its owner; the agent checks the owner again.
 */
final class ContainerBackupService
{
    public const SCHEDULES = ['' => 'Off', 'daily' => 'Every day', 'weekly' => 'Every week'];
    public const MAX_KEEP = 10;

    public function __construct(
        private readonly Connection $db,
        private readonly AgentClient $agent,
        private readonly ComposeAppRepository $apps,
        private readonly ContainerQuota $quota,
        private readonly JobTracker $jobs,
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
        private readonly ServerContext $server,
    ) {
    }

    /**
     * @param array<string, mixed> $app
     * @return list<array<string, mixed>> newest first
     * @throws AgentException
     */
    public function list(array $app): array
    {
        $res = (array) json_decode((string) json_encode($this->agent->call('compose.backups', self::whose($app), 30)), true);
        return array_values((array) ($res['backups'] ?? []));
    }

    /**
     * Every account's backup records on this server, for administrators.
     *
     * @return list<array<string, mixed>>
     * @throws AgentException
     */
    public function all(): array
    {
        $res = (array) json_decode((string) json_encode($this->agent->call('compose.backups', [], 30)), true);
        return array_values((array) ($res['backups'] ?? []));
    }

    /**
     * @param array<string, mixed> $app
     * @param ?int                 $actorId who asked, when it was not the owner
     */
    public function create(array $app, string $kind = 'manual', ?int $actorId = null): void
    {
        $this->start($app, 'compose.backup', ['kind' => $kind, 'keep' => (int) $app['backup_keep'], 'caps' => $this->caps((int) $app['owner_user_id'])], 'Back up ', 'compose.backup', $actorId);
    }

    /** @param array<string, mixed> $app */
    public function restore(array $app, string $file, ?int $actorId = null): void
    {
        $this->start($app, 'compose.restore', ['file' => $file], 'Restore ', 'compose.restore', $actorId);
    }

    /** @param array<string, mixed> $app */
    public function remove(array $app, string $file): void
    {
        $this->agent->call('compose.backup_remove', self::whose($app) + ['file' => $file], 30);
        $this->audit->record('compose.backup_remove', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['file' => $file]);
    }

    /** @param array<string, mixed> $app */
    public function schedule(array $app, string $every, int $keep): void
    {
        if (!isset(self::SCHEDULES[$every]) || $keep < 1 || $keep > self::MAX_KEEP) {
            throw new UserFacingException('Choose how often, and keep between 1 and ' . self::MAX_KEEP . ' copies.');
        }
        if ($every !== '') {
            $this->caps((int) $app['owner_user_id']);
        }
        $this->db->run('UPDATE compose_apps SET backup_schedule = ?, backup_keep = ? WHERE id = ?', [$every, $keep, (int) $app['id']]);
        $this->audit->record('compose.backup_schedule', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['every' => $every, 'keep' => $keep]);
    }

    /**
     * Starts the scheduled backups that are due. Called by the scheduler.
     *
     * @return list<string> log lines
     */
    public function runDue(?int $now = null): array
    {
        $now ??= time();
        $log = [];
        $rows = $this->db->fetchAll("SELECT * FROM compose_apps WHERE server_id = ? AND backup_schedule <> '' AND deployed = 1 AND suspended = 0 AND status = 'ready'", [$this->server->id()]);
        foreach ($rows as $app) {
            // A little early is better than a schedule that drifts later with every pass.
            $every = ($app['backup_schedule'] === 'weekly' ? 7 : 1) * 86400 - 1800;
            if ((int) $app['backup_last_at'] > $now - $every) {
                continue;
            }
            // Noted first: a backup that cannot run is tried again next time it is due, not at every pass.
            $this->db->run('UPDATE compose_apps SET backup_last_at = ? WHERE id = ?', [$now, (int) $app['id']]);
            try {
                $this->create($app, 'scheduled');
                $log[] = "Scheduled backup of {$app['name']} started.";
            } catch (AgentException | UserFacingException $e) {
                $this->notifications->notify("container-backup-{$app['id']}-" . gmdate('Y-m-d', $now), 'container', 'warning', "The scheduled backup of {$app['name']} did not run", [
                    'owner_id' => (int) $app['owner_user_id'], 'body' => $e->getMessage(), 'link' => '/my-containers/' . (int) $app['id'] . '/backups',
                ]);
                $log[] = "Scheduled backup of {$app['name']}: {$e->getMessage()}";
            }
        }
        return $log;
    }

    /** @return list<array{mb: int, owners: list<string>}> */
    private function caps(int $ownerId): array
    {
        $caps = $this->quota->backupCaps($ownerId);
        if ($caps === []) {
            throw new UserFacingException('The plan has no space for application backups.', '', 'Ask your provider to upgrade the plan.', 403);
        }
        return array_map(static fn (array $c): array => ['mb' => $c[0], 'owners' => array_map('strval', $c[1])], $caps);
    }

    /**
     * @param array<string, mixed> $app
     * @param array<string, mixed> $params
     */
    private function start(array $app, string $action, array $params, string $title, string $event, ?int $actorId): void
    {
        if ((int) $app['suspended'] === 1) {
            throw new UserFacingException('The application is suspended.', '', 'Contact your provider.', 409);
        }
        if ((int) $app['deployed'] !== 1 || in_array($app['status'], ['deploying', 'removing'], true)) {
            throw new UserFacingException('It is still busy.', '', 'Try again when that has finished.', 409);
        }
        $all = self::whose($app) + $params;
        $res = (array) json_decode((string) json_encode(match ($action) {
            'compose.backup' => $this->agent->call('compose.backup', $all, 60),
            'compose.restore' => $this->agent->call('compose.restore', $all, 60),
            default => throw new UserFacingException('That is not something NimVor can do with a backup.'),
        }), true);
        $job = (string) ($res['job_id'] ?? '');
        $this->apps->busy((int) $app['id'], $job);
        $this->jobs->track($job, $title . $app['name'], 'compose', (string) $app['name'], $actorId ?? (int) $app['owner_user_id']);
        $this->audit->record($event, 'compose', (string) $app['name'], AuditLogger::SUCCESS, array_intersect_key($params, ['kind' => 1, 'file' => 1]));
    }

    /**
     * @param array<string, mixed> $app
     * @return array{name: string, tenant_owner: string}
     */
    private static function whose(array $app): array
    {
        return ['name' => (string) $app['name'], 'tenant_owner' => (string) $app['owner_user_id']];
    }
}
