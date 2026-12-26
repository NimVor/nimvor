<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Repositories\ComposeAppRepository;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;

/**
 * A hosting account's own applications: deploying a catalog template within the plan, starting, stopping and deleting it.
 * The account chooses only what the template asks; its name, ports, limits and file are decided here. Every agent request
 * carries the owner, so the agent refuses anything that is not theirs as well.
 */
final class ContainerCustomerService
{
    public function __construct(
        private readonly Connection $db,
        private readonly AgentClient $agent,
        private readonly ComposeAppRepository $apps,
        private readonly ContainerQuota $quota,
        private readonly ContainerCatalogPolicy $policy,
        private readonly ContainerSiteService $sites,
        private readonly JobTracker $jobs,
        private readonly ServerContext $server,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function all(int $ownerId): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM compose_apps WHERE server_id = ? AND owner_user_id = ? AND containers > 0 ORDER BY name', [$this->server->id(), $ownerId]);
        return array_values(array_filter(array_map($this->settle(...), $rows)));
    }

    /** @return array<string, mixed>|null the application, only if it is this account's */
    public function find(int $ownerId, string $id): ?array
    {
        if (!ctype_digit($id)) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM compose_apps WHERE server_id = ? AND owner_user_id = ? AND containers > 0 AND id = ?', [$this->server->id(), $ownerId, (int) $id]);
        return $row === null ? null : $this->settle($row);
    }

    /**
     * What the account may deploy, as the catalog words it.
     *
     * @return array<string, array<string, mixed>>
     */
    public function offered(int $ownerId): array
    {
        $policies = $this->policy->all();
        $out = [];
        foreach ($this->quota->allowedApps($ownerId) as $slug => $resources) {
            $t = ContainerTemplateCatalog::find((string) $slug);
            if ($t !== null) {
                $n = ContainerTemplateCatalog::serviceCount((string) $t['compose']);
                $out[$slug] = $this->policy->worded($t, $policies[$slug] ?? []) + ['containers' => $n, 'cpu_percent' => $resources['cpu_percent'] * $n, 'memory_mb' => $resources['memory_mb'] * $n];
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Local ports nothing may be given: those of other applications, running or not, and any a website already points at.
     *
     * @return list<int>
     */
    private function spokenFor(): array
    {
        $sid = $this->server->id();
        $ports = [];
        foreach ($this->db->fetchAll("SELECT ports FROM compose_apps WHERE server_id = ? AND ports <> ''", [$sid]) as $r) {
            array_push($ports, ...array_map('intval', array_filter(explode(',', (string) $r['ports']))));
        }
        foreach ($this->db->fetchAll('SELECT proxy_pass, upstream FROM websites WHERE server_id = ?', [$sid]) as $r) {
            preg_match_all('/:([0-9]{2,5})\b/', (string) $r['proxy_pass'] . ' ' . (string) ($r['upstream'] ?? ''), $m);
            array_push($ports, ...array_map('intval', $m[1]));
        }
        foreach ($this->db->fetchAll('SELECT port FROM container_sites WHERE server_id = ?', [$sid]) as $r) {
            $ports[] = (int) $r['port'];
        }
        return array_values(array_unique($ports));
    }

    /**
     * @param array<string, mixed> $template
     * @param array<string, string> $values the template's fields other than ports
     * @return int the new application
     * @throws ValidationException
     * @throws UserFacingException
     */
    public function deploy(int $ownerId, array $template, string $version, array $values): int
    {
        $slug = (string) $template['slug'];
        if (!isset($this->quota->allowedApps($ownerId)[$slug])) {
            throw new UserFacingException('That application is not available on your plan.', '', 'Choose another application, or ask your provider to add it.', 403);
        }
        $versions = ContainerCatalogPolicy::versions($this->policy->get($slug));
        if ($version !== '' && !in_array($version, $versions, true)) {
            throw new UserFacingException('That version has not been approved for this application.');
        }
        $version = $version !== '' ? $version : ($versions[0] ?? '');
        $compose = $version !== '' ? ContainerTemplateCatalog::withVersion($slug, (string) $template['compose'], $version) : (string) $template['compose'];

        $portKeys = array_column(array_filter($template['fields'], static fn (array $f): bool => $f['type'] === 'port'), 'key');
        $ports = [];
        if ($portKeys !== []) {
            $res = (array) json_decode((string) json_encode($this->agent->call('container.free_ports', ['count' => count($portKeys), 'exclude' => $this->spokenFor()], 30)), true);
            $ports = array_map('intval', array_values((array) ($res['ports'] ?? [])));
            if (count($ports) < count($portKeys)) {
                throw new UserFacingException('No local port is free for another application.', '', 'Ask your provider.');
            }
        }
        foreach ($portKeys as $i => $key) {
            $values[$key] = (string) $ports[$i];
        }
        $env = ContainerTemplateCatalog::env($template, $values);
        if ($env['errors'] !== []) {
            throw new ValidationException($env['errors']);
        }

        // Made by NimVor, so it cannot collide with or imitate anyone else's.
        $name = 'u' . $ownerId . '-' . $slug . '-' . bin2hex(random_bytes(3));
        $sid = $this->server->id();
        $id = $this->quota->reserve($sid, $ownerId, $slug, $version, $name, ContainerTemplateCatalog::serviceCount($compose), $ports);
        $resources = $this->quota->allowedApps($ownerId)[$slug];
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('compose.deploy', [
                'name' => $name, 'yaml' => $compose, 'env' => $env['env'], 'owner' => (string) $ownerId, 'allow_public' => false, 'tenant' => $resources,
            ], 60)), true);
        } catch (\Throwable $e) {
            $this->apps->delete($id);
            throw $e;
        }
        $jobId = (string) ($res['job_id'] ?? '');
        $this->db->run('UPDATE compose_apps SET job_id = ? WHERE id = ?', [$jobId, $id]);
        $this->jobs->track($jobId, 'Deploy ' . $template['title'], 'compose', $name, $ownerId);
        $this->audit->record('compose.deploy', 'compose', $name, AuditLogger::SUCCESS, ['template' => $slug, 'version' => $version, 'account' => $ownerId]);
        return $id;
    }

