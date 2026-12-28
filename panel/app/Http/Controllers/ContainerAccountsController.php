<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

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
        foreach ($this->tenants->all($this->server->id()) as $app) {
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
