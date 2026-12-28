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
    use ContainerBackupDownload;

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly ContainerTenantService $tenants,
        private readonly ContainerCustomerService $containers,
        private readonly ContainerBackupService $backups,
        private readonly ContainerQuota $quota,
        private readonly ServerContext $server,
        private readonly \NimVor\Services\ContainerBackupCopies $copies,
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
                $held[$name] ??= ['count' => 0, 'bytes' => 0, 'latest' => '', 'owner' => (string) $b['owner'], 'failed' => 0];
                // A record another owner left behind is not this application's.
                if ((string) $b['owner'] === $held[$name]['owner']) {
                    $held[$name]['count']++;
                    $held[$name]['failed'] += count(array_filter((array) ($b['copies'] ?? []), static fn (array $c): bool => !empty($c['error']))) > 0 ? 1 : 0;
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
        return $this->onApp($request, $id, function (array $app) use ($request): Response {
            $list = [];
            $error = null;
            try {
                $list = $this->backups->list($app);
            } catch (AgentException $e) {
                $error = $e->getMessage();
            }
            $copying = $this->copies->destinations() !== [];
            return $this->render('containers/my_backups', [
                'app' => $app, 'backups' => $list, 'error' => $error, 'caps' => $this->quota->backupCaps((int) $app['owner_user_id']), 'admin' => true,
                'copying' => $copying, 'remote' => $copying && $request->query('remote') === '1' ? $this->backups->onlyRemote($app, $list) : null,
                'may' => ['download' => true, 'delete' => true],
            ]);
        });
    }

    /** The Backups tab of an application's dashboard. */
    public function fragment(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, function (array $app) use ($request): Response {
            $list = [];
            $error = null;
            try {
                $list = $this->backups->list($app);
            } catch (AgentException $e) {
                $error = $e->getMessage();
            }
            if ($request->query('brief') === '1') {
                return Response::html($this->view->render('containers/_backups_brief', ['backups' => array_slice($list, 0, 3), 'error' => $error], null));
            }
            return Response::html($this->view->render('containers/_backups', [
                'app' => $app, 'backups' => $list, 'error' => $error, 'caps' => $this->quota->backupCaps((int) $app['owner_user_id']), 'admin' => true,
                'copying' => $this->copies->destinations() !== [], 'remote' => null, 'may' => ['download' => true, 'delete' => true], 'embedded' => true,
            ], null));
        });
    }

    public function take(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->done($app, fn () => $this->backups->create($app, 'manual', $this->userId($request)), 'A backup is being made. The application is stopped while it is copied.', $request->input('back') === 'app'));
    }

    public function schedule(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->done($app, fn () => $this->backups->schedule($app, $request->string('every'), (int) $request->input('keep')), 'The schedule was saved.', $request->input('back') === 'app'));
    }

    public function restore(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->done($app, function () use ($request, $app): void {
            if ($request->input('confirm') !== '1') {
                throw new UserFacingException('Tick the box to confirm that the current data is replaced.');
            }
            $from = (int) $request->input('storage_id');
            $this->backups->restore($app, $request->string('file'), $this->userId($request), $from > 0 ? $from : null);
        }, 'The backup is being restored.', $request->input('back') === 'app'));
    }

    public function remove(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->done($app, fn () => $this->backups->remove($app, $request->string('file')), 'The backup was deleted.', $request->input('back') === 'app'));
    }

    public function copy(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->done($app, fn () => $this->backups->push($app, $request->string('file'), $this->userId($request)), 'The copy is being made and checked.', $request->input('back') === 'app'));
    }

    public function download(Request $request, string $id): Response
    {
        return $this->onApp($request, $id, fn (array $app) => $this->sendBackup($this->backups, $app, (string) $request->query('file', ''), '/containers/backups/' . (int) $app['id']));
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
    private function done(array $app, callable $fn, string $message, bool $fromApp = false): Response
    {
        // Sent from the Backups tab of the application's dashboard: go back to it.
        $page = $fromApp ? '/containers/compose/' . (int) $app['id'] . '#backups' : '/containers/backups/' . (int) $app['id'];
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
