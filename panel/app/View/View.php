<?php

declare(strict_types=1);

namespace NimVor\View;

use RuntimeException;
use NimVor\Http\Router;
use NimVor\Security\Csrf;

/**
 * Plain-PHP template renderer.
 *
 * Templates are executed with $this bound to the View, so helpers are
 * available as $this->url(), $this->can(), etc. All output must be escaped
 * with e() unless it is trusted markup produced by the View itself.
 */
final class View
{
    /** @var array<string, mixed> */
    private array $shared = [];

    /** @var array<string, string> */
    private array $sections = [];

    /** @var callable(string): bool */
    private $permissionChecker;

    /** @var (callable(): ?array<string, mixed>)|null */
    private $themeResolver = null;

    /** @var array<string, mixed>|null */
    private ?array $theme = null;

    /** @var array<string, mixed>|null */
    private ?array $account = null;

    public function __construct(
        private readonly string $directory,
        private readonly Router $router,
        private readonly Csrf $csrf,
        private readonly string $publicDir,
    ) {
        $this->permissionChecker = static fn (string $p): bool => false;
    }

    public function share(string $key, mixed $value): void
    {
        $this->shared[$key] = $value;
    }

    public function shared(string $key, mixed $default = null): mixed
    {
        return $this->shared[$key] ?? $default;
    }

    /** @param callable(string): bool $checker */
    public function setPermissionChecker(callable $checker): void
    {
        $this->permissionChecker = $checker;
    }

    /** @param callable(): ?array<string, mixed> $resolver decides the viewer's theme, once per request */
    public function setThemeResolver(callable $resolver): void
    {
        $this->themeResolver = $resolver;
        $this->theme = null;
        $this->account = null;
    }

    /**
     * The theme, light/dark mode and accent of the viewer (NimVor Modern when nobody is signed in).
     *
     * @return array{key: string, label: string, mode: string, accent: string, layout: string, css: ?string, preview: bool, customer: bool}
     */
    public function theme(): array
    {
        if ($this->theme === null) {
            $resolved = null;
            if ($this->themeResolver !== null) {
                try {
                    $resolved = ($this->themeResolver)();
                } catch (\Throwable) {
                    $resolved = null; // a broken theme setting must never lock anyone out of the panel
                }
            }
            $this->theme = is_array($resolved) ? $resolved : ['key' => 'modern', 'label' => 'NimVor Modern', 'mode' => 'auto', 'accent' => '', 'layout' => 'layouts/app', 'css' => null, 'preview' => false, 'customer' => false];
        }
        return $this->theme;
    }

    /**
     * The websites and plan usage of the signed-in account, for the theme's frame (loaded once per request).
     *
     * @return array{sites: list<array<string, mixed>>, plan: string, usage: list<array<string, mixed>>}
     */
    public function themeAccount(): array
    {
        if ($this->account === null) {
            $user = $this->shared['user'] ?? null;
            $loader = $this->shared['theme_account'] ?? null;
            $this->account = is_array($user) && is_callable($loader) ? $loader($user) : ['sites' => [], 'plan' => '', 'usage' => []];
        }
        return $this->account;
    }

    /** The attributes the theme's stylesheet and the dark-mode script read from <html>. */
    public function themeAttrs(): string
    {
        $t = $this->theme();
        return ' data-nim-theme="' . e($t['key']) . '" data-nim-mode="' . e($t['mode']) . '"' . ($t['accent'] !== '' ? ' data-nim-accent="' . e($t['accent']) . '"' : '');
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = [], ?string $layout = 'layouts/app'): string
    {
        $this->sections = [];
        $content = $this->renderFile($this->themed('pages/' . $template, $template), $data);
        if ($layout === null) {
            return $content;
        }
        return $this->renderFile($this->themedLayout($layout), $data + ['content' => $content]);
    }

    /** The theme's own version of a page when it has one (themes/<theme>/pages/<template>), else the shared page. */
    private function themed(string $themeRelative, string $fallback): string
    {
        $key = $this->theme()['key'];
        if ($key === 'modern') {
            return $fallback;
        }
        $candidate = 'themes/' . $key . '/' . $themeRelative;
        return is_file($this->directory . '/' . $candidate . '.php') ? $candidate : $fallback;
    }

    /** The panel layout is replaced by the viewer's theme; tool windows and the sign-in page keep theirs. */
    private function themedLayout(string $layout): string
    {
        if ($layout !== 'layouts/app') {
            return $layout;
        }
        $themed = $this->theme()['layout'];
        return is_file($this->directory . '/' . $themed . '.php') ? $themed : $layout;
    }

