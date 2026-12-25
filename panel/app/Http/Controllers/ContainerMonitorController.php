<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\AuditLogRepository;
use NimVor\Repositories\ComposeAppRepository;
use NimVor\Repositories\ContainerRepository;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\View\View;

/**
 * Containers: what is running and how hard it works (overview, per-container figures), the live and downloadable
 * log, and the history of what was done. Everything here only reads; the agent only ever answers about
 * containers carrying NimVor's label, and every request is checked against who owns the container.
 */
final class ContainerMonitorController extends Controller
{
    private const RUNTIMES = ['docker', 'podman'];
    private const TAIL_MAX = 2000;
    /** The same shape the agent accepts: a period such as 10m, or a time exactly as the log prints it. */
    private const SINCE = '/^([0-9]{1,5}[smhd]|[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,9})?Z)$/';
    private const HISTORY_JOBS = ['container', 'compose', 'image', 'volume'];
    private const HISTORY_AUDIT = ['container.', 'compose.', 'image.', 'volume.', 'network.', 'container_runtime.'];
    private const PER_PAGE = 25;

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly ServerContext $server,
        private readonly ContainerRepository $containers,
        private readonly ComposeAppRepository $apps,
        private readonly JobTracker $jobs,
        private readonly AuditLogRepository $audit,
    ) {
        parent::__construct($view, $session);
    }

    private function ownerFilter(Request $request): ?int
    {
        return Scope::isAll($this->user($request)) ? null : $this->userId($request);
    }

    /** @return array<string, mixed> */
    private function call(string $action, array $params, int $timeout = 30): array
    {
        return (array) json_decode((string) json_encode($this->agent->call($action, $params, $timeout)), true);
    }

    /** @return array<string, mixed>|null */
    private function mineContainer(Request $request, string $id): ?array
    {
        $row = ctype_digit($id) ? $this->containers->find($this->server->id(), (int) $id) : null;
        if ($row === null || ($this->ownerFilter($request) !== null && (int) $row['owner_user_id'] !== $this->userId($request))) {
            return null;
        }
        return $row;
    }

    /** @return array<string, mixed>|null */
    private function mineApp(Request $request, string $id): ?array
    {
        $row = ctype_digit($id) ? $this->apps->find($this->server->id(), (int) $id) : null;
        if ($row === null || ($this->ownerFilter($request) !== null && (int) $row['owner_user_id'] !== $this->userId($request))) {
            return null;
        }
        return $row;
    }

    private function fail(string $message, int $status): Response
    {
        return Response::json(['success' => false, 'error' => ['message' => $message]], $status);
    }

    /** Overview of every runtime: an HTML fragment the page loads into itself and refreshes. */
    public function overview(Request $request): Response
    {
        if ($this->ownerFilter($request) !== null) {
            return Response::html('', 403);
        }
        $runtimes = [];
        foreach (self::RUNTIMES as $rt) {
            try {
                $runtimes[$rt] = $this->call('container.overview', ['engine' => $rt]);
            } catch (AgentException $e) {
                $runtimes[$rt] = ['error' => $e->getMessage()];
            }
        }
        return Response::html($this->view->render('containers/_overview', ['runtimes' => $runtimes, 'apps' => count($this->apps->visible($this->server->id(), null))], null));
    }

    public function stats(Request $request, string $id): Response
    {
        $row = $this->mineContainer($request, $id);
        if ($row === null) {
            return $this->fail('That container does not exist.', 404);
        }
        try {
            $res = $this->call('container.stats', ['engine' => $row['runtime'], 'name' => $row['name']]);
        } catch (AgentException $e) {
            return $this->fail($e->getMessage(), 502);
        }
        $stat = $res['stats'][0] ?? null;
        return Response::json(['success' => true, 'data' => ['running' => $stat !== null, 'stats' => $stat]]);
    }

    /** @return array{0: int, 1: string}|null tail and since, null when the request is not acceptable */
    private function logParams(Request $request): ?array
    {
        $tail = (string) $request->query('tail', '200');
        $since = (string) $request->query('since', '');
        if (!ctype_digit($tail) || $tail === '' || ($since !== '' && preg_match(self::SINCE, $since) !== 1)) {
            return null;
        }
        return [max(10, min(self::TAIL_MAX, (int) $tail)), $since];
    }

    /** @return array{0: string, 1: array<string, mixed>}|null the agent action, its parameters, and the label */
    private function logCall(Request $request, string $kind, string $id): ?array
    {
        $params = $this->logParams($request);
        if ($params === null) {
            return null;
        }
        [$tail, $since] = $params;
        if ($kind === 'compose') {
            $row = $this->mineApp($request, $id);
            if ($row === null) {
                return null;
            }
            $service = (string) $request->query('service', '');
            return ['compose.logs', ['name' => $row['name'], 'service' => $service, 'tail' => $tail, 'since' => $since], (string) $row['name']];
        }
        $row = $this->mineContainer($request, $id);
        if ($row === null) {
            return null;
        }
        return ['container.logs', ['engine' => $row['runtime'], 'name' => $row['name'], 'tail' => $tail, 'since' => $since], (string) $row['name']];
    }

    private function logs(Request $request, string $kind, string $id): Response
    {
        $call = $this->logCall($request, $kind, $id);
        if ($call === null) {
            return $this->fail('That log could not be found, or the period is not valid.', 404);
        }
        try {
            $res = $this->call($call[0], $call[1], 60);
        } catch (AgentException $e) {
            return $this->fail($e->getMessage(), 502);
        }
        $log = (string) ($res['log'] ?? '');
        return Response::json(['success' => true, 'data' => ['log' => $log, 'at' => (string) ($res['at'] ?? '')]]);
    }

    public function containerLogs(Request $request, string $id): Response
    {
        return $this->logs($request, 'container', $id);
    }

    public function composeLogs(Request $request, string $id): Response
    {
        return $this->logs($request, 'compose', $id);
    }

    private function download(Request $request, string $kind, string $id): Response
    {
        $call = $this->logCall($request, $kind, $id);
        if ($call === null) {
            return Response::html('Not found', 404);
        }
        try {
            $res = $this->call($call[0], $call[1], 60);
        } catch (AgentException $e) {
            return Response::html('The log could not be read: ' . $e->getMessage(), 502);
        }
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $call[2]) . '-' . gmdate('Ymd-His') . '.log';
        return (new Response((string) ($res['log'] ?? ''), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]));
    }

    public function containerLogDownload(Request $request, string $id): Response
    {
        return $this->download($request, 'container', $id);
    }

    public function composeLogDownload(Request $request, string $id): Response
    {
        return $this->download($request, 'compose', $id);
    }

    /** What was done: the jobs NimVor started and the audit trail of the container features. */
    public function history(Request $request): Response
    {
        $own = $this->ownerFilter($request);
        $jobs = $this->jobs->recentOfTypes(self::HISTORY_JOBS, $own, 30);
        $page = max(1, (int) $request->query('page', '1'));
        $filters = ['action' => '', 'result' => '', 'user' => '', 'q' => ''];
        $result = (string) $request->query('result', '');
        if (in_array($result, ['success', 'failure', 'denied'], true)) {
            $filters['result'] = $result;
        }
        $events = $this->events($filters, $own === null ? null : (string) ($this->user($request)['username'] ?? ''), $page);
        $pages = max(1, (int) ceil($events['total'] / self::PER_PAGE));
        return $this->render('containers/history', ['jobs' => $jobs, 'events' => $events['rows'], 'total' => $events['total'], 'page' => min($page, $pages), 'pages' => $pages, 'result' => $filters['result']]);
    }

    /**
     * Audit rows of the container features. The audit table is searched by action prefix, so one search per prefix
     * is merged (newest first); a user without the all-scope sees only their own actions.
     *
     * @param array{action: string, result: string, user: string, q: string} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    private function events(array $filters, ?string $ownUsername, int $page): array
    {
        $rows = [];
        $total = 0;
        $limit = $page * self::PER_PAGE;
        foreach (self::HISTORY_AUDIT as $prefix) {
            $f = $filters;
            $f['action'] = $prefix;
            if ($ownUsername !== null) {
                $f['user'] = $ownUsername;
            }
            $res = $this->audit->search($f, 1, $limit);
            $total += $res['total'];
            array_push($rows, ...$res['rows']);
        }
        usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
        return ['rows' => array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE), 'total' => $total];
    }
}
