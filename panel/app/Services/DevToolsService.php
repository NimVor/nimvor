<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Support\UserFacingException;

/**
 * A website's developer tools: its Git checkout (status, fetch, pull, switching branches) and its Python virtual
 * environment (create, install, remove). Every command runs on the server as the website's account; the panel only asks.
 */
final class DevToolsService
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly JobTracker $jobs,
    ) {
    }

    /**
     * @param array<string, mixed> $site
     * @return array<string, mixed>
     */
    private function who(array $site): array
    {
        return ['domain' => $site['domain'], 'user' => $site['system_user'], 'root' => $site['root']];
    }

    /** @return array<string, mixed> */
    private function arr(mixed $v): array
    {
        return (array) json_decode((string) json_encode($v), true);
    }

    /**
     * The checkout's state, or null with the reason when it cannot be read (not cloned yet, agent down).
     *
     * @param array<string, mixed> $site
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public function repo(array $site, string $path): array
    {
        try {
            return [$this->arr($this->agent->call('git.status', $this->who($site) + ['path' => $path], 120)), null];
        } catch (UserFacingException $e) {
            return [null, $e->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $extra
     */
    public function gitAction(array $site, string $path, string $action, array $extra, ?int $userId): void
    {
        $name = ['fetch' => 'git.fetch', 'pull' => 'git.pull', 'checkout' => 'git.checkout'][$action] ?? throw new UserFacingException('Unknown Git action.');
        try {
            $this->agent->call($name, $this->who($site) + ['path' => $path] + $extra, 300);
        } catch (UserFacingException $e) {
            $this->audit->record('website.git_' . $action, 'website', (string) $site['id'], AuditLogger::FAILURE, ['domain' => $site['domain'], 'error' => $e->getMessage()]);
            throw $e;
        }
        $this->audit->record('website.git_' . $action, 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain']] + array_intersect_key($extra, ['branch' => 1, 'force' => 1]));
    }

    /**
     * @param array<string, mixed> $site
     * @return array{0: array<string, mixed>|null, 1: list<array<string, mixed>>, 2: string|null}
     */
    public function python(array $site, string $project): array
    {
        try {
            $r = $this->arr($this->agent->call('pyenv.status', $this->who($site) + ['project' => $project], 120));
            return [(array) ($r['environment'] ?? []), array_values((array) ($r['interpreters'] ?? [])), null];
        } catch (UserFacingException $e) {
            return [null, [], $e->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $extra
     * @return string|null the job id for an installation
     */
    public function pythonAction(array $site, string $project, string $action, array $extra, ?int $userId): ?string
    {
        $name = ['create' => 'pyenv.create', 'install' => 'pyenv.install', 'uninstall' => 'pyenv.uninstall', 'remove' => 'pyenv.remove'][$action] ?? throw new UserFacingException('Unknown Python action.');
        try {
            $res = $this->arr($this->agent->call($name, $this->who($site) + ['project' => $project] + $extra, 400));
        } catch (UserFacingException $e) {
            $this->audit->record('website.python_' . $action, 'website', (string) $site['id'], AuditLogger::FAILURE, ['domain' => $site['domain'], 'error' => $e->getMessage()]);
            throw $e;
        }
        $this->audit->record('website.python_' . $action, 'website', (string) $site['id'], AuditLogger::SUCCESS, ['domain' => $site['domain'], 'project' => $project] + array_intersect_key($extra, ['packages' => 1, 'requirements' => 1, 'python' => 1]));
        $job = (string) ($res['job_id'] ?? '');
        if ($job !== '') {
            $this->jobs->track($job, 'pip install ' . $site['domain'], 'website', (string) $site['id'], $userId);
            return $job;
        }
        return null;
    }
}
