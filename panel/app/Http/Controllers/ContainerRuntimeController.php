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
use NimVor\Services\InstallQueueService;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers → Runtime: which container runtime (Docker, Podman) the server has, its state, and the
 * administrator's controls for it. Server administrators only: a runtime is root-level.
 * Nothing is installed or changed unless the administrator asks; an existing runtime is only detected.
 */
final class ContainerRuntimeController extends Controller
{
    private const PAGE = '/containers/runtime';

    /** @var array<string, string> */
    private const ENGINES = ['docker' => 'Docker', 'podman' => 'Podman'];

    /** @var array<string, array{0: string, 1: string}> verb => agent action, past tense for the flash message */
    private const VERBS = [
        'start' => ['container_runtime.start', 'started'],
        'stop' => ['container_runtime.stop', 'stopped'],
        'restart' => ['container_runtime.restart', 'restarted'],
        'enable' => ['container_runtime.enable', 'set to start at boot'],
        'disable' => ['container_runtime.disable', 'set not to start at boot'],
    ];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly InstallQueueService $queue,
        private readonly \NimVor\Repositories\SettingRepository $settings,
    ) {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        if (Scope::isAll($this->user($request))) {
            return null;
        }
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Container runtimes are managed by server administrators.'], 403);
    }

    public function show(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $runtimes = [];
        $error = null;
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('container_runtime.detect', [], 60)), true);
            $runtimes = array_values(array_filter((array) ($res['runtimes'] ?? []), 'is_array'));
        } catch (AgentException $e) {
            $error = $e;
        }
        return $this->render('containers/runtime', ['runtimes' => $runtimes, 'agentError' => $error, 'engines' => self::ENGINES, 'defaultRuntime' => (string) ($this->settings->all()['containers_default_runtime'] ?? 'docker')]);
    }

    /** The runtime the create wizard starts with. */
    public function setDefault(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $engine = $request->string('engine');
        if (!isset(self::ENGINES[$engine])) {
            return $this->redirectWithError(self::PAGE, 'Choose Docker or Podman.');
        }
        $this->settings->set('containers_default_runtime', $engine, $this->userId($request));
        $this->audit->record('container_runtime.default', 'container_runtime', $engine, AuditLogger::SUCCESS, []);
        return $this->redirectWithSuccess($request->input('back') === 'settings' ? '/containers/settings' : self::PAGE, self::ENGINES[$engine] . ' is now the default runtime.');
    }

    public function install(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $engine = $request->string('engine');
        if (!isset(self::ENGINES[$engine])) {
            return $this->redirectWithError(self::PAGE, 'Choose Docker or Podman.');
        }
        $name = self::ENGINES[$engine];
        $added = $this->queue->add('Install ' . $name, 'container_runtime.install', ['engine' => $engine], $this->userId($request));
        $this->audit->record('container_runtime.install', 'container_runtime', $engine, AuditLogger::SUCCESS, ['queued' => true]);
        return $this->redirectWithSuccess(self::PAGE, $added['duplicate']
            ? 'Installing ' . $name . ' is already in the installation queue.'
            : 'Installing ' . $name . ' was added to the installation queue. It is installed from this system\'s own package repositories.');
    }

    public function control(Request $request, string $verb): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $engine = $request->string('engine');
        if (!isset(self::VERBS[$verb]) || !isset(self::ENGINES[$engine])) {
            return $this->redirectWithError(self::PAGE, 'That is not something NimVor can do with a container runtime.');
        }
        [$action, $done] = self::VERBS[$verb];
        try {
            // Stopping or restarting stops the running containers; the confirmation box said so before this was sent.
            $this->agent->call($action, ['engine' => $engine, 'confirm' => $request->input('confirm') === '1'], 150);
        } catch (UserFacingException $e) {
            $this->audit->record($action, 'container_runtime', $engine, AuditLogger::FAILURE, []);
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        $this->audit->record($action, 'container_runtime', $engine, AuditLogger::SUCCESS, []);
        return $this->redirectWithSuccess(self::PAGE, self::ENGINES[$engine] . ' was ' . $done . '.');
    }
}
