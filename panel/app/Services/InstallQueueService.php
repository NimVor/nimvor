<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Support\UserFacingException;

/**
 * The installation queue. Installing a component, a package update or a PHP extension adds a task here instead of starting it at once; the
 * tasks run one after another (a server cannot install two packages at the same time), and the top bar shows how many are waiting, from
 * any page. A task is advanced whenever the queue is looked at and by the scheduler, so it runs on even when nobody has a page open.
 */
final class InstallQueueService
{
    /** The agent actions a task may run (everything else is refused). */
    public const ACTIONS = ['packages.install', 'packages.upgrade', 'packages.refresh', 'packages.repair', 'php.update', 'php.install', 'php.extension_install', 'php.extension_remove', 'php.ioncube_install', 'php.ioncube_remove', 'container_runtime.install'];
    public const KEEP_FINISHED_DAYS = 30;
    public const LOG_TAIL_BYTES = 8000;

    public function __construct(
        private readonly Connection $db,
        private readonly AgentClient $agent,
        private readonly JobTracker $jobs,
        private readonly AuditLogger $audit,
        private readonly ServerContext $server,
    ) {
    }

    /**
     * Adds a task, unless the same one is already waiting or running.
     *
     * @param array<string, mixed> $params
     * @return array{id: int, ahead: int, duplicate: bool}
     */
    public function add(string $label, string $action, array $params, ?int $userId): array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new UserFacingException('That cannot be queued.');
        }
        $key = $action . ':' . hash('sha256', (string) json_encode($params, JSON_UNESCAPED_SLASHES));
        $sid = $this->server->id();
        $same = $this->db->fetch("SELECT id FROM install_queue WHERE server_id = ? AND task_key = ? AND status IN ('queued', 'starting', 'running') ORDER BY id LIMIT 1", [$sid, $key]);
        if ($same !== null) {
            return ['id' => (int) $same['id'], 'ahead' => $this->ahead((int) $same['id']), 'duplicate' => true];
        }
        $this->db->run('INSERT INTO install_queue (server_id, label, action, params, task_key, user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$sid, mb_substr($label, 0, 150), $action, json_encode($params, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $key, $userId, gmdate('c')]);
        $id = $this->db->lastInsertId();
        $this->audit->record('install_queue.add', 'server', (string) $sid, AuditLogger::SUCCESS, ['label' => $label, 'action' => $action], $userId);
        $this->advance();
        return ['id' => $id, 'ahead' => $this->ahead($id), 'duplicate' => false];
    }

    /** Tasks that will run before this one (those running or waiting with a smaller number). */
    private function ahead(int $id): int
    {
        return (int) $this->db->scalar("SELECT COUNT(*) FROM install_queue WHERE server_id = ? AND status IN ('queued', 'starting', 'running') AND id < ?", [$this->server->id(), $id]);
    }

    /** Records what finished and starts the next waiting task when none is running. */
    public function advance(): void
    {
        $sid = $this->server->id();
        foreach ($this->db->fetchAll("SELECT * FROM install_queue WHERE server_id = ? AND status = 'running'", [$sid]) as $t) {
            try {
                $job = (array) $this->agent->call('jobs.get', ['id' => $t['job_id']]);
            } catch (AgentException $e) {
                if ($e->errorCode() === 'not_found') {
                    $this->finish((int) $t['id'], 'failed', 'The task was lost (the agent restarted). Try again.');
                }
                continue;
            }
            $status = (string) ($job['status'] ?? '');
            if ($status === 'succeeded') {
                $this->finish((int) $t['id'], 'succeeded', '');
            } elseif ($status === 'failed') {
                $this->finish((int) $t['id'], 'failed', mb_substr((string) ($job['error'] ?? 'It failed.'), 0, 400));
            }
        }
        // A task that was being started when its process stopped is not left stuck.
        $this->db->run("UPDATE install_queue SET status = 'failed', error = 'It did not start. Try again.', finished_at = ? WHERE server_id = ? AND status = 'starting' AND created_at < ?", [gmdate('c'), $sid, gmdate('c', time() - 300)]);
        while ((int) $this->db->scalar("SELECT COUNT(*) FROM install_queue WHERE server_id = ? AND status IN ('starting', 'running')", [$sid]) === 0) {
            $next = $this->db->fetch("SELECT * FROM install_queue WHERE server_id = ? AND status = 'queued' ORDER BY id LIMIT 1", [$sid]);
            if ($next === null) {
                return;
            }
            // Claimed in one statement, so two requests looking at the queue cannot both start it.
            if ($this->db->run("UPDATE install_queue SET status = 'starting', started_at = ? WHERE id = ? AND status = 'queued'", [gmdate('c'), (int) $next['id']])->rowCount() !== 1) {
                return;
            }
            try {
                $res = (array) $this->agent->call((string) $next['action'], (array) json_decode((string) $next['params'], true));
                $job = (string) ($res['job_id'] ?? '');
                if ($job === '') {
                    $this->finish((int) $next['id'], 'succeeded', '');
                    continue;
                }
                $this->jobs->track($job, (string) $next['label'], 'server', (string) $sid, $next['user_id'] === null ? null : (int) $next['user_id']);
                $this->db->run("UPDATE install_queue SET status = 'running', job_id = ? WHERE id = ?", [$job, (int) $next['id']]);
                return;
            } catch (AgentException $e) {
                $this->finish((int) $next['id'], 'failed', mb_substr($e->getMessage(), 0, 400));
            }
        }
    }

    private function finish(int $id, string $status, string $error): void
    {
        $tail = '';
        $job = (string) $this->db->scalar('SELECT job_id FROM install_queue WHERE id = ?', [$id]);
        if ($job !== '') {
            try {
                $tail = (string) ((array) $this->agent->call('jobs.log', ['id' => $job, 'offset' => 0]))['log'];
                $tail = strlen($tail) > self::LOG_TAIL_BYTES ? '…' . substr($tail, -self::LOG_TAIL_BYTES) : $tail;
            } catch (\Throwable) {
                // The history keeps the error even when the output is gone.
            }
        }
        $this->db->run('UPDATE install_queue SET status = ?, error = ?, finished_at = ?, log_tail = ? WHERE id = ?', [$status, $error, gmdate('c'), $tail, $id]);
        $t = $this->db->fetch('SELECT label, user_id FROM install_queue WHERE id = ?', [$id]);
        $this->audit->record('install_queue.' . $status, 'server', (string) $this->server->id(), $status === 'succeeded' ? AuditLogger::SUCCESS : AuditLogger::FAILURE, ['label' => (string) ($t['label'] ?? ''), 'error' => $error], $t !== null && $t['user_id'] !== null ? (int) $t['user_id'] : null);
    }

    /**
     * What the top bar and the queue window show: how many tasks are waiting or running, those tasks, and the ones finished lately.
     *
     * @return array{count: int, tasks: list<array<string, mixed>>}
     */
    public function snapshot(bool $history = false): array
    {
        $this->advance();
        $sid = $this->server->id();
        $rows = array_merge(
            $this->db->fetchAll("SELECT * FROM install_queue WHERE server_id = ? AND status IN ('queued', 'starting', 'running') ORDER BY id", [$sid]),
            $this->db->fetchAll("SELECT * FROM install_queue WHERE server_id = ? AND status IN ('succeeded', 'failed') AND finished_at >= ? ORDER BY id DESC LIMIT " . ($history ? 200 : 20), [$sid, gmdate('c', time() - self::KEEP_FINISHED_DAYS * 86400)]),
        );
        $count = 0;
        $tasks = [];
        foreach ($rows as $r) {
            $pending = in_array($r['status'], ['queued', 'starting', 'running'], true);
            $count += $pending ? 1 : 0;
            $tasks[] = [
                'id' => (int) $r['id'], 'label' => (string) $r['label'], 'action' => (string) $r['action'], 'params' => (array) json_decode((string) $r['params'], true),
                'status' => $r['status'] === 'starting' ? 'running' : (string) $r['status'], 'job_id' => (string) $r['job_id'], 'error' => (string) $r['error'],
                'created_at' => (string) $r['created_at'], 'finished_at' => $r['finished_at'] === null ? null : (string) $r['finished_at'],
            ];
        }
        return ['count' => $count, 'tasks' => $tasks];
    }

    /**
     * The stored output of a finished task (what the history shows once the agent has forgotten the job).
     *
     * @return array{label: string, status: string, error: string, log: string}|null
     */
    public function log(int $id): ?array
    {
        $r = $this->db->fetch('SELECT label, status, error, log_tail FROM install_queue WHERE id = ? AND server_id = ?', [$id, $this->server->id()]);
        return $r === null ? null : ['label' => (string) $r['label'], 'status' => (string) $r['status'], 'error' => (string) $r['error'], 'log' => (string) $r['log_tail']];
    }

    /** Puts a failed task back at the end of the queue. */
    public function retry(int $id): void
    {
        $n = $this->db->run("UPDATE install_queue SET status = 'queued', error = '', job_id = '', started_at = NULL, finished_at = NULL WHERE id = ? AND server_id = ? AND status = 'failed'", [$id, $this->server->id()])->rowCount();
        if ($n !== 1) {
            throw new UserFacingException('Only a failed task can be tried again.');
        }
        $this->advance();
    }

    /** Takes a task that has not started out of the queue. */
    public function cancel(int $id): void
    {
        $n = $this->db->run("DELETE FROM install_queue WHERE id = ? AND server_id = ? AND status = 'queued'", [$id, $this->server->id()])->rowCount();
        if ($n !== 1) {
            throw new UserFacingException('Only a task that has not started can be taken out.');
        }
    }

    /** Removes the finished tasks from the list. */
    public function clearFinished(): void
    {
        $this->db->run("DELETE FROM install_queue WHERE server_id = ? AND status IN ('succeeded', 'failed')", [$this->server->id()]);
    }
}