    /**
     * Render a template from another directory (a plugin's views) inside
     * the panel layout, with the same helpers as core templates.
     *
     * @param array<string, mixed> $data
     */
    public function renderExternal(string $directory, string $template, array $data = []): string
    {
        if (!preg_match('#^[a-z0-9_-]+$#', $template)) {
            throw new RuntimeException('Invalid template name');
        }
        $file = realpath($directory . '/' . $template . '.php');
        $dir = realpath($directory);
        if ($file === false || $dir === false || !str_starts_with($file, $dir . '/')) {
            throw new RuntimeException("Template {$template} not found");
        }
        $this->sections = [];
        $content = (function (string $__file, array $__data): string {
            extract($__data + $this->shared, EXTR_SKIP);
            ob_start();
            try {
                include $__file;
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
            return (string) ob_get_clean();
        })($file, $data);
        return $this->renderFile($this->themedLayout('layouts/app'), $data + ['content' => $content]);
    }

    /** @param array<string, mixed> $data */
    public function partial(string $template, array $data = []): string
    {
        return $this->renderFile($this->themedComponent($template), $data);
    }

    /**
     * A shared theme component (themes/components/<name>) can be replaced by a theme's own version
     * (themes/<theme>/components/<name>); the data and the logic stay the same, only the markup differs.
     */
    private function themedComponent(string $template): string
    {
        if (!str_starts_with($template, 'themes/components/')) {
            return $template;
        }
        $key = $this->theme()['key'];
        if ($key === 'modern') {
            return $template;
        }
        $candidate = 'themes/' . $key . '/components/' . substr($template, strlen('themes/components/'));
        return is_file($this->directory . '/' . $candidate . '.php') ? $candidate : $template;
    }

    /** Capture a named section (e.g. page actions) for the layout. */
    public function start(): void
    {
        ob_start();
    }

    public function end(string $name): void
    {
        $this->sections[$name] = (string) ob_get_clean();
    }

    public function section(string $name): string
    {
        return $this->sections[$name] ?? '';
    }

    /**
     * Opens a create/edit form window (Bootstrap modal); close it with
     * modalEnd(). $open shows it when the page loads (e.g. a refused save
     * shown again with its errors). A button opens it with
     * data-bs-toggle="modal" data-bs-target="#<id>", a link with #<id>.
     */
    public function modalStart(string $id, string $title, bool $open = false, string $size = 'modal-lg'): string
    {
        return '<div class="modal fade" id="' . e($id) . '" tabindex="-1" aria-labelledby="' . e($id) . '-title" aria-hidden="true" data-nim-form-panel' . ($open ? ' data-nim-modal-open' : '') . '>'
            . '<div class="modal-dialog ' . e($size) . ' modal-dialog-scrollable"><div class="modal-content">'
            . '<div class="modal-header"><h2 class="modal-title fs-5" id="' . e($id) . '-title">' . e($title) . '</h2>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            . '<div class="modal-body">';
    }

    public function modalEnd(): string
    {
        return '</div></div></div></div>';
    }

    /** @param array<string, string|int> $params @param array<string, mixed> $query */
    public function url(string $name, array $params = [], array $query = []): string
    {
        return $this->router->url($name, $params, $query);
    }

    public function hasRoute(string $name): bool
    {
        return $this->router->has($name);
    }

    public function csrfToken(): string
    {
        return $this->csrf->token();
    }

    public function csrfField(): string
    {
        return '<input type="hidden" name="_token" value="' . e($this->csrf->token()) . '">';
    }

    /** Which software has a logo (public/assets/img/services/NAME.png), by the ids the panel uses for it. */
    private const LOGOS = [
        'web' => 'nginx', 'nginx' => 'nginx', 'php' => 'php', 'database' => 'mariadb', 'mariadb' => 'mariadb', 'mysql' => 'mariadb',
        'mongodb' => 'mongodb', 'mongo' => 'mongodb', 'postgres' => 'postgresql', 'postgresql' => 'postgresql', 'redis' => 'redis',
        'nodejs' => 'nodejs', 'python' => 'python',
        'dns' => 'dns', 'memcached' => 'memcached', 'ssl' => 'letsencrypt', 'certbot' => 'letsencrypt', 'letsencrypt' => 'letsencrypt',
        'clamav' => 'malware', 'malware' => 'malware', 'fail2ban' => 'fail2ban',
        'ftp' => 'ftp', 'mail' => 'mail', 'firewall' => 'firewall',
    ];

    /**
     * The logo of a service as an image, for cards, chips and window titles: "" when there is none, so the caller keeps its icon.
     * Logos are the projects' own marks (see public/assets/img/services/README.md), shown only to name the software.
     */
    public function logo(string $id, int $size = 28, string $class = ''): string
    {
        $file = self::LOGOS[strtolower($id)] ?? null;
        if ($file === 'nginx' && strtolower($id) === 'web' && $this->webEngine()['id'] !== 'nginx') {
            return '';
        }
        if ($file === null || !is_file($this->publicDir . '/assets/img/services/' . $file . '.png')) {
            return '';
        }
        return '<img class="nim-logo' . ($class !== '' ? ' ' . e($class) : '') . '" src="' . e($this->asset('assets/img/services/' . $file . '.png')) . '" width="' . $size . '" height="' . $size . '" alt="" loading="lazy" decoding="async">';
    }

    private int $hintCount = 0;
    private ?string $hintPrefix = null;

    /**
     * The info icon that shows a field's explanation in a small tooltip (hover, keyboard focus, click or tap; Escape closes it).
     * It goes right after the field's label, in place of a long helper line under the input. The text stays in the page (for
     * screen readers, through aria-describedby); assets/js/nimvor.js draws the tooltip. Security warnings and notices about
     * destructive actions are not hints: they stay visible as ordinary text.
     *
     * @param string $text  the explanation (plain text, escaped here)
     * @param string $about what the hint is about, for assistive technology ("Hostname"); optional
     */
    public function hint(string $text, string $about = ''): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        // A prefix per request: windows and widgets are loaded into a page that has hints of its own, and ids must stay unique.
        $this->hintPrefix ??= bin2hex(random_bytes(3));
        $id = 'nim-hint-' . $this->hintPrefix . '-' . ++$this->hintCount;
        $label = $about !== '' ? 'More about ' . $about : 'More information';
        return '<button type="button" class="nim-hint" aria-label="' . e($label) . '" aria-describedby="' . $id . '" aria-expanded="false" data-nim-hint><i class="bi bi-info-circle" aria-hidden="true"></i></button>'
            . '<span class="nim-hint-text" id="' . $id . '" hidden>' . e($text) . '</span>';
    }

