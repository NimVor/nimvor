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
 * Server → Network access: how the panel itself is reached. This computer only (localhost), the local network (LAN), or
 * every address (public). A change is previewed first (nothing happens), then applied by the agent in a fixed order
 * (back up, validate, apply, verify) and undone by the agent when the result is not what was asked for.
 * Server administrators only: a wrong change can lock them out of the panel's address.
 */
final class NetworkModeController extends Controller
{
    private const PAGE = '/server/network';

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
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'Network access is for server administrators.'], 403);
    }

    /** @return array<string, mixed> what the form asked for, as the agent takes it */
    private function wish(Request $request, bool $post): array
    {
        $get = static fn (string $k, string $d = ''): string => $post ? $request->string($k, $d) : (string) $request->query($k, $d);
        $flag = static fn (string $k): bool => $post ? $request->input($k) === '1' : (string) $request->query($k, '') === '1';
        $w = [
            'mode' => $get('mode'),
            'certificate' => $get('certificate', 'keep') === 'local_ca' ? 'local_ca' : 'keep',
            'create_ca' => $flag('create_ca'),
            'manage_firewall' => $flag('manage_firewall'),
            'acknowledge_exposure' => $flag('acknowledge_exposure'),
        ];
        if ($get('interface') !== '') {
            $w['interface'] = $get('interface');
        }
        if ($get('address') !== '') {
            $w['address'] = $get('address');
        }
        if (ctype_digit($get('port'))) {
            $w['port'] = (int) $get('port');
        }
        return $w;
    }

    public function show(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $error = null;
        $status = [];
        $plan = null;
        try {
            $status = (array) json_decode((string) json_encode($this->agent->call('netmode.status', [], 60)), true);
            $wish = $this->wish($request, false);
            if ($wish['mode'] !== '') {
                $plan = (array) json_decode((string) json_encode($this->agent->call('netmode.plan', $wish, 60)), true);
            }
        } catch (AgentException $e) {
            $error = $e;
        }
        $wish ??= ['mode' => ''];
        return $this->render('server/network', [
            'status' => $status, 'plan' => $plan, 'wish' => $wish, 'agentError' => $error,
            'host' => strtolower((string) preg_replace('/:\d+$/', '', $request->header('Host'))),
        ]);
    }

    public function apply(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $wish = $this->wish($request, true);
        $back = self::PAGE . '?' . http_build_query(array_filter($wish, static fn ($v): bool => $v !== '' && $v !== false));
        if ($wish['mode'] === '') {
            return $this->redirectWithError(self::PAGE, 'Choose how the panel is to be reached.');
        }
        if ($request->input('confirm') !== '1') {
            return $this->redirectWithError($back, 'Confirm the change first.');
        }
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('netmode.apply', $wish, 200)), true);
        } catch (UserFacingException $e) {
            $this->audit->record('network.mode', 'server', (string) $this->server->id(), AuditLogger::FAILURE, ['mode' => $wish['mode'], 'error' => $e->getMessage()]);
            return $this->redirectWithFailure($back, $e);
        }
        $this->audit->record('network.mode', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['mode' => $wish['mode'], 'port' => $wish['port'] ?? null, 'interface' => $wish['interface'] ?? null, 'certificate' => $wish['certificate']]);
        $msg = !empty($res['verified']) ? 'The panel is now served ' . $this->label((string) $wish['mode']) . ' and the result was checked.' : 'The change was saved.';
        if (!empty($res['notes'])) {
            $msg .= ' ' . implode(' ', (array) $res['notes']);
        }
        if (!empty($res['urls'])) {
            $msg .= ' Open it at: ' . implode(', ', array_slice((array) $res['urls'], 0, 3)) . '.';
        }
        return $this->redirectWithSuccess(self::PAGE, $msg);
    }

    private function label(string $mode): string
    {
        return ['localhost' => 'to this computer only', 'lan' => 'to this computer and the chosen network', 'public' => 'on every address'][$mode] ?? $mode;
    }
}
