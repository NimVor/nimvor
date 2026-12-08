<?php

declare(strict_types=1);

namespace NimVor\Http\Middleware;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Route;
use NimVor\Security\Authorizer;
use NimVor\Security\AuthService;
use NimVor\Services\AuditLogger;
use NimVor\View\View;

/**
 * Enforces authentication and the route's permission.
 */
final class Authenticate implements Middleware
{
    public function __construct(
        private readonly \NimVor\Services\ServerContext $serverContext,
        private readonly \NimVor\Services\ServerService $servers,
        private readonly AuthService $auth,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly View $view,
        private readonly \NimVor\Services\AgentStatus $agentStatus,
        private readonly \NimVor\Security\TwoFactor $twoFactor,
        private readonly \NimVor\Security\WebAuthn $webAuthn,
        private readonly \NimVor\Http\Session\SessionInterface $session,
        private readonly \NimVor\Services\NotificationService $notifications,
        private readonly \NimVor\Services\SettingsService $settings,
        private readonly \NimVor\Security\PasswordPolicy $passwordPolicy,
        private readonly ?\NimVor\Services\UpdateCheckService $updates = null,
    ) {
    }

    /** Automatic requests that must not keep an idle session alive. */
    private const PASSIVE_ROUTES = ['notifications.summary', 'topbar.status'];

    public function process(Request $request, callable $next): Response
    {
        /** @var Route|null $current */
        $current = $request->attribute('route');
        if ($current !== null && in_array($current->name, self::PASSIVE_ROUTES, true)) {
            $this->auth->passive();
        }
        // Signed in as another account (support): the real person, shown in the banner and named in the audit trail. Asked first, because
        // a "sign in as" session that has run out is ended here.
        $real = $this->auth->impersonator();
        $user = $this->auth->user();
        if ($user === null) {
            $real = null;
        }
        $this->view->share('user', $user);
        $this->view->share('impersonator', $real);
        $this->view->setPermissionChecker(fn (string $p): bool => $this->authorizer->can($user, $p));
        $this->view->share('route_checker', fn (string $name): bool => $this->authorizer->routeAllowed($user, $name));
        if ($user !== null) {
            $this->audit->setActor((int) ($real['id'] ?? $user['id']), (string) ($real['username'] ?? $user['username']));
            // Pages get the top bar's data; so does the host name's hover card, a fragment of the same chrome (its server
            // tools need the host name and whether an update exists).
            if (!$request->wantsJson() || ($current !== null && $current->name === 'dashboard.popover')) {
                $this->view->share('agent_status', fn () => $this->agentStatus->get());
                $this->view->share('password_rules', fn (): string => $this->passwordPolicy->describe());
                $this->view->share('notification_count', fn (): ?int => $this->authorizer->can($user, \NimVor\Security\Permissions::NOTIFICATIONS_VIEW)
                    ? $this->notifications->unreadCount($user) : null);
                $this->view->share('update_available', fn (): bool => $this->updates !== null && $this->updates->available());
                $this->view->share('server_switcher', fn (): array => [
                    'current' => $this->serverContext->id(),
                    'servers' => $this->servers->visibleTo($user),
                ]);
            }
        }

        /** @var Route|null $route */
        $route = $request->attribute('route');
        if ($route === null || !$route->requiresAuth) {
            return $next($request);
        }
        if ($user === null) {
            if ($request->wantsJson()) {
                return Response::json(['success' => false, 'error' => ['message' => 'Your session has ended. Sign in again.']], 401);
            }
            return Response::redirect('/login');
        }
        // While signed in as another account, what could lock that person out or hand over the account is refused.
        if ($real !== null && self::forbiddenWhileImpersonating((string) $route->name)) {
            $message = 'This cannot be done while you are signed in as another account. Return to your own account first.';
            if ($request->wantsJson()) {
                return Response::json(['success' => false, 'error' => ['message' => $message]], 403);
            }
            $this->audit->record('security.access_denied', 'route', $request->path(), AuditLogger::DENIED, ['reason' => 'impersonating', 'route' => $route->name]);
            return Response::html($this->view->render('errors/error', ['title' => 'Not while signed in as another account', 'message' => $message, 'status' => 403]), 403);
        }
        if ($real === null && !empty($user['role_requires_2fa']) && !self::setupAllowed((string) $route->name) && !$this->twoFactor->enabled((int) $user['id']) && !$this->webAuthn->has((int) $user['id'])) {
            $message = 'Your role requires two-factor sign-in. Set it up to continue.';
            if ($request->wantsJson()) {
                return Response::json(['success' => false, 'error' => ['message' => $message]], 403);
            }
            $this->session->flash('error', $message);
            return Response::redirect('/profile#two-factor');
        }
        // Security policy: Password Age.
        $maxAge = $this->settings->int('policy_password_age_days');
        $changed = strtotime((string) ($user['password_changed_at'] ?? '')) ?: 0;
        if ($real === null && $maxAge > 0 && !self::setupAllowed((string) $route->name) && time() - $changed > $maxAge * 86400) {
            $message = sprintf('Your password is older than %d days. Choose a new password to continue.', $maxAge);
            if ($request->wantsJson()) {
                return Response::json(['success' => false, 'error' => ['message' => $message]], 403);
            }
            $this->session->flash('error', $message);
            return Response::redirect('/profile#password');
        }
        $featureOff = !$this->authorizer->routeAllowed($user, $route->name);
        if ($featureOff || ($route->permission !== null && !$this->authorizer->can($user, $route->permission))) {
            $this->audit->record('security.access_denied', 'route', $request->path(), AuditLogger::DENIED, $featureOff ? ['feature' => 'off', 'route' => $route->name] : ['permission' => $route->permission]);
            $message = $featureOff ? 'This feature is not included in your hosting plan.' : 'You do not have permission to access this page.';
            if ($request->wantsJson()) {
                return Response::json(['success' => false, 'error' => ['message' => $message]], 403);
            }
            return Response::html($this->view->render('errors/error', [
                'title' => 'Access denied',
                'message' => $message,
                'status' => 403,
            ]), 403);
        }
        // Step-up: changes to accounts, roles, API tokens and sign-in
        // policies need the password confirmed in the last 15 minutes when
        // the administrator turned that on (Settings → Security); the
        // root-level ones (SSH keys, the NimVor update) always do.
        $stepUp = in_array($route->name, self::STEP_UP, true)
            && (in_array($route->name, self::ALWAYS_STEP_UP, true) || $this->settings->bool('confirm_password_for_changes'));
        if ($stepUp && !$this->auth->recentlyConfirmed()) {
            $message = 'Confirm your password to continue, then submit again.';
            $back = self::safePath($request->header('Referer'));
            if ($request->wantsJson()) {
                return Response::json(['success' => false, 'error' => ['message' => $message], 'redirect' => '/confirm-password?return=' . rawurlencode($back)], 403);
            }
            $this->session->flash('error', $message);
            return Response::redirect('/confirm-password?return=' . rawurlencode($back));
        }
        return $next($request->withAttribute('user', $user));
    }