    public function asset(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        $file = $this->publicDir . $path;
        $v = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : '0';
        return $path . '?v=' . $v;
    }

    public function can(string $permission): bool
    {
        return ($this->permissionChecker)($permission);
    }

    /**
     * Hosting customers get the simple layout: no sidebar, their websites
     * as the home page. (Own-scope roles that manage users, i.e.
     * resellers, keep the full layout.)
     */
    public function simpleLayout(): bool
    {
        $user = $this->shared['user'] ?? null;
        return is_array($user) && ($user['role_scope'] ?? 'all') === 'own'
            && !$this->can(\NimVor\Security\Permissions::USERS_VIEW);
    }

    /** Whether the viewer's hosting plan includes the feature a route belongs to. */
    public function routeAllowed(string $name): bool
    {
        $check = $this->shared['route_checker'] ?? null;
        return !is_callable($check) || (bool) $check($name);
    }

    /** Whether the viewer has a server-wide role (administrators). */
    /** Whether the signed-in user may enable or disable websites (not hosting customers). */
    public function mayToggleSite(): bool
    {
        $user = $this->shared['user'] ?? null;
        return is_array($user) && \NimVor\Services\WebsiteService::mayToggle($user);
    }

    /**
     * Whether the signed-in user may delete this website.
     *
     * @param array<string, mixed> $site
     */
    public function mayDeleteSite(array $site): bool
    {
        $user = $this->shared['user'] ?? null;
        return is_array($user) && \NimVor\Services\WebsiteService::mayDelete($user, $site);
    }

    /**
     * The web server that serves the websites now ({@see \NimVor\Services\WebEngineService}): id "nginx" or "apache", its name, version and
     * state. Pages that name the web server use this, so they follow a switch. Nginx when the agent cannot say.
     *
     * @return array{id: string, name: string, short: string, version: string, installed: bool, running: bool, unit: string, config_ok: ?bool, config_error: string, memory_bytes: ?int, known: bool}
     */
    public function webEngine(): array
    {
        $load = $this->shared['web_engine'] ?? null;
        if (is_callable($load)) {
            return $load();
        }
        return ['id' => 'nginx', 'name' => 'Nginx', 'short' => 'Nginx', 'version' => '', 'installed' => true, 'running' => true, 'unit' => 'nginx.service', 'config_ok' => null, 'config_error' => '', 'memory_bytes' => null, 'known' => false];
    }

    public function serverScope(): bool
    {
        $user = $this->shared['user'] ?? null;
        return is_array($user) && \NimVor\Hosting\Scope::isAll($user);
    }

    public function isActive(string $prefix): bool
    {
        $path = (string) ($this->shared['current_path'] ?? '');
        return $prefix === '/' ? $path === '/' : ($path === $prefix || str_starts_with($path, rtrim($prefix, '/') . '/'));
    }

    /** Badge markup for a status keyword. */
    public function statusBadge(string $status, ?string $label = null): string
    {
        $class = match ($status) {
            'active', 'running', 'valid', 'enabled', 'success', 'ok', 'yes', 'succeeded', 'completed' => 'text-bg-success',
            'expiring', 'warning', 'reloading', 'activating', 'denied' => 'text-bg-warning',
            'failed', 'expired', 'error', 'failure', 'inactive', 'dead' => 'text-bg-danger',
            default => 'text-bg-secondary',
        };
        return '<span class="badge ' . $class . '">' . e($label ?? $status) . '</span>';
    }

    /** @param array<string, mixed> $data */
    private function renderFile(string $template, array $data): string
    {
        if (!preg_match('#^[a-z0-9_/-]+$#', $template)) {
            throw new RuntimeException('Invalid template name');
        }
        $file = $this->directory . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new RuntimeException("Template {$template} not found");
        }
        $vars = $data + $this->shared;
        $render = function (string $__file, array $__vars): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                include $__file;
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
            return (string) ob_get_clean();
        };
        return $render->call($this, $file, $vars);
    }
}
