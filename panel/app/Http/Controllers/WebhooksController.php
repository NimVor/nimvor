<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\AuditLogger;
use NimVor\Services\WebhookService;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/** Administration → Webhooks: where account events are sent (billing systems and other automation). Administrators only. */
final class WebhooksController extends Controller
{
    public function __construct(View $view, SessionInterface $session, private readonly WebhookService $hooks, private readonly AuditLogger $audit)
    {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        return $this->render('webhooks/index', [
            'endpoints' => $this->hooks->endpoints(), 'deliveries' => $this->hooks->recentDeliveries(),
            'events' => WebhookService::EVENTS, 'secret' => $this->session->pullFlash('webhook_secret'),
        ]);
    }

    public function store(Request $request): Response
    {
        try {
            $r = $this->hooks->addEndpoint(trim((string) $request->input('url')), array_map('strval', (array) $request->input('events', [])), $this->userId($request));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/webhooks', $e);
        }
        $this->audit->record('webhook.create', 'webhook', (string) $r['id'], AuditLogger::SUCCESS, ['url' => (string) $request->input('url')]);
        $this->session->flash('webhook_secret', ['id' => $r['id'], 'secret' => $r['secret']]);
        return $this->redirectWithSuccess('/webhooks', 'Webhook address added. Copy its secret now: it is shown only once.');
    }

    public function delete(Request $request, string $id): Response
    {
        $this->hooks->deleteEndpoint((int) $id);
        $this->audit->record('webhook.delete', 'webhook', $id);
        return $this->redirectWithSuccess('/webhooks', 'Webhook address removed.');
    }

    public function toggle(Request $request, string $id): Response
    {
        $on = $request->input('on') === '1';
        $this->hooks->setActive((int) $id, $on);
        $this->audit->record($on ? 'webhook.enable' : 'webhook.disable', 'webhook', $id);
        return $this->redirectWithSuccess('/webhooks', 'Webhook address turned ' . ($on ? 'on' : 'off') . '.');
    }

    public function test(Request $request, string $id): Response
    {
        try {
            $this->hooks->test((int) $id);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/webhooks', $e);
        }
        return $this->redirectWithSuccess('/webhooks', 'A test event is queued; it is sent within a minute.');
    }
}
