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
use NimVor\Services\ServerContext;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Server → Sleep and recovery: whether the computer woke up from sleep, which managed services are failed, and the
 * switch for automatic recovery (off by default; narrow by design, see the agent's recovery package).
 * Server administrators only.
 */
final class RecoveryController extends Controller
{
    private const PAGE = '/server/recovery';

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly ServerContext $server,
    ) {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        if (Scope::isAll($this->user($request))) {
            return null;
        }
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Recovery is for server administrators.'], 403);
    }

    public function show(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $status = [];
        $error = null;
        try {
            $status = (array) json_decode((string) json_encode($this->agent->call('recovery.status', [], 60)), true);
        } catch (AgentException $e) {
            $error = $e;
        }
        return $this->render('server/recovery', ['status' => $status, 'agentError' => $error]);
    }

    public function settings(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $on = $request->input('enabled') === '1';
        try {
            $this->agent->call('recovery.configure', ['enabled' => $on], 60);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        $this->audit->record('recovery.settings', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['enabled' => $on]);
        return $this->redirectWithSuccess(self::PAGE, $on ? 'Automatic recovery is on.' : 'Automatic recovery is off. Nothing is restarted by itself.');
    }

    public function run(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('recovery.run', [], 300)), true);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        $this->audit->record('recovery.run', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['failed' => count((array) ($res['failed'] ?? []))]);
        return $this->redirectWithSuccess(self::PAGE, 'Checked the managed services and restarted the failed ones that qualify.');
    }
}
