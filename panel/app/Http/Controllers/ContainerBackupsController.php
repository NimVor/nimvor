<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\ContainerBackupService;
use NimVor\Services\ContainerCustomerService;
use NimVor\Services\ContainerQuota;
use NimVor\Services\ContainerTenantService;
use NimVor\Services\ServerContext;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers → Account backups: the backups of hosting accounts' applications, to take, restore and delete them when
 * an account needs help. For people who see the whole server only.
 */
final class ContainerBackupsController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly ContainerTenantService $tenants,
        private readonly ContainerCustomerService $containers,
        private readonly ContainerBackupService $backups,
        private readonly ContainerQuota $quota,
        private readonly ServerContext $server,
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
        $held = [];
        $error = null;
        try {
            foreach ($this->backups->all() as $b) {
                $name = (string) $b['app'];
                $held[$name] ??= ['count' => 0, 'bytes' => 0, 'latest' => '', 'owner' => (string) $b['owner']];
                // A record another owner left behind is not this application's.
                if ((string) $b['owner'] === $held[$name]['owner']) {
                    $held[$name]['count']++;
                    $held[$name]['bytes'] += (int) $b['bytes'];
                    $held[$name]['latest'] = max($held[$name]['latest'], (string) $b['at']);
                }
            }
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }
        return $this->render('containers/backups', ['apps' => $this->tenants->all($this->server->id()), 'held' => $held, 'error' => $error]);
    }

    public function show(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, function (array $app): Response {
            $list = [];
            $error = null;
            try {
                $list = $this->backups->list($app);
            } catch (AgentException $e) {
                $error = $e->getMessage();
            }
            return $this->render('containers/my_backups', ['app' => $app, 'backups' => $list, 'error' => $error, 'caps' => $this->quota->backupCaps((int) $app['owner_user_id']), 'admin' => true]);
        });
    }

    public function take(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->done($app, fn () => $this->backups->create($app, 'manual', $this->userId($request)), 'A backup is being made. The application is stopped while it is copied.'));
    }

    public function schedule(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->done($app, fn () => $this->backups->schedule($app, $request->string('every'), (int) $request->input('keep')), 'The schedule was saved.'));
    }

    public function restore(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->done($app, function () use ($request, $app): void {
            if ($request->input('confirm') !== '1') {
                throw new UserFacingException('Tick the box to confirm that the current data is replaced.');
            }
            $this->backups->restore($app, $request->string('file'), $this->userId($request));
        }, 'The backup is being restored.'));
    }

    public function remove(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->done($app, fn () => $this->backups->remove($app, $request->string('file')), 'The backup was deleted.'));
    }

    /** The application as its owner's pages would find it, so that a finished job is taken into account. */
    private function onApp(Request $request, string $id, callable $fn): Response
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $row = ctype_digit($id) ? $this->tenants->find($this->server->id(), (int) $id) : null;
        $app = $row === null ? null : $this->containers->find((int) $row['owner_user_id'], $id);
        if ($app === null) {
            return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That application does not exist.'], 404);
        }
        return $fn($app + ['owner_name' => $row['owner_name']]);
    }

    /** @param array<string, mixed> $app */
    private function done(array $app, callable $fn, string $message): Response
    {
        $page = '/containers/backups/' . (int) $app['id'];
        try {
            $fn();
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($page, $e);
        } catch (AgentException $e) {
            return $this->redirectWithError($page, $e->getMessage());
        }
        return $this->redirectWithSuccess($page, $message);
    }
}
