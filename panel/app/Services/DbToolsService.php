<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;

/**
 * phpMyAdmin and Adminer, installed by an administrator next to NimVor's own database browser. The agent installs,
 * serves and removes them; this service asks it which are there (so database pages can offer them) and passes on
 * the administrator's install and remove requests.
 */
final class DbToolsService
{
    public const TOOLS = ['phpmyadmin' => 'phpMyAdmin', 'adminer' => 'Adminer'];

    public function __construct(private readonly AgentClient $agent, private readonly AuditLogger $audit)
    {
    }

    /**
     * What the agent reports: tools (id, name, description, installed, path), php, panel_https. Null when the agent
     * cannot answer.
     *
     * @return array<string, mixed>|null
     */
    public function status(): ?array
    {
        try {
            return (array) $this->agent->call('dbtools.status');
        } catch (AgentException) {
            return null;
        }
    }

    /**
     * The installed tools for the "open in" links: id => [name, path]. Empty when none or the agent is silent.
     *
     * @return array<string, array{name: string, path: string}>
     */
    public function installed(): array
    {
        $out = [];
        foreach ((array) (($this->status() ?? [])['tools'] ?? []) as $t) {
            $t = (array) $t;
            if (!empty($t['installed']) && isset(self::TOOLS[(string) $t['id']])) {
                $out[(string) $t['id']] = ['name' => (string) $t['name'], 'path' => (string) $t['path']];
            }
        }
        return $out;
    }

    /** Start installing a tool; returns the job id. */
    public function install(string $tool, ?int $userId): string
    {
        $this->known($tool);
        $res = (array) $this->agent->call('dbtools.install', ['tool' => $tool]);
        $this->audit->record('dbtools.install', 'server', $tool, AuditLogger::SUCCESS, ['tool' => $tool]);
        return (string) ($res['job_id'] ?? '');
    }

    public function remove(string $tool): void
    {
        $this->known($tool);
        $this->agent->call('dbtools.remove', ['tool' => $tool], 120);
        $this->audit->record('dbtools.remove', 'server', $tool, AuditLogger::SUCCESS, ['tool' => $tool]);
    }

    /**
     * Adminer, when it is installed and its PHP can speak to PostgreSQL (the agent says so in its status): the tool
     * PostgreSQL databases open in. Null otherwise, so the pages offer nothing that would be refused.
     *
     * @return array{name: string, path: string}|null
     */
    public function postgresAdminer(): ?array
    {
        foreach ((array) (($this->status() ?? [])['tools'] ?? []) as $t) {
            $t = (array) $t;
            if (($t['id'] ?? '') === 'adminer' && !empty($t['installed']) && !empty(((array) ($t['postgres'] ?? []))['supported'])) {
                return ['name' => (string) $t['name'], 'path' => (string) $t['path']];
            }
        }
        return null;
    }

    /**
     * One-click sign-in of a tool to one database: the path (with a one-time token) to send the browser to. The engine
     * is mysql (MySQL and MariaDB, both tools) or postgres (Adminer only).
     */
    public function signon(string $tool, string $database, string $engine = 'mysql'): string
    {
        $this->known($tool);
        if (!in_array($engine, ['mysql', 'postgres'], true)) {
            throw new \NimVor\Support\UserFacingException('Unknown database engine.');
        }
        if ($engine === 'postgres' && $tool !== 'adminer') {
            throw new \NimVor\Support\UserFacingException('PostgreSQL databases open in Adminer; ' . self::TOOLS[$tool] . ' works with MySQL and MariaDB only.');
        }
        // A MySQL request is exactly what it always was: the engine is only sent for PostgreSQL.
        $params = ['tool' => $tool, 'database' => $database] + ($engine === 'postgres' ? ['engine' => 'postgres'] : []);
        $res = (array) $this->agent->call('dbtools.signon', $params, 60);
        $path = (string) ($res['path'] ?? '');
        if (!preg_match('#^/dbtools/[a-z]+/nimvor-signon\.php\?t=[a-f0-9]{32}$#', $path)) {
            throw new \NimVor\Support\UserFacingException('The database tool did not give a sign-in link.');
        }
        $this->audit->record('dbtools.signon', 'database', $database, AuditLogger::SUCCESS, ['tool' => $tool] + ($engine === 'postgres' ? ['engine' => 'postgres'] : []));
        return $path;
    }

    /**
     * Lock the sign-in accounts whose time is up; a line for the scheduler's log, or '' when there was nothing to
     * do. Called every few minutes, and does nothing when no tool is installed.
     */
    public function sweep(): string
    {
        if ($this->installed() === []) {
            return '';
        }
        $res = (array) $this->agent->call('dbtools.signon_sweep', [], 60);
        $parts = [];
        if ((int) ($res['locked'] ?? 0) > 0) {
            $parts[] = 'locked ' . (int) $res['locked'] . ' sign-in account(s)';
        }
        if (!empty($res['refreshed'])) {
            $parts[] = 'brought the tools\' web configuration up to date';
        }
        return $parts === [] ? '' : 'database tools: ' . implode(', ', $parts);
    }

    private function known(string $tool): void
    {
        if (!isset(self::TOOLS[$tool])) {
            throw new \NimVor\Support\UserFacingException('Unknown database tool.');
        }
    }
}
