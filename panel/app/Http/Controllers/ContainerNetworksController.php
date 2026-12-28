<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Support\TableView;
use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\AuditLogger;
use NimVor\Services\ContainerRuntimeContext;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers → Networks: the networks containers talk over. Create bridge networks (optionally internal, with a private
 * subnet), connect and disconnect NimVor's containers, and remove a network no container is attached to. The runtime's own
 * networks are shown and never changed. Networks belong to the whole server, so this is for people with whole-server access.
 */
final class ContainerNetworksController extends Controller
{
    private const PAGE = '/containers/networks';
    private const RUNTIMES = ['docker', 'podman'];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly ContainerRuntimeContext $context,
    ) {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        if (Scope::isAll($this->user($request))) {
            return null;
        }
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Networks belong to the whole server, so they are managed by server administrators.'], 403);
    }

    private function runtime(Request $request): ?string
    {
        $rt = $request->string('runtime');
        return in_array($rt, self::RUNTIMES, true) ? $rt : null;
    }

    /** @return array<string, mixed> */
    private function call(string $action, array $params, int $timeout = 90): array
    {
        return (array) json_decode((string) json_encode($this->agent->call($action, $params, $timeout)), true);
    }

    public function index(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $data = ['runtimes' => [], 'runtime' => null, 'networks' => [], 'containers' => [], 'agentError' => null, 'error' => null];
        try {
            $ctx = $this->context->choose((string) $request->query('runtime', ''));
            $data['runtimes'] = $ctx['runtimes'];
            $data['runtime'] = $ctx['runtime'];
            if ($ctx['runtime'] !== null) {
                $data['networks'] = (array) ($this->call('network.list', ['engine' => $ctx['runtime']])['networks'] ?? []);
                $data['containers'] = array_column((array) ($this->call('container.list', ['engine' => $ctx['runtime']])['containers'] ?? []), 'name');
            }
        } catch (AgentException $e) {
            if ($data['runtimes'] === []) {
                $data['agentError'] = $e;
            } else {
                $data['error'] = $e->getMessage();
            }
        }
        $table = TableView::of(array_map(static fn ($i): array => (array) $i, array_values($data['networks'])), $request, ['name' => static fn (array $r) => (string) ($r['name'] ?? ''), 'used' => static fn (array $r) => count((array) ($r['containers'] ?? []))]);
        $data['networks'] = $table->rows;
        $data['table'] = $table;
        return $this->render('containers/networks', $data);
    }

    public function create(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        $name = trim($request->string('name'));
        if ($rt === null || $name === '') {
            return $this->redirectWithError(self::PAGE, 'Choose a runtime and a network name.');
        }
        $to = self::PAGE . '?runtime=' . $rt;
        try {
            $this->call('network.create', ['engine' => $rt, 'name' => $name, 'subnet' => trim($request->string('subnet')), 'internal' => $request->input('internal') === '1']);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record('network.create', 'network', $name, AuditLogger::SUCCESS, ['runtime' => $rt]);
        return $this->redirectWithSuccess($to, 'The network ' . $name . ' was created.');
    }

    public function attach(Request $request, string $verb): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        $name = trim($request->string('name'));
        $container = trim($request->string('container'));
        $actions = ['connect' => ['network.connect', 'connected to'], 'disconnect' => ['network.disconnect', 'disconnected from']];
        if ($rt === null || $name === '' || $container === '' || !isset($actions[$verb])) {
            return $this->redirectWithError(self::PAGE, 'Choose a network and a container.');
        }
        [$action, $done] = $actions[$verb];
        $to = self::PAGE . '?runtime=' . $rt;
        try {
            $this->call($action, ['engine' => $rt, 'name' => $name, 'container' => $container]);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record($action, 'network', $name, AuditLogger::SUCCESS, ['runtime' => $rt, 'container' => $container]);
        return $this->redirectWithSuccess($to, $container . ' was ' . $done . ' ' . $name . '.');
    }

    public function remove(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $rt = $this->runtime($request);
        $name = trim($request->string('name'));
        if ($rt === null || $name === '') {
            return $this->redirectWithError(self::PAGE, 'Choose a network.');
        }
        $to = self::PAGE . '?runtime=' . $rt;
        try {
            $this->call('network.remove', ['engine' => $rt, 'name' => $name]);
        } catch (UserFacingException $e) {
            $this->audit->record('network.remove', 'network', $name, AuditLogger::FAILURE, ['runtime' => $rt]);
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record('network.remove', 'network', $name, AuditLogger::SUCCESS, ['runtime' => $rt]);
        return $this->redirectWithSuccess($to, 'The network ' . $name . ' was removed.');
    }
}