    /**
     * @param array<string, mixed> $app  from find()
     * @param string               $verb start, stop or restart
     */
    public function control(array $app, string $verb): string
    {
        $this->assertIdle($app);
        $owner = (int) $app['owner_user_id'];
        $id = (int) $app['id'];
        $was = (int) $app['running'];
        if ($verb !== 'stop') {
            // Counted before it starts, so two starts at once cannot both fit.
            $this->db->transaction(function () use ($app, $owner, $id): void {
                $this->db->run('UPDATE users SET id = id WHERE id = ?', [$owner]);
                if ((int) $this->db->scalar('SELECT running FROM compose_apps WHERE id = ?', [$id]) === 0) {
                    $this->quota->assertFits($owner, ['running' => (int) $app['containers']]);
                }
                $this->apps->running($id, true);
            });
        }
        $params = ['name' => $app['name'], 'tenant_owner' => (string) $owner];
        try {
            $res = (array) json_decode((string) json_encode(match ($verb) {
                'start' => $this->agent->call('compose.start', $params, 60),
                'stop' => $this->agent->call('compose.stop', $params, 60),
                'restart' => $this->agent->call('compose.restart', $params, 60),
                default => throw new UserFacingException('That is not something NimVor can do with an application.'),
            }), true);
        } catch (\Throwable $e) {
            $this->apps->running($id, $was === 1);
            throw $e;
        }
        if ($verb === 'stop') {
            $this->apps->running($id, false);
        }
        $job = (string) ($res['job_id'] ?? '');
        $this->jobs->track($job, ucfirst($verb) . ' application ' . $app['name'], 'compose', (string) $app['name'], $owner);
        $this->audit->record('compose.' . $verb, 'compose', (string) $app['name'], AuditLogger::SUCCESS, []);
        return $job;
    }

