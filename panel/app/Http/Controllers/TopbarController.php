<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\AuditLogger;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\Services\UpdateCheckService;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * The top bar's server tools for administrators: the load (refreshed while
 * a page is open), restarting every service at once, and updating NimVor.
 */
final class TopbarController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly JobTracker $jobs,
        private readonly ServerContext $server,
        private readonly UpdateCheckService $updates,
    ) {
        parent::__construct($view, $session);
    }

    private function admin(Request $request): bool
    {
        return Scope::isAll($this->user($request));
    }

    /** Load averages (and whether an update is available), polled by the top bar. */
    public function status(Request $request): Response
    {
        if (!$this->admin($request)) {
            return Response::json(['success' => false], 403);
        }
        try {
            $st = (array) $this->agent->call('agent.status', [], 10);
        } catch (AgentException $e) {
            return Response::json(['success' => false, 'error' => $e->toArray()], 503);
        }
        return Response::json(['success' => true, 'load' => $st['load'] ?? null, 'update' => $this->updates->available()]);
    }

    /** Restart every running service NimVor manages, then the agent and the panel. */
    public function restartAll(Request $request): Response
    {
        $back = \NimVor\Http\Middleware\Authenticate::safePath($request->header('Referer'));
        if (!$this->admin($request)) {
            return $this->redirectWithError($back, 'Only server administrators can restart every service.');
        }
        try {
            $res = (array) $this->agent->call('services.restart_all');
        } catch (UserFacingException $e) {
            $this->audit->record('services.restart_all', 'server', (string) $this->server->id(), AuditLogger::FAILURE, ['error' => $e->getMessage()]);
            return $this->redirectWithFailure($back, $e);
        }
        $this->jobs->track((string) $res['job_id'], 'Restart all services', 'server', (string) $this->server->id(), $this->userId($request));
        $this->audit->record('services.restart_all', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['services' => $res['services'] ?? []]);
        $this->flashJob((string) $res['job_id']);
        return $this->redirectWithSuccess($back, 'Restarting ' . count((array) ($res['services'] ?? [])) . ' services; the panel restarts last, so this page may not answer for a few seconds.');
    }

    /** The NimVor update page: installed and newest version, the last update's output. */
    public function update(Request $request): Response
    {
        if (!$this->admin($request)) {
            return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Updating NimVor is for server administrators.', 'status' => 403], 403);
        }
        $status = null;
        $error = null;
        try {
            $status = (array) json_decode((string) json_encode($this->agent->call('nimvor.update_status')), true);
        } catch (AgentException $e) {
            $error = $e;
        }
        if ($request->wantsJson()) {
            return $error === null ? Response::json(['success' => true, 'running' => !empty($status['running']), 'log' => (string) ($status['log'] ?? ''), 'result' => (string) ($status['last_result'] ?? '')])
                : Response::json(['success' => false, 'error' => $error->toArray()], 503);
        }
        return $this->render('server/update', ['status' => $status, 'check' => $this->updates->cached(), 'agentError' => $error]);
    }

    /**
     * The update window's data: the installed and the newest version, whether an update can be started here, and the running update's output.
     * "refresh" looks the newest version up now; otherwise the stored answer is used (and renewed when it is old).
     */
    public function updateStatus(Request $request): Response
    {
        if (!$this->admin($request)) {
            return Response::json(['success' => false, 'error' => ['message' => 'Updating NimVor is for server administrators.']], 403);
        }
        $check = $request->query('refresh') === '1' || $this->updates->due() || $this->updates->stale() ? $this->updates->check() : ($this->updates->cached() ?? $this->updates->check());
        $st = [];
        try {
            $st = (array) json_decode((string) json_encode($this->agent->call('nimvor.update_status')), true);
        } catch (AgentException) {
            // The window still shows the stored answer; running/log stay empty.
        }
        return Response::json(['success' => true, 'data' => [
            'version' => (string) ($this->view->shared('app_version') ?? ''),
            'state' => (string) ($check['state'] ?? 'unknown'), 'available' => !empty($check['available']),
            'current' => (string) ($check['current'] ?? ''), 'latest' => (string) ($check['latest'] ?? ''), 'current_version' => (string) ($check['current_version'] ?? ''), 'latest_version' => (string) ($check['latest_version'] ?? ''), 'branch' => (string) ($check['branch'] ?? ''),
            'checked_at' => (int) ($check['checked_at'] ?? 0), 'reason' => (string) ($check['reason'] ?? ''),
            'updatable' => !empty($st['updatable'] ?? $check['updatable'] ?? false), 'command' => (string) ($check['command'] ?? ($st['command'] ?? '')),
            'running' => !empty($st['running']), 'log' => (string) ($st['log'] ?? ''), 'result' => (string) ($st['last_result'] ?? ''),
            'can_undo' => !empty($st['can_undo']), 'snapshot' => (array) (((array) ($st['snapshots'] ?? []))[0] ?? []),
        ]]);
    }

    public function updateCheck(Request $request): Response
    {
        if (!$this->admin($request)) {
            return $this->redirectWithError('/nimvor/update', 'Updating NimVor is for server administrators.');
        }
        $c = $this->updates->check();
        return !empty($c['available']) ? $this->redirectWithSuccess('/nimvor/update', 'A newer version of NimVor is available.')
            : ($c['state'] === 'current' ? $this->redirectWithSuccess('/nimvor/update', 'NimVor is up to date.') : $this->redirectWithError('/nimvor/update', 'The newest version could not be looked up. ' . (string) $c['reason']));
    }

    public function updateStart(Request $request): Response
    {
        if (!$this->admin($request)) {
            return $request->wantsJson() ? Response::json(['success' => false, 'error' => ['message' => 'Updating NimVor is for server administrators.']], 403) : $this->redirectWithError('/nimvor/update', 'Updating NimVor is for server administrators.');
        }
        try {
            $this->agent->call('nimvor.update', [], 30);
        } catch (UserFacingException $e) {
            $this->audit->record('nimvor.update', 'server', (string) $this->server->id(), AuditLogger::FAILURE, ['error' => $e->getMessage()]);
            return $request->wantsJson() ? Response::json(['success' => false, 'error' => ['message' => $e->getMessage()]], 422) : $this->redirectWithFailure('/nimvor/update', $e);
        }
        $this->audit->record('nimvor.update', 'server', (string) $this->server->id());
        if ($request->wantsJson()) {
            return Response::json(['success' => true]);
        }
        return $this->redirectWithSuccess('/nimvor/update', 'The update is running. The panel restarts during it; this page follows its progress.');
    }

    /** Undo the last update: the version, configuration and database as the backup taken before it has them. */
    public function updateUndo(Request $request): Response
    {
        $json = $request->wantsJson();
        if (!$this->admin($request)) {
            return $json ? Response::json(['success' => false, 'error' => ['message' => 'Updating NimVor is for server administrators.']], 403) : $this->redirectWithError('/nimvor/update', 'Updating NimVor is for server administrators.');
        }
        try {
            $this->agent->call('nimvor.rollback', [], 30);
        } catch (UserFacingException $e) {
            $this->audit->record('nimvor.rollback', 'server', (string) $this->server->id(), AuditLogger::FAILURE, ['error' => $e->getMessage()]);
            return $json ? Response::json(['success' => false, 'error' => ['message' => $e->getMessage()]], 422) : $this->redirectWithFailure('/nimvor/update', $e);
        }
        $this->audit->record('nimvor.rollback', 'server', (string) $this->server->id());
        return $json ? Response::json(['success' => true]) : $this->redirectWithSuccess('/nimvor/update', 'The previous version is being restored. The panel restarts during it; this page follows its progress.');
    }
}
