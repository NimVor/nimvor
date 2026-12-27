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
        private readonly ContainerBackupCopies $copies,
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
        $this->start($app, 'compose.backup', [
            'kind' => $kind, 'keep' => (int) $app['backup_keep'], 'caps' => $this->caps((int) $app['owner_user_id']),
            'targets' => $this->copies->targets(), 'meta' => self::meta($app),
        ], 'Back up ', 'compose.backup', $actorId);
    }

    /**
     * Sends one backup that is on this server to the storages again.
     *
     * @param array<string, mixed> $app
     */
    public function push(array $app, string $file, ?int $actorId = null): void
    {
        $targets = $this->copies->targets();
        if ($targets === []) {
            throw new UserFacingException('No backup storage is set up to receive copies.', '', 'An administrator chooses one under Containers → Backup destinations.');
        }
        $this->start($app, 'compose.backup_push', ['file' => $file, 'targets' => $targets], 'Copy a backup of ', 'compose.backup_copy', $actorId);
    }

    /**
     * @param array<string, mixed> $app
     * @param ?int                 $storageId where to bring it back from, when it is no longer on this server
     */
    public function restore(array $app, string $file, ?int $actorId = null, ?int $storageId = null): void
    {
        $from = [];
        if ($storageId !== null) {
            if (!isset($this->copies->destinations()[$storageId])) {
                throw new UserFacingException('That storage does not hold application backups.');
            }
            $from = ['targets' => [$this->copies->target($storageId)]];
        }
        $this->start($app, 'compose.restore', ['file' => $file] + $from, 'Restore ', 'compose.restore', $actorId);
    }

    /**
     * Deletes a backup here and its copies.
     *
     * @param array<string, mixed> $app
     */
    public function remove(array $app, string $file): void
    {
        $this->agent->call('compose.backup_remove', self::whose($app) + ['file' => $file, 'targets' => $this->copies->chosen()], 300);
        $this->audit->record('compose.backup_remove', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['file' => $file]);
    }

    /**
     * The copies of one application's backups that are no longer on this server.
     *
     * @param array<string, mixed>       $app
     * @param list<array<string, mixed>> $here what list() returned
     * @return array{copies: list<array<string, mixed>>, errors: list<string>}
     */
    public function onlyRemote(array $app, array $here): array
    {
        $have = array_column($here, 'file');
        $found = [];
        $errors = [];
        foreach ($this->copies->chosen() as $target) {
            try {
                $res = (array) json_decode((string) json_encode($this->agent->call('compose.remote_backups', self::whose($app) + ['targets' => [$target]], 120)), true);
            } catch (AgentException $e) {
                $errors[] = $target['name'] . ': ' . $e->getMessage();
                continue;
            }
            foreach ((array) ($res['backups'] ?? []) as $b) {
                if (!in_array($b['file'], $have, true)) {
                    $found[] = $b + ['storage_id' => (int) $target['id'], 'storage_name' => $target['name']];
                    $have[] = $b['file'];
                }
            }
        }
        usort($found, static fn (array $a, array $b): int => strcmp((string) $b['file'], (string) $a['file']));
        return ['copies' => $found, 'errors' => $errors];
    }

    /**
     * A backup file, in pieces.
     *
     * @param array<string, mixed> $app
     * @return array{0: array<string, mixed>, 1: \Closure(int): array<string, mixed>}
     * @throws AgentException
     */
    public function download(array $app, string $file): array
    {
        $params = self::whose($app) + ['file' => $file];
        $next = fn (int $offset): array => (array) json_decode((string) json_encode($this->agent->call('compose.backup_download', $params + ['offset' => $offset], 120)), true);
        $first = $next(0);
        $this->audit->record('compose.backup_download', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['file' => $file]);
        return [$first, $next];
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
            'compose.backup_push' => $this->agent->call('compose.backup_push', $all, 60),
            default => throw new UserFacingException('That is not something NimVor can do with a backup.'),
        }), true);
        $job = (string) ($res['job_id'] ?? '');
        $this->apps->busy((int) $app['id'], $job);
        $this->jobs->track($job, $title . $app['name'], 'compose', (string) $app['name'], $actorId ?? (int) $app['owner_user_id']);
        $this->audit->record($event, 'compose', (string) $app['name'], AuditLogger::SUCCESS, array_intersect_key($params, ['kind' => 1, 'file' => 1]));
    }

    /**
     * What a server that has lost the panel's records needs to take the application back.
     *
     * @param array<string, mixed> $app
     * @return array<string, string>
     */
    private static function meta(array $app): array
    {
        $meta = [];
        foreach (['template', 'version', 'containers', 'cpu_percent', 'memory_mb', 'ports', 'backup_schedule', 'backup_keep'] as $k) {
            $meta[$k] = (string) ($app[$k] ?? '');
        }
        return $meta;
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
