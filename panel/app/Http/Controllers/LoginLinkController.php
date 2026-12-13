<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Core\Config;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Security\Csrf;
use NimVor\Services\LoginLinkService;
use NimVor\View\View;

/** The address a one-time sign-in link points to (made through the API, see LoginLinkService). */
final class LoginLinkController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly LoginLinkService $links,
        private readonly Csrf $csrf,
        private readonly Config $config,
    ) {
        parent::__construct($view, $session);
    }

    public function redeem(Request $request, string $token): Response
    {
        /** @var list<string> $proxies */
        $proxies = (array) $this->config->get('security.trusted_proxies', []);
        $to = $this->links->redeem($token, $request->ip($proxies));
        if ($to === null) {
            $this->session->flash('error', 'This sign-in link is not valid any more. Sign in with your username and password, or open the link again from your account.');
            $res = Response::redirect('/login');
        } else {
            $this->csrf->rotate();
            $res = Response::redirect($to);
        }
        // The token is in the address: it must not travel in a Referer header or be kept in a cache.
        return $res->withHeader('Referrer-Policy', 'no-referrer')->withHeader('Cache-Control', 'no-store');
    }
}
