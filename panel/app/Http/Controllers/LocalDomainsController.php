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
 * Server → Local domains: names such as project.test that resolve on this computer. Previewed first, then added by the
 * agent (hosts file for an exact name, dnsmasq for a wildcard) and checked; removing one touches only that name.
 * Server administrators only.
 */
final class LocalDomainsController extends Controller
{
    private const PAGE = '/server/local-domains';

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
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Local domains are for server administrators.'], 403);
    }

    /** @return array<string, mixed> */
    private function wish(Request $request, bool $post): array
    {
        $get = static fn (string $k): string => trim($post ? $request->string($k, '') : (string) $request->query($k, ''));
        $flag = static fn (string $k): bool => $post ? $request->input($k) === '1' : (string) $request->query($k, '') === '1';
        $w = ['name' => strtolower($get('name')), 'wildcard' => $flag('wildcard'), 'allow_custom' => $flag('allow_custom')];
        if ($get('address') !== '') {
            $w['address'] = $get('address');
        }
        return $w;
    }

    public function show(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $status = [];
        $plan = null;
        $error = null;
        $planError = null;
        $wish = $this->wish($request, false);
        try {
            $status = (array) json_decode((string) json_encode($this->agent->call('localdns.status', [], 60)), true);
            if ($wish['name'] !== '') {
                $plan = (array) json_decode((string) json_encode($this->agent->call('localdns.plan', $wish, 60)), true);
            }
        } catch (UserFacingException $e) {
            if ($status !== []) {
                $planError = $e->getMessage();
            } elseif ($e instanceof AgentException) {
                $error = $e;
            } else {
                $planError = $e->getMessage();
            }
        }
        return $this->render('server/local_domains', ['status' => $status, 'plan' => $plan, 'planError' => $planError, 'wish' => $wish, 'agentError' => $error]);
    }

    public function add(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $wish = $this->wish($request, true);
        $back = self::PAGE . '?' . http_build_query(array_filter($wish, static fn ($v): bool => $v !== '' && $v !== false));
        if ($wish['name'] === '') {
            return $this->redirectWithError(self::PAGE, 'Enter a name such as project.test.');
        }
        if ($request->input('confirm') !== '1') {
            return $this->redirectWithError($back, 'Confirm the change first.');
        }
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('localdns.add', $wish, 90)), true);
        } catch (UserFacingException $e) {
            $this->audit->record('localdomain.add', 'server', (string) $this->server->id(), AuditLogger::FAILURE, ['name' => $wish['name'], 'error' => $e->getMessage()]);
            return $this->redirectWithFailure($back, $e);
        }
        $this->audit->record('localdomain.add', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['name' => $wish['name'], 'wildcard' => $wish['wildcard']]);
        return $this->redirectWithSuccess(self::PAGE, implode(' ', (array) ($res['notes'] ?? ['The name was added.'])));
    }

    public function remove(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $name = strtolower(trim($request->string('name', '')));
        try {
            $this->agent->call('localdns.remove', ['name' => $name], 90);
        } catch (UserFacingException $e) {
            $this->audit->record('localdomain.remove', 'server', (string) $this->server->id(), AuditLogger::FAILURE, ['name' => $name, 'error' => $e->getMessage()]);
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        $this->audit->record('localdomain.remove', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['name' => $name]);
        return $this->redirectWithSuccess(self::PAGE, $name . ' was removed. Other names and websites were not touched.');
    }

    public function certificate(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $name = strtolower(trim($request->string('name', '')));
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('localdns.certificate', ['name' => $name, 'create_ca' => $request->input('create_ca') === '1'], 90)), true);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        $this->audit->record('localdomain.certificate', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['name' => $name]);
        return $this->redirectWithSuccess(self::PAGE, 'A certificate from the local CA covers ' . implode(', ', (array) ($res['names'] ?? [$name])) . '. Choose it for a website under SSL/TLS.');
    }
}
