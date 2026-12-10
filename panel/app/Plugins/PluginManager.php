<?php

declare(strict_types=1);

namespace NimVor\Plugins;

use Throwable;
use NimVor\Core\Container;
use NimVor\Database\Connection;
use NimVor\Http\Router;
use NimVor\Repositories\SettingRepository;
use NimVor\Support\Logger;

/**
 * Discovers, enables and boots plugins.
 *
 * Trust model: a plugin is PHP code running inside the panel. Plugins are
 * installed on disk by an administrator (never uploaded through the web
 * interface) and only run once enabled under Administration → Plugins.
 * Files that are group- or world-writable are refused, so a plugin cannot
 * be modified by anyone but its owner.
 *
 * Layout: <plugins dir>/<name>/plugin.json, plugin.php, views/*.php
 */
final class PluginManager
{
    public const NAME = '/^[a-z][a-z0-9-]{1,39}$/';
    private const ENABLED_KEY = '_plugins_enabled';
    private const AUTH_KEY = '_plugins_auth';
    private const AUTH_TRIES = 8;
    private const AUTH_WINDOW = 600;

    /** @var array<string, \Closure> route name => handler */
    private array $handlers = [];
    /** @var list<array{label: string, icon: string, route: string, permission: string}> */
    private array $nav = [];
    /** @var array<string, string> name => boot error */
    private array $errors = [];
    private bool $booted = false;

    public function __construct(
        private readonly string $dir,
        private readonly SettingRepository $settings,
        private readonly Connection $db,
        private readonly Logger $log,
        private readonly Container $container,
    ) {
    }

    public function directory(): string
    {
        return $this->dir;
    }

    /**
     * All plugins on disk with their manifest and problems.
     *
     * @return array<string, array{name: string, manifest: array<string, mixed>, path: string, problems: list<string>, enabled: bool, error: ?string}>
     */
    public function discover(): array
    {
        $out = [];
        $enabled = $this->enabledNames();
        foreach (glob($this->dir . '/*/plugin.json') ?: [] as $file) {
            $path = dirname($file);
            $name = basename($path);
            [$manifest, $problems] = $this->inspect($name, $path);
            $out[$name] = ['name' => $name, 'manifest' => $manifest, 'path' => $path, 'problems' => $problems, 'enabled' => in_array($name, $enabled, true), 'error' => $this->errors[$name] ?? null];
        }
        ksort($out);
        return $out;
    }

    /**
     * Validate a plugin directory.
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public function inspect(string $name, string $path): array
    {
        $problems = [];
        if (!preg_match(self::NAME, $name)) {
            return [[], ['The folder name must be 2–40 lowercase letters, digits or dashes.']];
        }
        $manifest = json_decode((string) @file_get_contents($path . '/plugin.json'), true);
        if (!is_array($manifest)) {
            return [[], ['plugin.json is not valid JSON.']];
        }
        foreach (['name', 'title', 'version'] as $k) {
            if (!is_string($manifest[$k] ?? null) || $manifest[$k] === '') {
                $problems[] = "plugin.json must set \"{$k}\".";
            }
        }
        if (($manifest['name'] ?? '') !== $name) {
            $problems[] = 'plugin.json "name" must match the folder name.';
        }
        foreach ((array) ($manifest['permissions'] ?? []) as $perm => $label) {
            if (!is_string($perm) || !str_starts_with($perm, 'plugin.' . $name . '.') || !preg_match('/^[a-z0-9.-]{1,80}$/', $perm)) {
                $problems[] = "Permission \"{$perm}\" must be named plugin.{$name}.<something>.";
            }
        }
        if (!is_file($path . '/plugin.php')) {
            $problems[] = 'plugin.php is missing.';
        }
        $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ([$path => new \SplFileInfo($path)] + iterator_to_array($iter) as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isLink()) {
                $problems[] = 'Symbolic links are not allowed: ' . substr($f->getPathname(), strlen($path) + 1);
            } elseif (($f->getPerms() & 0o022) !== 0) {
                $problems[] = 'Writable by group or others: ' . ($f->getPathname() === $path ? '(plugin folder)' : substr($f->getPathname(), strlen($path) + 1));
            }
        }
        return [$manifest, array_values(array_unique($problems))];
    }

    /** @return list<string> */
    public function enabledNames(): array
    {
        $v = json_decode((string) ($this->settings->all()[self::ENABLED_KEY] ?? '[]'), true);
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }

