<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Support\ValidationException;
use NimVor\Services\ContainerTemplateCatalog as Catalog;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\ContainerQuota;
use NimVor\Services\ContainerTenantService;
use NimVor\Services\PlanLimits;
use NimVor\Services\ServerContext;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers → Accounts: what each hosting account runs against its plan, with suspend, resume and transfer. For
 * people who see the whole server only.
 */
final class ContainerAccountsController extends Controller
{
    private const PAGE = '/containers/accounts';
    private const PER_PAGE = 10;
    private const STATES = ['running', 'stopped', 'deploying', 'failed', 'suspended'];

    /** @param array<string, mixed> $app */
    private static function state(array $app): string
    {
        return match (true) {
            (int) $app['suspended'] === 1 => 'suspended',
            $app['status'] === 'ready' => (int) $app['running'] === 1 ? 'running' : 'stopped',
            default => (string) $app['status'],
        };
    }

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly ContainerTenantService $tenants,
        private readonly ContainerQuota $quota,
        private readonly PlanLimits $limits,
        private readonly Connection $db,
        private readonly ServerContext $server,
        private readonly \NimVor\Services\ContainerUsageService $usage,
        private readonly \NimVor\Services\ContainerCustomerService $customers,
        private readonly \NimVor\Services\ContainerBackupService $backups,
        private readonly \NimVor\Services\ContainerCatalogPolicy $policy,
        private readonly \NimVor\Services\FeatureService $features,
    ) {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        return Scope::isAll($this->user($request)) ? null : $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Only server administrators see other accounts.'], 403);
    }

    public function index(Request $request): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $state = (string) $request->query('state', '');
        $state = in_array($state, self::STATES, true) ? $state : '';
        $accounts = [];
        foreach (array_filter(array_map(fn (array $a): ?array => $this->customers->refreshed($a), $this->tenants->all($this->server->id()))) as $app) {
            if ($q !== '' && mb_stripos($app['name'] . ' ' . $app['template'] . ' ' . ($app['owner_name'] ?? ''), $q) === false) {
                continue;
            }
            if ($state !== '' && self::state($app) !== $state) {
                continue;
            }
            $owner = (int) $app['owner_user_id'];
            if (!isset($accounts[$owner])) {
                $plan = $this->limits->planFor($owner);
                $accounts[$owner] = ['name' => (string) ($app['owner_name'] ?? ''), 'plan' => $plan, 'used' => $this->quota->used([$owner]), 'apps' => []];
            }
            $accounts[$owner]['apps'][] = $app;
        }
        $pages = max(1, (int) ceil(count($accounts) / self::PER_PAGE));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $total = count($accounts);
        $accounts = array_slice($accounts, ($page - 1) * self::PER_PAGE, self::PER_PAGE, true);
        $targets = $this->db->fetchAll("SELECT u.id, u.username FROM users u JOIN roles r ON r.id = u.role_id WHERE r.scope = 'own' AND u.is_active = 1 AND u.suspended_at IS NULL ORDER BY u.username");
        return $this->render('containers/accounts', [
            'accounts' => $accounts, 'targets' => $targets, 'latest' => $this->usage->latest(),
            'q' => $q, 'state' => $state, 'states' => self::STATES, 'page' => $page, 'pages' => $pages, 'total' => $total,
        ]);
    }

    /** @return array<string, mixed>|null a hosting account that may be deployed for */
    private function account(string $id): ?array
    {
        if (!ctype_digit($id)) {
            return null;
        }
        return $this->db->fetch("SELECT u.*, r.scope AS role_scope FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? AND r.scope = 'own' AND u.is_active = 1 AND u.suspended_at IS NULL", [(int) $id]);
    }

    /** The set-up form of a catalog application, filled in by an administrator for an account. */
    public function deployForm(Request $request, string $id, string $slug): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $account = $this->account($id);
        $t = $account === null ? null : ($this->customers->offered((int) $account['id'])[$slug] ?? null);
        if ($account === null || $t === null) {
            return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That account or application is not available.'], 404);
        }
        $values = [];
        foreach ($t['fields'] as $f) {
            $values[$f['key']] = $f['type'] === 'password' ? Catalog::password((int) ($f['length'] ?? 24)) : (string) ($f['default'] ?? '');
        }
        return $this->wizard($account, $t, $values);
    }

    public function deploy(Request $request, string $id, string $slug): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $account = $this->account($id);
        $t = $account === null ? null : ($this->customers->offered((int) $account['id'])[$slug] ?? null);
        if ($account === null || $t === null) {
            return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That account or application is not available.'], 404);
        }
        $values = [];
        foreach ($t['fields'] as $f) {
            if ($f['type'] !== 'port') { // ports are chosen by NimVor
                $values[$f['key']] = trim($request->string('f_' . $f['key']));
            }
        }
        $chosen = [
            'version' => $request->string('version'), 'domain' => strtolower(trim($request->string('domain'))),
            'ssl' => $this->features->enabledFor($account, 'ssl') && $request->string('ssl') === '1',
            'cpu_percent' => (int) $request->string('cpu_percent'), 'memory_mb' => (int) $request->string('memory_mb'),
        ];
        try {
            $app = $this->customers->deploy((int) $account['id'], (array) Catalog::find($slug), $chosen['version'], $values, array_filter(['cpu_percent' => $chosen['cpu_percent'], 'memory_mb' => $chosen['memory_mb']]), $chosen['domain'], $chosen['ssl']);
        } catch (ValidationException $e) {
            return $this->wizard($account, $t, $values, $e->errors(), 'Some values need a change.', 422, $chosen);
        } catch (UserFacingException $e) {
            return $this->wizard($account, $t, $values, [], $e->getMessage(), 422, $chosen);
        } catch (AgentException $e) {
            return $this->wizard($account, $t, $values, [], $e->getMessage(), 422, $chosen);
        }
        return $this->redirectWithSuccess('/containers/compose/' . $app, 'Deploying ' . $t['title'] . ' for ' . $account['username'] . '. Give them the passwords you saw: they are not shown again.');
    }

    /**
     * @param array<string, mixed> $account
     * @param array<string, mixed> $t
     * @param array<string, string> $values
     * @param array<string, string> $errors
     * @param array<string, mixed>|null $chosen
     */
    private function wizard(array $account, array $t, array $values, array $errors = [], ?string $error = null, int $status = 200, ?array $chosen = null): Response
    {
        $n = max(1, (int) $t['containers']);
        $least = ['cpu_percent' => intdiv((int) $t['cpu_percent'], $n), 'memory_mb' => intdiv((int) $t['memory_mb'], $n)];
        return $this->render('containers/my_form', [
            't' => $t, 'values' => $values, 'errors' => $errors, 'error' => $error,
            'versions' => \NimVor\Services\ContainerCatalogPolicy::versions($this->policy->get((string) $t['slug'])),
            'chosen' => $chosen ?? ['version' => '', 'domain' => '', 'ssl' => true] + $least,
            'canSsl' => $this->features->enabledFor($account, 'ssl'), 'least' => $least, 'for' => $account,
        ], $status);
    }

    /** The space the account's backups take, asked of the server when its page is shown. */
    public function backupUsage(Request $request, string $id): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $bytes = 0;
        try {
            foreach ($this->tenants->all($this->server->id()) as $app) {
                if ((string) $app['owner_user_id'] === $id) {
                    $bytes += array_sum(array_map(static fn (array $b): int => (int) $b['bytes'], $this->backups->list($app)));
                }
            }
        } catch (AgentException) {
            return Response::html('unknown');
        }
        $limit = (int) ($this->limits->planFor((int) $id)['container_backup_mb'] ?? 0);
        return Response::html(e(round($bytes / 1048576) . ' of ' . ($limit > 0 ? $limit : '—')));
    }

    private function act(Request $request, string $id, callable $fn): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $app = ctype_digit($id) ? $this->tenants->find($this->server->id(), (int) $id) : null;
        if ($app === null) {
            return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That application does not exist.'], 404);
        }
        $page = match ($request->input('back')) {
            'app' => '/containers/compose/' . (int) $app['id'],
            'account' => '/users/' . (int) $app['owner_user_id'] . '/plan',
            default => self::PAGE,
        };
        try {
            $done = $fn($app);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($page, $e);
        } catch (AgentException $e) {
            return $this->redirectWithError($page, $e->getMessage());
        }
        return $this->redirectWithSuccess($page, $done);
    }

    public function suspend(Request $request, string $id): Response
    {
        return $this->act($request, $id, function (array $app) use ($request): string {
            $this->tenants->suspend($app, 'admin', $this->userId($request));
            return $app['name'] . ' is being stopped. Its owner cannot start it until it is resumed.';
        });
    }

    public function resume(Request $request, string $id): Response
    {
        return $this->act($request, $id, function (array $app) use ($request): string {
            $this->tenants->resume($app, $this->userId($request));
            return $app['name'] . ' is being started again.';
        });
    }

    public function resources(Request $request, string $id): Response
    {
        return $this->act($request, $id, function (array $app) use ($request): string {
            $this->customers->resize($app, (int) $request->string('cpu_percent'), (int) $request->string('memory_mb'));
            return 'Applying the new limits to ' . $app['name'] . '. It restarts.';
        });
    }

    public function transfer(Request $request, string $id): Response
    {
        return $this->act($request, $id, function (array $app) use ($request): string {
            $to = $request->string('owner');
            if (!ctype_digit($to)) {
                throw new UserFacingException('Choose the account to give it to.');
            }
            $this->tenants->transfer($app, (int) $to, $this->userId($request));
            return $app['name'] . ' now belongs to the chosen account. Its passwords did not change: the previous owner may still know them.';
        });
    }
}