    /**
     * Deletes an application and its data. The record (and what it counts against the plan) goes when the server says
     * the removal is done.
     *
     * @param array<string, mixed> $app from find()
     */
    public function remove(array $app): void
    {
        $this->assertIdle($app);
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('compose.remove', ['name' => $app['name'], 'volumes' => true, 'tenant_owner' => (string) $app['owner_user_id']], 60)), true);
        } catch (AgentException $e) {
            if ($e->errorCode() !== 'not_found') {
                throw $e;
            }
            $this->forget($app);
            return;
        }
        $job = (string) ($res['job_id'] ?? '');
        $this->db->run("UPDATE compose_apps SET status = 'removing', job_id = ?, updated_at = ? WHERE id = ?", [$job, gmdate('c'), (int) $app['id']]);
        $this->jobs->track($job, 'Delete application ' . $app['name'], 'compose', (string) $app['name'], (int) $app['owner_user_id']);
        $this->audit->record('compose.remove', 'compose', (string) $app['name'], AuditLogger::SUCCESS, ['volumes' => true]);
    }

    /**
     * What the application's services report and their recent output (secrets removed by the agent).
     *
     * @param array<string, mixed> $app
     * @return array{services: list<array<string, mixed>>, log: string}
     */
    public function live(array $app, int $lines = 200): array
    {
        $params = ['name' => $app['name'], 'tenant_owner' => (string) $app['owner_user_id']];
        $status = (array) json_decode((string) json_encode($this->agent->call('compose.status', $params, 60)), true);
        $log = (array) json_decode((string) json_encode($this->agent->call('compose.logs', $params + ['tail' => $lines], 60)), true);
        return ['services' => array_values((array) ($status['services'] ?? [])), 'log' => (string) ($log['log'] ?? '')];
    }

    /** @param array<string, mixed> $app */
    private function assertIdle(array $app): void
    {
        if ((int) $app['suspended'] === 1) {
            throw new UserFacingException('The application is suspended.', '', 'Contact your provider.', 409);
        }
        if (in_array($app['status'], ['deploying', 'removing'], true)) {
            throw new UserFacingException('It is still busy.', '', 'Try again when that has finished.', 409);
        }
    }

    /** @param array<string, mixed> $app */
    private function forget(array $app): void
    {
        $this->sites->forget('compose', (int) $app['id']);
        $this->apps->delete((int) $app['id']);
    }

    /**
     * Brings a record that is waiting for a job in line with it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null null once it has been removed
     */
    private function settle(array $row): ?array
    {
        if (!in_array($row['status'], ['deploying', 'removing'], true)) {
            return $row;
        }
        $removing = $row['status'] === 'removing';
        $deployed = (int) $row['deployed'] === 1;
        $state = '';
        $error = '';
        try {
            $job = (array) json_decode((string) json_encode($this->agent->call('jobs.get', ['id' => (string) $row['job_id']], 30)), true);
            $state = (string) ($job['status'] ?? '');
            $error = (string) ($job['error'] ?? 'It failed.');
        } catch (AgentException $e) {
            if ($e->errorCode() === 'not_found' && strtotime((string) $row['updated_at']) < time() - 120) {
                $state = 'failed';
                $error = 'It was interrupted (the server agent restarted). Delete the application and try again.';
            }
        }
        if ($state === 'succeeded' && $removing) {
            $this->forget($row);
            return null;
        }
        if ($state === 'succeeded') {
            $this->apps->settled((int) $row['id'], 'ready', true, '');
        } elseif ($state === 'failed') {
            $this->apps->settled((int) $row['id'], $deployed ? 'ready' : 'failed', $deployed, $error);
        } else {
            return $row;
        }
        return $this->db->fetch('SELECT * FROM compose_apps WHERE id = ?', [(int) $row['id']]);
    }
}
