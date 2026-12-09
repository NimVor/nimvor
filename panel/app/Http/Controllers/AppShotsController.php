<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\AppShotsService;
use NimVor\View\View;

/** Serves a screenshot an administrator uploaded for an installer application (to people who may use the installer). */
final class AppShotsController extends Controller
{
    public function __construct(View $view, SessionInterface $session, private readonly AppShotsService $shots)
    {
        parent::__construct($view, $session);
    }

    public function show(Request $request, string $slug, string $file): Response
    {
        $f = $this->shots->find($slug, $file);
        if ($f === null) {
            return Response::html('Not found', 404);
        }
        [$path, $type] = $f;
        return Response::stream(static function () use ($path): void {
            readfile($path);
        }, ['Content-Type' => $type, 'Content-Length' => (string) filesize($path), 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600', 'Content-Security-Policy' => "default-src 'none'"]);
    }
}
