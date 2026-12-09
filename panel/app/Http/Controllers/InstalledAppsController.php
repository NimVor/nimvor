<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\InstalledAppsService;
use NimVor\View\View;

/** Websites → Installed applications: everything the installer put on the websites you can see. */
final class InstalledAppsController extends Controller
{
    public function __construct(View $view, SessionInterface $session, private readonly InstalledAppsService $installed)
    {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 80);
        return $this->render('sites/installed_apps', ['rows' => $this->installed->forActor($this->user($request), $q), 'q' => $q]);
    }
}
