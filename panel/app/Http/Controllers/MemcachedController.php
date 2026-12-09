<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\AuditLogger;
use NimVor\Services\JobTracker;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

final class MemcachedController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly JobTracker $jobs,
        private readonly \NimVor\Services\InstallQueueService $queue,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $status = null;
        $error = null;
        try {
            $status = (array) $this->agent->call('memcached.status');
        } catch (AgentException $e) {
            $error = $e;
        }
        return $this->render('memcached/index', ['status' => $status, 'agentError' => $error]);
    }

    /** @param callable(): (string|array{0: string, 1: string}) $fn */
    private function act(callable $fn): Response
    {
        try {
            $res = $fn();
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/memcached', $e);
        }
        if (is_array($res)) {
            $this->flashJob($res[1]);
            $res = $res[0];
        }
        return $this->redirectWithSuccess('/memcached', $res);
    }

    public function configure(Request $request): Response
    {
        return $this->act(function () use ($request): string {
            $listen = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $request->string('listen')) ?: [])));
            $params = [
                'memory_mb' => (int) $request->input('memory_mb', 64),
                'max_conns' => (int) $request->input('max_conns', 1024),
                'listen' => $listen,
                'confirm_edit_package_config' => $request->input('confirm') === '1',
            ];
            $this->agent->call('memcached.configure', $params);
            $this->audit->record('memcached.configure', 'server', 'memcached', AuditLogger::SUCCESS, $params);
            return 'Memcached restarted with the new settings.';
        });
    }

    public function flush(Request $request): Response
    {
        return $this->act(function () use ($request): string {
            if (strtolower(trim($request->string('confirm'))) !== 'flush') {
                throw new UserFacingException('Type "flush" to confirm.');
            }
            $this->agent->call('memcached.flush', ['confirm' => 'flush']);
            $this->audit->record('memcached.flush', 'server', 'memcached', AuditLogger::SUCCESS);
            return 'All Memcached items were removed.';
        });
    }

    public function install(Request $request): Response
    {
        return $this->act(function () use ($request): string {
            $added = $this->queue->add('Install memcached', 'packages.install', ['name' => 'memcached'], $this->userId($request));
            $this->audit->record('packages.install', 'server', 'memcached', AuditLogger::SUCCESS, ['name' => 'memcached', 'queued' => true]);
            return $added['duplicate'] ? 'Installing Memcached is already in the installation queue.' : 'Installing Memcached was added to the installation queue.';
        });
    }

    public function restart(Request $request): Response
    {
        return $this->act(function (): string {
            $this->agent->call('services.control', ['unit' => 'memcached.service', 'op' => 'restart']);
            $this->audit->record('services.restart', 'service', 'memcached.service', AuditLogger::SUCCESS);
            return 'Memcached restarted.';
        });
    }
}
