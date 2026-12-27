<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Support\UserFacingException;

/**
 * What happens to hosting accounts' applications: suspension (by an administrator, or with the account), transfer to
 * another account, and removal when the account is terminated. Tenant applications are the compose_apps rows that hold
 * containers against a plan; applications administrators write themselves are not touched here.
 */
final class ContainerTenantService
{
    public function __construct(
        private readonly Connection $db,
        private readonly AgentClient $agent,
        private readonly ContainerQuota $quota,
        private readonly ContainerSiteService $sites,
        private readonly JobTracker $jobs,
        private readonly ServerContext $server,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function find(int $serverId, int $id): ?array
    {
        return $this->db->fetch('SELECT a.*, u.username AS owner_name FROM compose_apps a LEFT JOIN users u ON u.id = a.owner_user_id WHERE a.server_id = ? AND a.id = ? AND a.containers > 0', [$serverId, $id]);
    }

    /** @return list<array<string, mixed>> */
    public function all(int $serverId): array
    {
        return $this->db->fetchAll('SELECT a.*, u.username AS owner_name FROM compose_apps a LEFT JOIN users u ON u.id = a.owner_user_id WHERE a.server_id = ? AND a.containers > 0 ORDER BY u.username, a.name', [$serverId]);
    }

    private function accountSuspended(int $userId): bool
    {
        return $this->db->scalar('SELECT suspended_at FROM users WHERE id = ?', [$userId]) !== null;
    }

    /**
     * @param array<string, mixed> $app
     */
    public function suspend(array $app, string $reason, int $actorId): void
    {
        $this->control($app, 'compose.suspend', 'Suspend', $actorId);
        $this->db->run('UPDATE compose_apps SET suspended = 1, suspended_reason = ?, updated_at = ? WHERE id = ?', [$reason, gmdate('c'), (int) $app['id']]);
    }

    /**
     * @param array<string, mixed> $app
     */
    public function resume(array $app, int $actorId): void
    {
        $owner = (int) $app['owner_user_id'];
        if ($this->accountSuspended($owner)) {
            throw new UserFacingException('The account that owns it is suspended. Resume the account first.');
        }
        // Running again counts against the plan again; the row is marked first so two resumes cannot both fit.
        $this->db->transaction(function () use ($app, $owner): void {
            $this->db->run('UPDATE users SET id = id WHERE id = ?', [$owner]);
            if ((int) $app['suspended'] === 1) {
                $this->quota->assertFits($owner, ['running' => (int) $app['containers']]);
            }
            $this->db->run("UPDATE compose_apps SET suspended = 0, running = 1, suspended_reason = '', updated_at = ? WHERE id = ?", [gmdate('c'), (int) $app['id']]);
        });
        try {
            $this->control($app, 'compose.resume', 'Resume', $actorId);
        } catch (AgentException | UserFacingException $e) {
            $this->db->run('UPDATE compose_apps SET suspended = 1, suspended_reason = ? WHERE id = ?', [(string) $app['suspended_reason'] ?: 'admin', (int) $app['id']]);
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $app
     */
    private function control(array $app, string $action, string $label, int $actorId): void
    {
        $res = (array) $this->onServer((int) $app['server_id'], fn () => $this->agent->call($action === 'compose.suspend' ? 'compose.suspend' : 'compose.resume', ['name' => $app['name']], 60));
        $this->jobs->track((string) ($res['job_id'] ?? ''), $label . ' application ' . $app['name'], 'compose', (string) $app['name'], $actorId);
    }

    private function onServer(int $serverId, callable $fn): mixed
    {
        $before = $this->server->forced();
        $this->server->force($serverId);
        try {
            return $fn();
        } finally {
            $this->server->force($before);
        }
    }

    /**
     * Follows an account's suspension: stops its applications, or brings back the ones the suspension stopped.
     *
     * @return list<string> what could not be done
     */
    public function accountState(int $userId, bool $suspended, int $actorId): array
    {
        $rows = $suspended
            ? $this->db->fetchAll('SELECT * FROM compose_apps WHERE owner_user_id = ? AND containers > 0 AND suspended = 0', [$userId])
            : $this->db->fetchAll("SELECT * FROM compose_apps WHERE owner_user_id = ? AND containers > 0 AND suspended = 1 AND suspended_reason = 'account'", [$userId]);
        $warnings = [];
        foreach ($rows as $app) {
            try {
                $suspended ? $this->suspend($app, 'account', $actorId) : $this->resume($app, $actorId);
            } catch (AgentException | UserFacingException $e) {
                $warnings[] = 'application ' . $app['name'] . ': ' . $e->getMessage();
            }
        }
        return $warnings;
    }

    /**
     * Removes an account's applications and their data (the account is being terminated). The first failure stops it, so
     * nothing is left running without an owner.
     */
    public function removeAll(int $userId, int $actorId): int
    {
        $rows = $this->db->fetchAll('SELECT * FROM compose_apps WHERE owner_user_id = ? AND containers > 0', [$userId]);
        foreach ($rows as $app) {
            try {
                $res = (array) $this->onServer((int) $app['server_id'], fn () => $this->agent->call('compose.remove', ['name' => $app['name'], 'volumes' => true], 60));
                $this->jobs->track((string) ($res['job_id'] ?? ''), 'Remove application ' . $app['name'], 'compose', (string) $app['name'], $actorId);
            } catch (AgentException $e) {
                // An application whose files are already gone is only a record now.
                if ($e->errorCode() !== 'not_found') {
                    throw new UserFacingException('The application ' . $app['name'] . ' could not be removed: ' . $e->getMessage());
                }
            }
            $this->sites->forget('compose', (int) $app['id']);
            $this->db->run('DELETE FROM compose_apps WHERE id = ?', [(int) $app['id']]);
            $this->audit->record('compose.remove', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['volumes' => true, 'account' => $userId], $actorId);
        }
        return count($rows);
    }

    /**
     * Gives an application to another hosting account, within that account's plan.
     *
     * @param array<string, mixed> $app
     */
    public function transfer(array $app, int $newOwner, int $actorId): void
    {
        $old = (int) $app['owner_user_id'];
        if ($newOwner === $old) {
            throw new UserFacingException('The application already belongs to that account.');
        }
        $account = $this->db->fetch('SELECT u.suspended_at, u.is_active, r.scope FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$newOwner]);
        if ($account === null || $account['scope'] !== 'own' || (int) $account['is_active'] !== 1 || $account['suspended_at'] !== null) {
            throw new UserFacingException('Choose an active hosting account that is not suspended.');
        }
        if ($app['status'] === 'deploying') {
            throw new UserFacingException('It is still being deployed. Try again when that has finished.');
        }
        if ($this->sites->links('compose', (int) $app['id']) !== []) {
            throw new UserFacingException('A website still publishes this application. Unlink it first: the website belongs to the present owner.');
        }
        foreach (array_filter(explode(',', (string) ($app['ports'] ?? ''))) as $port) {
            $pointing = (int) $this->db->scalar(
                'SELECT COUNT(*) FROM websites WHERE server_id = ? AND owner_id IS NOT NULL AND owner_id <> ? AND (proxy_pass LIKE ? OR proxy_pass LIKE ?)',
                [(int) $app['server_id'], $newOwner, '%:' . (int) $port, '%:' . (int) $port . '/%']
            );
            if ($pointing > 0) {
                throw new UserFacingException('A website of another account points at this application\'s port. Change that website first.');
            }
        }
        $this->db->transaction(function () use ($app, $newOwner): void {
            $this->db->run('UPDATE users SET id = id WHERE id = ?', [$newOwner]);
            if (!isset($this->quota->allowedApps($newOwner)[(string) $app['template']])) {
                throw new UserFacingException('That account\'s plan does not offer this application.');
            }
            $running = (int) $app['running'] === 1 && (int) $app['suspended'] === 0 ? (int) $app['containers'] : 0;
            $this->quota->assertFits($newOwner, ['containers' => (int) $app['containers'], 'running' => $running, 'cpu_percent' => (int) $app['cpu_percent'], 'memory_mb' => (int) $app['memory_mb']]);
            $this->db->run('UPDATE compose_apps SET owner_user_id = ?, updated_at = ? WHERE id = ?', [$newOwner, gmdate('c'), (int) $app['id']]);
        });
        try {
            $this->onServer((int) $app['server_id'], fn () => $this->agent->call('compose.transfer', ['name' => $app['name'], 'owner' => (string) $newOwner], 60));
        } catch (AgentException | UserFacingException $e) {
            $this->db->run('UPDATE compose_apps SET owner_user_id = ? WHERE id = ?', [$old, (int) $app['id']]);
            throw $e;
        }
        $this->audit->record('compose.transfer', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['from' => $old, 'to' => $newOwner]);
    }
}
