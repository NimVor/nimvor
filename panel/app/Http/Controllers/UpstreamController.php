<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\ServerContext;
use NimVor\Services\UpstreamService;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;
use NimVor\View\View;

/** A reverse-proxy website's pool of backends: how requests are spread, when a failing backend is skipped, and which ones answer now. */
final class UpstreamController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly UpstreamService $upstream,
        private readonly WebsiteRepository $websites,
        private readonly ServerContext $server,
        private readonly \NimVor\Services\WebsiteService $sites,
    ) {
        parent::__construct($view, $session);
    }

    /** @return array<string, mixed>|null */
    private function site(Request $request, string $id): ?array
    {
        $site = $this->websites->find($this->server->id(), (int) $id, $this->user($request));
        return $site !== null && $site['kind'] === 'proxy' ? $site : null;
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Website not found', 'message' => 'This website does not exist, is not a reverse proxy, or you do not have access to it.', 'status' => 404], 404);
    }

    public function show(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        return $this->render('sites/upstream', ['site' => $site, 'tab' => 'upstream', 'pool' => $this->upstream->pool($site), 'active' => $this->upstream->active($site), 'health' => null]);
    }

    public function save(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        $to = '/sites/' . (int) $site['id'] . '/upstream';
        if (!$this->sites->mayRetarget($this->user($request))) {
            return $this->redirectWithError($to, 'Where this website forwards to cannot be changed on your plan.');
        }
        try {
            $message = $this->upstream->save($site, $request->all());
        } catch (ValidationException $e) {
            return $this->backWithErrors($to, $e, $request->all());
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        return $this->redirectWithSuccess($to, $message);
    }

    /** Asks the server which backends answer right now. */
    public function check(Request $request, string $id): Response
    {
        $site = $this->site($request, $id);
        if ($site === null) {
            return $this->notFound();
        }
        try {
            $health = $this->upstream->health($site);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $site['id'] . '/upstream', $e);
        }
        return $this->render('sites/upstream', ['site' => $site, 'tab' => 'upstream', 'pool' => $this->upstream->pool($site), 'active' => $this->upstream->active($site), 'health' => $health]);
    }
}
