<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\InstallQueueService;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/** The installation queue in the top bar and its window (server administrators). */
final class InstallQueueController extends Controller
{
    public function __construct(View $view, SessionInterface $session, private readonly InstallQueueService $queue)
    {
        parent::__construct($view, $session);
    }

    private function denied(Request $request): ?Response
    {
        return Scope::isAll($this->user($request)) ? null : Response::json(['success' => false, 'error' => ['message' => 'The installation queue is for server administrators.']], 403);
    }

    public function status(Request $request): Response
    {
        return $this->denied($request) ?? Response::json(['success' => true, 'data' => $this->queue->snapshot($request->query('history') === '1')]);
    }

    /** The stored output of a finished task. */
    public function log(Request $request, string $id): Response
    {
        $denied = $this->denied($request);
        if ($denied !== null) {
            return $denied;
        }
        $log = $this->queue->log((int) $id);
        return $log === null ? Response::json(['success' => false, 'error' => ['message' => 'That task is not in the list.']], 404) : Response::json(['success' => true, 'data' => $log]);
    }

    public function retry(Request $request, string $id): Response
    {
        return $this->denied($request) ?? $this->run(fn () => $this->queue->retry((int) $id));
    }

    public function cancel(Request $request, string $id): Response
    {
        return $this->denied($request) ?? $this->run(fn () => $this->queue->cancel((int) $id));
    }

    public function clear(Request $request): Response
    {
        return $this->denied($request) ?? $this->run(fn () => $this->queue->clearFinished());
    }

    private function run(callable $do): Response
    {
        try {
            $do();
        } catch (UserFacingException $e) {
            return Response::json(['success' => false, 'error' => ['message' => $e->getMessage()]], 422);
        }
        return Response::json(['success' => true, 'data' => $this->queue->snapshot()]);
    }
}