    public function setEnabled(string $name, bool $enabled, ?int $userId): void
    {
        $plugins = $this->discover();
        $p = $plugins[$name] ?? throw new \InvalidArgumentException('Unknown plugin.');
        if ($enabled && $p['problems'] !== []) {
            throw new \InvalidArgumentException('The plugin cannot be enabled: ' . implode(' ', $p['problems']));
        }
        if ($enabled && $this->needsAuth($name, $p)) {
            throw new \InvalidArgumentException('This plugin must be authenticated before it can be enabled: open it in the Plugin store and press Authenticate.');
        }
        $names = array_values(array_diff($this->enabledNames(), [$name]));
        if ($enabled) {
            $names[] = $name;
            $this->syncPermissions($name, (array) ($p['manifest']['permissions'] ?? []));
        } else {
            $this->db->run("DELETE FROM permissions WHERE name LIKE ?", ['plugin.' . $name . '.%']);
        }
        sort($names);
        $this->settings->set(self::ENABLED_KEY, (string) json_encode($names), $userId);
    }

    /**
     * The inputs a plugin asks for before it may be enabled (plugin.json "auth": {"fields": [...]}), as the form is built from them.
     *
     * @return list<array{name: string, label: string, type: string, required: bool, help: string}>
     */
    public function authFields(string $name): array
    {
        $p = $this->discover()[$name] ?? null;
        return $p === null ? [] : \NimVor\Services\PluginCatalogService::authFields($p['manifest']['auth']['fields'] ?? []);
    }

    public function isAuthenticated(string $name): bool
    {
        $a = json_decode((string) ($this->settings->all()[self::AUTH_KEY] ?? '{}'), true);
        return is_array($a) && isset($a[$name]);
    }

    /** @param array<string, mixed>|null $p the discovered plugin, when the caller has it */
    public function needsAuth(string $name, ?array $p = null): bool
    {
        $fields = $p !== null ? \NimVor\Services\PluginCatalogService::authFields($p['manifest']['auth']['fields'] ?? []) : $this->authFields($name);
        return $fields !== [] && !$this->isAuthenticated($name);
    }

    /**
     * Runs the plugin's own authentication function (auth.php returns function (array $values): bool|string) with the values of the
     * inputs the plugin declared, and nothing else. The function is the plugin's code, run with the panel's rights like the plugin itself,
     * so the administrator pressed Authenticate on purpose; a few attempts per ten minutes are allowed. Success is remembered until the
     * plugin is removed, so an update does not ask again.
     *
     * @param array<string, mixed> $input
     * @return string|null null when it succeeded, else a message for the administrator
     */
    public function authenticate(string $name, array $input, ?int $userId): ?string
    {
        $p = $this->discover()[$name] ?? null;
        if ($p === null || $p['problems'] !== []) {
            return 'That plugin is not installed, or it has problems that must be fixed first.';
        }
        $fields = \NimVor\Services\PluginCatalogService::authFields($p['manifest']['auth']['fields'] ?? []);
        if ($fields === []) {
            return 'This plugin does not ask for authentication.';
        }
        $values = [];
        foreach ($fields as $f) {
            $v = $input[$f['name']] ?? '';
            $v = is_string($v) ? trim($v) : '';
            if ($v === '' && $f['required']) {
                return $f['label'] . ' is required.';
            }
            if (mb_strlen($v) > 500) {
                return $f['label'] . ' is too long.';
            }
            if ($v !== '' && (($f['type'] === 'email' && filter_var($v, FILTER_VALIDATE_EMAIL) === false) || ($f['type'] === 'number' && !is_numeric($v)))) {
                return $f['label'] . ' is not valid.';
            }
            $values[$f['name']] = $v;
        }
        $file = $p['path'] . '/auth.php';
        if (!is_file($file) || is_link($file)) {
            return 'This plugin asks for authentication but has no auth.php.';
        }
        $now = time();
        $tries = json_decode((string) ($this->settings->all()['_plugins_auth_tries'] ?? '{}'), true);
        $tries = is_array($tries) ? $tries : [];
        $recent = array_values(array_filter((array) ($tries[$name] ?? []), static fn (mixed $t): bool => is_int($t) && $t > $now - self::AUTH_WINDOW));
        if (count($recent) >= self::AUTH_TRIES) {
            return 'Too many attempts. Wait a few minutes and try again.';
        }
        $recent[] = $now;
        $tries[$name] = $recent;
        $this->settings->set('_plugins_auth_tries', (string) json_encode($tries), $userId);
        try {
            $fn = (static fn (string $f): mixed => require $f)($file);
            $res = is_callable($fn) ? $fn($values) : 'auth.php must return a function.';
        } catch (Throwable $e) {
            $this->log->error('plugin authentication failed to run', ['plugin' => $name, 'error' => $e->getMessage()]);
            return 'The plugin\'s authentication could not run (see the panel log).';
        }
        if ($res !== true) {
            return is_string($res) && $res !== '' ? mb_substr($res, 0, 300) : 'Authentication failed.';
        }
        $a = json_decode((string) ($this->settings->all()[self::AUTH_KEY] ?? '{}'), true);
        $a = is_array($a) ? $a : [];
        $a[$name] = ['at' => gmdate('c'), 'version' => (string) ($p['manifest']['version'] ?? '')];
        $this->settings->set(self::AUTH_KEY, (string) json_encode($a), $userId);
        return null;
    }

