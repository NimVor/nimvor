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

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly ContainerTenantService $tenants,
        private readonly ContainerQuota $quota,
        private readonly PlanLimits $limits,
        private readonly Connection $db,
        private readonly ServerContext $server,
        private readonly \NimVor\Services\ContainerUsageService $usage,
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
        $accounts = [];
        foreach ($this->tenants->all($this->server->id()) as $app) {
            $owner = (int) $app['owner_user_id'];
            if (!isset($accounts[$owner])) {
                $plan = $this->limits->planFor($owner);
                $accounts[$owner] = ['name' => (string) ($app['owner_name'] ?? ''), 'plan' => $plan, 'used' => $this->quota->used([$owner]), 'apps' => []];
            }
            $accounts[$owner]['apps'][] = $app;
        }
        $targets = $this->db->fetchAll("SELECT u.id, u.username FROM users u JOIN roles r ON r.id = u.role_id WHERE r.scope = 'own' AND u.is_active = 1 AND u.suspended_at IS NULL ORDER BY u.username");
        return $this->render('containers/accounts', ['accounts' => $accounts, 'targets' => $targets, 'latest' => $this->usage->latest()]);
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
        try {
            $done = $fn($app);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::PAGE, $e);
        } catch (AgentException $e) {
            return $this->redirectWithError(self::PAGE, $e->getMessage());
        }
        return $this->redirectWithSuccess(self::PAGE, $done);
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
