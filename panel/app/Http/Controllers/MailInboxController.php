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
 * Server → Mail inbox: the development mail inbox. Messages are kept by the agent and never delivered. HTML is shown in
 * a frame with a sandbox and its own policy (no scripts, no network, no links out); attachments are always downloads.
 * Server administrators only: a message can hold anything an application sent, a password reset link included.
 */
final class MailInboxController extends Controller
{
    private const PAGE = '/server/mail-inbox';
    private const ID = '/^[0-9]{8}T[0-9]{6}-[0-9a-f]{12}$/';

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
        return $this->render('errors/error', ['title' => 'Access denied', 'message' => 'The mail inbox is for server administrators.'], 403);
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Message not found', 'message' => 'This message is no longer in the inbox.', 'status' => 404], 404);
    }

    /** @return array<string, mixed> */
    private function call(string $action, array $params = []): array
    {
        return (array) json_decode((string) json_encode($this->agent->call($action, $params, 60)), true);
    }

    public function index(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $query = trim((string) $request->query('q', ''));
        $page = max(1, (int) $request->query('page', 1));
        $per = 25;
        $status = $list = [];
        $error = null;
        try {
            $status = $this->call('mailcatch.status');
            $list = $this->call('mailcatch.list', ['query' => $query, 'limit' => $per, 'offset' => ($page - 1) * $per]);
        } catch (AgentException $e) {
            $error = $e;
        }
        return $this->render('server/mail_inbox', ['status' => $status, 'list' => $list, 'q' => $query, 'page' => $page, 'per' => $per, 'message' => null, 'agentError' => $error]);
    }

    public function show(Request $request, string $id): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        if (preg_match(self::ID, $id) !== 1) {
            return $this->notFound();
        }
        try {
            $message = $this->call('mailcatch.get', ['id' => $id]);
            $status = $this->call('mailcatch.status');
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        return $this->render('server/mail_inbox', ['status' => $status, 'list' => [], 'q' => '', 'page' => 1, 'per' => 25, 'message' => $message, 'agentError' => null]);
    }

    /** The HTML body, for the sandboxed frame: no scripts, no requests, no links out, same-origin framing only. */
    public function html(Request $request, string $id): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        if (preg_match(self::ID, $id) !== 1) {
            return $this->notFound();
        }
        try {
            $m = $this->call('mailcatch.get', ['id' => $id]);
        } catch (UserFacingException) {
            return $this->notFound();
        }
        $body = (string) ($m['html'] ?? '');
        return new Response($body === '' ? '<p>This message has no HTML part.</p>' : $body, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; sandbox; frame-ancestors 'self'; base-uri 'none'; form-action 'none'",
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function attachment(Request $request, string $id, string $index): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        if (preg_match(self::ID, $id) !== 1 || !ctype_digit($index)) {
            return $this->notFound();
        }
        try {
            $a = $this->call('mailcatch.attachment', ['id' => $id, 'index' => (int) $index]);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::PAGE . '/' . $id, $e);
        }
        return $this->download((string) ($a['name'] ?? 'attachment'), (string) base64_decode((string) ($a['data'] ?? ''), true));
    }

    public function raw(Request $request, string $id): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        if (preg_match(self::ID, $id) !== 1) {
            return $this->notFound();
        }
        try {
            $a = $this->call('mailcatch.raw', ['id' => $id]);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        return $this->download($id . '.eml', (string) base64_decode((string) ($a['data'] ?? ''), true));
    }

    /** Always a download, never shown by the browser, whatever the content claims to be. */
    private function download(string $name, string $data): Response
    {
        $safe = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?: 'attachment';
        return new Response($data, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $safe . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function settings(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $in = ['enabled' => $request->input('enabled') === '1'];
        $port = trim($request->string('port', ''));
        if ($port !== '') {
            if (!ctype_digit($port)) {
                return $this->redirectWithError(self::PAGE, 'The port must be a number from 1024 to 65535.');
            }
            $in['port'] = (int) $port;
        }
        foreach (['max_messages', 'max_mb'] as $k) {
            $v = trim($request->string($k, ''));
            if ($v !== '' && ctype_digit($v)) {
                $in[$k] = (int) $v;
            }
        }
        try {
            $this->call('mailcatch.configure', $in);
        } catch (UserFacingException $e) {
            $this->audit->record('mailinbox.settings', 'server', (string) $this->server->id(), AuditLogger::FAILURE, ['error' => $e->getMessage()]);
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        $this->audit->record('mailinbox.settings', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['enabled' => $in['enabled'], 'port' => $in['port'] ?? null]);
        return $this->redirectWithSuccess(self::PAGE, $in['enabled'] ? 'The mail inbox is on. Messages sent to it are kept here and never delivered.' : 'The mail inbox is off.');
    }

    public function delete(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        $id = $request->string('id', '');
        if (preg_match(self::ID, $id) !== 1) {
            return $this->notFound();
        }
        try {
            $this->call('mailcatch.delete', ['id' => $id]);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        return $this->redirectWithSuccess(self::PAGE, 'The message was deleted.');
    }

    public function clear(Request $request): Response
    {
        if ($r = $this->denied($request)) {
            return $r;
        }
        try {
            $res = $this->call('mailcatch.clear');
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure(self::PAGE, $e);
        }
        $this->audit->record('mailinbox.clear', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['deleted' => (int) ($res['deleted'] ?? 0)]);
        return $this->redirectWithSuccess(self::PAGE, 'The inbox was emptied (' . (int) ($res['deleted'] ?? 0) . ' messages).');
    }
}
