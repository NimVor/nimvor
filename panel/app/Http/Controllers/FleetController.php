<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\FleetService;
use NimVor\View\View;

/** All servers at a glance: status, load, disks, alerts and websites of every server NimVor manages. */
final class FleetController extends Controller
{
    public function __construct(View $view, SessionInterface $session, private readonly FleetService $fleet)
    {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        return $this->render('servers/overview', $this->fleet->overview());
    }

    public function check(Request $request): Response
    {
        $r = $this->fleet->checkAll();
        if ($r['checked'] === 0) {
            return $this->redirectWithSuccess('/servers/overview', 'There are no remote servers to check: this server is the only one.');
        }
        return $r['failed'] === []
            ? $this->redirectWithSuccess('/servers/overview', $r['checked'] . ' server(s) answered.')
            : $this->redirectWithError('/servers/overview', implode(', ', $r['failed']) . ' did not answer; the reason is shown on the server.');
    }
}
