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
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * The local certificate authority (SSL/TLS → Local CA): a private CA for
 * development names, the certificates it signs and whether this server's
 * operating system trusts it. Server administrators only: trusting a CA
 * changes what the whole server accepts. The panel never sees the CA's
 * private key except when an administrator imports one, and it is neither
 * kept nor logged.
 */
final class LocalCaController extends Controller
{
    private const PAGE = '/ssl/local';

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
    ) {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        if (Scope::isAll($this->user($request))) {
            return null;
        }
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'The local CA is for server administrators.'], 403);
    }

    /** @return array<string, mixed>|null */
    private function call(string $action, array $params, ?AgentException &$error): ?array
    {
        try {
            return json_decode((string) json_encode($this->agent->call($action, $params, 60)), true);
        } catch (AgentException $e) {
            $error = $e;
            return null;
        }
    }

    public function show(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $error = null;
        $status = $this->call('localca.status', [], $error) ?? [];
        return $this->render('ssl/localca', ['tab' => 'localca', 'agentError' => $error, 'warnDays' => 30, 'local' => $status]);
    }

    /** Runs a mutating action, audits it (never with key material) and redirects. */
    private function act(Request $request, string $action, array $params, string $success, array $audit = [], int $timeout = 120): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        try {
            $res = (array) $this->agent->call($action, $params, $timeout);
        } catch (UserFacingException $e) {
            $this->audit->record($action, 'server', 'ssl', AuditLogger::FAILURE, $audit + ['error' => $e->getMessage()]);
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        $this->audit->record($action, 'server', 'ssl', AuditLogger::SUCCESS, $audit);
        $note = '';
        if (!empty($res['trust_error'])) {
            $note = ' The system trust store was not updated: ' . (string) $res['trust_error'];
        }
        if (!empty($res['skipped'])) {
            $note .= ' Not reissued (the new CA may not sign these names): ' . implode(', ', (array) $res['skipped']) . '.';
        }
        return $this->redirectWithSuccess(self::PAGE, $success . $note);
    }

    public function create(Request $request): Response
    {
        $params = ['key_type' => $request->string('key_type') ?: 'ecdsa256', 'days' => (int) ($request->string('days') ?: 3650)];
        $params['unrestricted'] = $request->input('unrestricted') === '1';
        $domains = array_values(array_filter(preg_split('/[\s,]+/', strtolower($request->string('permitted'))) ?: []));
        if ($domains !== []) {
            $params['permitted_domains'] = $domains;
        }
        return $this->act($request, 'localca.create', $params, 'The local CA was created. Trust it on this server and in your browser before using its certificates.', ['unrestricted' => $params['unrestricted']]);
    }

    public function rotate(Request $request): Response
    {
        if ($request->string('confirm') !== 'rotate') {
            return $this->redirectWithError(self::PAGE, 'Type "rotate" to replace the CA.');
        }
        return $this->act($request, 'localca.rotate', ['key_type' => $request->string('key_type') ?: 'ecdsa256'], 'The CA was replaced and its certificates were reissued. Browsers and devices must trust the new CA.', [], 180);
    }

    public function import(Request $request): Response
    {
        // The key is passed to the agent and goes nowhere else: not logged, not flashed, not kept.
        return $this->act(
            $request,
            'localca.import',
            ['certificate' => $request->string('certificate'), 'key' => $request->string('key'), 'replace' => $request->input('replace') === '1'],
            'The CA was imported.',
            ['replace' => $request->input('replace') === '1'],
            180,
        );
    }

    public function destroy(Request $request): Response
    {
        if ($request->string('confirm') !== 'delete') {
            return $this->redirectWithError(self::PAGE, 'Type "delete" to delete the CA and all its certificates.');
        }
        return $this->act($request, 'localca.destroy', ['confirm' => 'delete'], 'The local CA and its certificates were deleted.');
    }

    public function issue(Request $request): Response
    {
        $names = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', strtolower($request->string('names'))) ?: [])));
        return $this->act($request, 'localca.issue', ['names' => $names, 'days' => (int) ($request->string('days') ?: 365), 'key_type' => $request->string('key_type') ?: 'ecdsa256', 'label' => $request->string('label')], 'Certificate issued for ' . implode(', ', $names) . '.', ['names' => $names]);
    }

    public function renew(Request $request): Response
    {
        return $this->act($request, 'localca.renew', ['id' => $request->string('id')], 'Certificate renewed.', ['id' => $request->string('id')]);
    }

    public function revoke(Request $request): Response
    {
        return $this->act($request, 'localca.revoke', ['id' => $request->string('id')], 'Certificate revoked and its private key deleted.', ['id' => $request->string('id')]);
    }

    public function deleteCert(Request $request): Response
    {
        return $this->act($request, 'localca.cert_delete', ['id' => $request->string('id')], 'Certificate deleted.', ['id' => $request->string('id')]);
    }

    public function trust(Request $request): Response
    {
        if ($request->input('confirm') !== '1') {
            return $this->redirectWithError(self::PAGE, 'Confirm that this server should trust the CA.');
        }
        return $this->act($request, 'localca.trust_install', ['confirm' => true], 'The CA is now in this server\'s trust store and was verified in the system bundle.');
    }

    public function untrust(Request $request): Response
    {
        return $this->act($request, 'localca.trust_remove', [], 'The CA was removed from this server\'s trust store.');
    }

    /** The CA's public certificate, or one issued certificate (what=cert|chain), as a download. */
    public function download(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $error = null;
        $what = (string) $request->query('what', 'ca');
        if ($what === 'crl') {
            $res = $this->call('localca.crl', [], $error);
            $pem = (string) ($res['crl'] ?? '');
            $file = 'nimvor-local-ca.crl.pem';
        } elseif ($what === 'ca') {
            $res = $this->call('localca.export', [], $error);
            $pem = (string) ($res['certificate'] ?? '');
            $file = 'nimvor-local-ca.crt';
        } else {
            $id = (string) $request->query('id', '');
            $res = $this->call('localca.cert', ['id' => $id], $error);
            $pem = (string) ($what === 'chain' ? ($res['chain'] ?? '') : ($res['certificate'] ?? ''));
            $file = preg_replace('/[^a-z0-9.-]/', '_', $id) . ($what === 'chain' ? '.fullchain.pem' : '.crt');
        }
        if ($pem === '') {
            return $this->redirectWithError(self::PAGE, 'There is nothing to download.');
        }
        return new Response($pem, 200, ['Content-Type' => 'application/x-pem-file', 'Content-Disposition' => 'attachment; filename="' . $file . '"', 'X-Content-Type-Options' => 'nosniff']);
    }
}