    /** Forgets the authentication of a plugin that was removed (installing it again asks again). */
    public function forgetAuth(string $name, ?int $userId): void
    {
        $a = json_decode((string) ($this->settings->all()[self::AUTH_KEY] ?? '{}'), true);
        if (is_array($a) && isset($a[$name])) {
            unset($a[$name]);
            $this->settings->set(self::AUTH_KEY, (string) json_encode($a), $userId);
        }
    }

    /**
     * Register the plugin's permissions and grant them to administrators.
     *
     * @param array<string, string> $perms
     */
    private function syncPermissions(string $name, array $perms): void
    {
        foreach ($perms as $perm => $label) {
            $this->db->run(
                'INSERT INTO permissions (name, label, grp) VALUES (?, ?, ?) ON CONFLICT(name) DO UPDATE SET label = excluded.label',
                [$perm, mb_substr((string) $label, 0, 120), 'Plugin: ' . $name]
            );
            $this->db->run(
                "INSERT OR IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r, permissions p WHERE r.name = 'admin' AND p.name = ?",
                [$perm]
            );
        }
    }

    /** Load enabled plugins; called once when the router is built. */
    public function boot(Router $router): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;
        $plugins = $this->discover();
        foreach ($this->enabledNames() as $name) {
            $p = $plugins[$name] ?? null;
            if ($p === null || $p['problems'] !== []) {
                $this->errors[$name] = $p === null ? 'The plugin folder is missing.' : implode(' ', $p['problems']);
                $this->log->warning('plugin not loaded', ['plugin' => $name, 'error' => $this->errors[$name]]);
                continue;
            }
            $ctx = new PluginContext($name, $p['path'], (array) ($p['manifest']['permissions'] ?? []), $router, $this, $this->container);
            try {
                $init = (static fn (string $file): mixed => require $file)($p['path'] . '/plugin.php');
                if (!$init instanceof \Closure) {
                    throw new \RuntimeException('plugin.php must return a function(PluginContext $ctx).');
                }
                $init($ctx);
            } catch (Throwable $e) {
                $this->errors[$name] = $e->getMessage();
                $this->log->error('plugin failed to boot', ['plugin' => $name, 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
                $ctx->rollback();
            }
        }
    }

    /** @internal used by PluginContext */
    public function addHandler(string $routeName, \Closure $handler): void
    {
        $this->handlers[$routeName] = $handler;
    }

    /** @internal */
    public function removeHandlers(string $prefix): void
    {
        foreach (array_keys($this->handlers) as $k) {
            if (str_starts_with($k, $prefix)) {
                unset($this->handlers[$k]);
            }
        }
        $this->nav = array_values(array_filter($this->nav, static fn (array $n): bool => !str_starts_with($n['route'], $prefix)));
    }

    public function handler(string $routeName): ?\Closure
    {
        return $this->handlers[$routeName] ?? null;
    }

    /** @internal */
    public function addNav(array $item): void
    {
        $this->nav[] = $item;
    }

    /** @return list<array{label: string, icon: string, route: string, permission: string}> */
    public function nav(): array
    {
        return $this->nav;
    }
}
