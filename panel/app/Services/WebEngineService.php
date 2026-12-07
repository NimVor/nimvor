<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;

/**
 * Which web server serves the websites and the panel right now (Nginx, or NimVor's own Apache after a switch). The pages that name
 * "the web server" ask this instead of assuming Nginx, so they follow a switch on the next load. Read from the agent once per request.
 */
final class WebEngineService
{
    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    public function __construct(private readonly AgentClient $agent)
    {
    }

    /**
     * @return array{id: string, name: string, short: string, version: string, installed: bool, running: bool, unit: string, config_ok: ?bool, config_error: string, memory_bytes: ?int, known: bool}
     */
    public function active(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $fallback = ['id' => 'nginx', 'name' => 'Nginx', 'short' => 'Nginx', 'version' => '', 'installed' => true, 'running' => true, 'unit' => 'nginx.service', 'config_ok' => null, 'config_error' => '', 'memory_bytes' => null, 'known' => false];
        try {
            $st = (array) json_decode((string) json_encode($this->agent->call('webserver.status', [], 20)), true);
        } catch (AgentException) {
            return $this->cache = $fallback;
        }
        $id = (string) ($st['active'] ?? 'nginx');
        foreach ((array) ($st['engines'] ?? []) as $e) {
            $e = (array) $e;
            if (($e['id'] ?? '') !== $id) {
                continue;
            }
            $name = (string) ($e['name'] ?? ucfirst($id));
            return $this->cache = [
                'id' => $id,
                'name' => $name,
                'short' => $id === 'apache' ? 'Apache' : (str_contains($name, ' ') ? (string) strstr($name, ' ', true) : $name),
                'version' => (string) ($e['version'] ?? ''),
                'installed' => !empty($e['installed']),
                'running' => !empty($e['running']),
                'unit' => (string) ($e['unit'] ?? ''),
                'config_ok' => array_key_exists('config_ok', $e) && $e['config_ok'] !== null ? (bool) $e['config_ok'] : null,
                'config_error' => (string) ($e['config_error'] ?? ''),
                'memory_bytes' => isset($e['memory_bytes']) ? (int) $e['memory_bytes'] : null,
                'known' => true,
            ];
        }
        return $this->cache = ['known' => $st !== []] + $fallback;
    }

    public function isNginx(): bool
    {
        return $this->active()['id'] === 'nginx';
    }
}