    /** Routes refused while signed in as another account: its sign-in secrets and keys, and signing in as a third account. */
    private static function forbiddenWhileImpersonating(string $route): bool
    {
        return str_starts_with($route, 'profile.') || str_starts_with($route, 'tokens.')
            || in_array($route, ['users.impersonate', 'sites.impersonate', 'auth.confirm.submit', 'users.2fa.reset', 'accounts.terminate', 'accounts.terminate.confirm', 'users.delete', 'roles.store', 'roles.update', 'roles.delete', 'roles.2fa'], true);
    }

    /** Routes that need a recent password confirmation. */
    public const STEP_UP = [
        'users.store', 'users.update', 'users.delete', 'users.2fa.reset', 'accounts.store', 'users.impersonate', 'sites.impersonate',
        'roles.store', 'roles.update', 'roles.2fa', 'roles.delete',
        'tokens.store', 'security.policies.save',
        // SSH keys of administrators grant a root-capable login.
        'security.ssh.key_add', 'security.ssh.key_generate', 'security.ssh.key_remove',
        // Runs the installer as root and restarts everything.
        'nimvor.update.start',
    ];

    /** Routes that always need a recent password: they give root-level access. */
    public const ALWAYS_STEP_UP = [
        'security.ssh.key_add', 'security.ssh.key_generate', 'security.ssh.key_remove',
        'nimvor.update.start',
    ];

    /** A local path to return to ('/' when the value is not one). */
    public static function safePath(string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || str_contains($path, '\\')) {
            return '/';
        }
        return $path . ($query !== '' ? '?' . $query : '');
    }

    /** Pages a user who must set up two-factor sign-in can still reach. */
    private static function setupAllowed(string $route): bool
    {
        return in_array($route, ['profile', 'profile.password', 'logout'], true) || str_starts_with($route, 'profile.2fa.');
    }
}
