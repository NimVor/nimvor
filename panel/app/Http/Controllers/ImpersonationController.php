<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\ImpersonationService;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/** "Sign in as": an account, or the owner of a website, and the way back. */
final class ImpersonationController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly ImpersonationService $impersonation,
    ) {
        parent::__construct($view, $session);
    }

    /** Signs in as an account and opens its dashboard. */
    public function asUser(Request $request, string $id): Response
    {
        try {
            $target = $this->impersonation->start($this->user($request), (int) $id);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/users', $e);
        }
        return $this->redirectWithSuccess('/', 'You are signed in as ' . $target['username'] . '. Use “Return to my account” at the top when you are done.');
    }

    /** Signs in as the owner of a website and opens it. */
    public function asSiteOwner(Request $request, string $id): Response
    {
        $actor = $this->user($request);
        try {
            $found = $this->impersonation->ownerOf($actor, (int) $id);
            $target = $this->impersonation->start($actor, $found['owner']);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/sites/' . (int) $id, $e);
        }
        return $this->redirectWithSuccess('/sites/' . (int) $id, 'You are signed in as ' . $target['username'] . ', the owner of ' . $found['site']['domain'] . '. Use “Return to my account” at the top when you are done.');
    }

    /** Back to the person's own account. */
    public function stop(Request $request): Response
    {
        $borrowed = $this->impersonation->stop();
        if ($borrowed === null) {
            return Response::redirect('/');
        }
        $back = (int) ($borrowed['parent_id'] ?? 0) > 0 || ($borrowed['role_scope'] ?? '') === 'own' ? '/users/' . (int) $borrowed['id'] . '/edit' : '/users';
        return $this->redirectWithSuccess($back, 'You are back in your own account.');
    }
}
