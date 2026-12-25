<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\ContainerRepository;
use NimVor\Services\AuditLogger;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers: list, create, inspect, start/stop/restart/pause/rename/remove, and read the log of containers
 * created through NimVor. The runtime keeps the container; the panel keeps who owns it. Every request is checked
 * against that ownership, and the agent only ever touches containers carrying NimVor's label. Environment values
 * go to the agent once, at creation, and are never stored, shown or written to the audit log (names only).
 */
final class ContainersController extends Controller
{
    private const PAGE = '/containers';
    private const RUNTIMES = ['docker', 'podman'];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly ServerContext $server,
        private readonly ContainerRepository $containers,
        private readonly JobTracker $jobs,
    ) {
        parent::__construct($view, $session);
    }

    /** All-scope users see every container; anyone else only their own. */
    private function ownerFilter(Request $request): ?int
    {
        return Scope::isAll($this->user($request)) ? null : $this->userId($request);
    }

    /** @return array<string, mixed>|null */
    private function mine(Request $request, string $id): ?array
    {
        if (!ctype_digit($id)) {
            return null;
        }
        $row = $this->containers->find($this->server->id(), (int) $id);
        if ($row === null || ($this->ownerFilter($request) !== null && (int) $row['owner_user_id'] !== $this->userId($request))) {
            return null;
        }
        return $row;
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That container does not exist.'], 404);
    }

    /** @return array<string, mixed> */
    private function agentArray(string $action, array $params = [], int $timeout = 60): array
    {
        return (array) json_decode((string) json_encode($this->agent->call($action, $params, $timeout)), true);
    }

    public function index(Request $request): Response
    {
        $rows = $this->containers->visible($this->server->id(), $this->ownerFilter($request));
        $live = [];
        $errors = [];
        foreach (array_unique(array_column($rows, 'runtime')) as $rt) {
            try {
                foreach ((array) ($this->agentArray('container.list', ['engine' => $rt])['containers'] ?? []) as $c) {
                    $live[$rt][(string) ($c['name'] ?? '')] = (array) $c;
                }
            } catch (AgentException $e) {
                $errors[$rt] = $e->getMessage();
                $live[$rt] = [];
            }
        }
        foreach ($rows as &$row) {
            $row['live'] = $live[$row['runtime']][$row['name']] ?? null;
            $row['status'] = $this->settle($row, $errors[$row['runtime']] ?? null);
        }
        unset($row);
        return $this->render('containers/index', ['rows' => $rows, 'errors' => $errors]);
    }

    /**
     * Brings the stored creation status in line with what the runtime shows: a container that exists is ready; one
     * that does not exist and whose job failed (or vanished) is failed.
     *
     * @param array<string, mixed> $row
     */
    private function settle(array $row, ?string $runtimeError): string
    {
        $status = (string) $row['status'];
        if ($runtimeError !== null) {
            return $status;
        }
        if ($row['live'] !== null) {
            if ($status !== 'ready') {
                $this->containers->setStatus((int) $row['id'], 'ready');
            }
            return 'ready';
        }
        if ($status === 'ready') {
            return 'missing';
        }
        if ($status !== 'creating') {
            return $status;
        }
        try {
            $job = $this->agentArray('jobs.get', ['id' => (string) $row['job_id']]);
        } catch (AgentException $e) {
            if ($e->errorCode() === 'not_found' && strtotime((string) $row['created_at']) < time() - 120) {
                $this->containers->setStatus((int) $row['id'], 'failed', 'The creation was interrupted (the agent restarted). Create it again.');
                return 'failed';
            }
            return 'creating';
        }
        if (($job['status'] ?? '') === 'failed') {
            $this->containers->setStatus((int) $row['id'], 'failed', (string) ($job['error'] ?? 'It failed.'));
            return 'failed';
        }
        return 'creating';
    }

    public function create(Request $request): Response
    {
        return $this->render('containers/create', ['old' => [], 'runtimes' => $this->runtimes()]);
    }

    /** @return list<array<string, mixed>> the runtimes that are installed and answering */
    private function runtimes(): array
    {
        try {
            $res = $this->agentArray('container_runtime.detect');
        } catch (AgentException) {
            return [];
        }
        return array_values(array_filter((array) ($res['runtimes'] ?? []), static fn ($r): bool => is_array($r) && !empty($r['reachable'])));
    }

    /**
     * "KEY=value" lines to a list; a line that is not that shape is an error naming the line.
     *
     * @return list<array{name: string, value: string}>
     */
    private static function envLines(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!str_contains($line, '=')) {
                throw new UserFacingException('Environment line ' . ($n + 1) . ' is not NAME=value.');
            }
            [$k, $v] = explode('=', $line, 2);
            $out[] = ['name' => trim($k), 'value' => $v];
        }
        return $out;
    }

    /**
     * "8080:80" or "8080:80/udp" lines. The host side listens on 127.0.0.1 unless public access is approved.
     *
     * @return list<array<string, mixed>>
     */
    private static function portLines(string $text, bool $public): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('~^(\d{1,5}):(\d{1,5})(?:/(tcp|udp))?$~', $line, $m)) {
                throw new UserFacingException('Port line ' . ($n + 1) . ' should look like 8080:80 (host port, container port).');
            }
            $out[] = ['host_ip' => $public ? '0.0.0.0' : '127.0.0.1', 'host_port' => (int) $m[1], 'container_port' => (int) $m[2], 'proto' => $m[3] ?? 'tcp'];
        }
        return $out;
    }

    /**
     * "volume:/path[:ro]" lines. A name is a volume the runtime manages; "data:folder" is a folder NimVor keeps.
     *
     * @return list<array<string, mixed>>
     */
    private static function mountLines(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('~^((?:data:)?[A-Za-z0-9][A-Za-z0-9_./-]*):(/[^:\s]*)(?::(ro|rw))?$~', $line, $m)) {
                throw new UserFacingException('Storage line ' . ($n + 1) . ' should look like volume-name:/path/in/container (add :ro for read-only).');
            }
            $out[] = ['source' => $m[1], 'target' => $m[2], 'read_only' => ($m[3] ?? '') === 'ro'];
        }
        return $out;
    }

    /** A command line to words, honouring single and double quotes. No shell is involved: the words go to the container as they are. */
    private static function words(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\'|(\S+)/', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $w) {
            $out[] = ($w[3] ?? '') !== '' ? $w[3] : (isset($w[2]) && $w[2] !== '' ? $w[2] : stripslashes($w[1] ?? ''));
        }
        return $out;
    }

    public function store(Request $request): Response
    {
        $old = $request->all();
        unset($old['_csrf'], $old['env_text']);
        $fail = fn (string $msg): Response => $this->render('containers/create', ['old' => $old, 'runtimes' => $this->runtimes(), 'error' => $msg], 422);

        $runtime = $request->string('runtime');
        $name = trim($request->string('name'));
        $image = trim($request->string('image'));
        if (!in_array($runtime, self::RUNTIMES, true)) {
            return $fail('Choose Docker or Podman.');
        }
        if ($name === '' || $image === '') {
            return $fail('A container needs a name and an image.');
        }
        if ($this->containers->exists($this->server->id(), $runtime, $name)) {
            return $fail('A container named ' . $name . ' already exists.');
        }
        $public = $request->input('public') === '1';
        if ($public && $request->input('public_confirm') !== '1') {
            return $fail('To make a port reachable from other computers, tick the confirmation under it.');
        }
        try {
            $env = self::envLines($request->string('env_text'));
            $payload = [
                'engine' => $runtime, 'name' => $name, 'image' => $image, 'owner' => (string) $this->userId($request),
                'ports' => self::portLines($request->string('ports'), $public),
                'env' => $env,
                'mounts' => self::mountLines($request->string('mounts')),
                'network' => trim($request->string('network')),
                'restart' => $request->string('restart', 'unless-stopped'),
                'cpus' => trim($request->string('cpus')),
                'memory' => trim($request->string('memory')),
                'workdir' => trim($request->string('workdir')),
                'user' => trim($request->string('user')),
                'entrypoint' => trim($request->string('entrypoint')),
                'command' => self::words($request->string('command')),
                'start' => $request->input('start') !== '0',
                'allow_public' => $public,
                'allow_escalation' => $request->input('allow_escalation') === '1',
            ];
            if (trim($request->string('health_cmd')) !== '') {
                $payload['health'] = ['command' => trim($request->string('health_cmd')), 'interval' => trim($request->string('health_interval')), 'timeout' => '', 'retries' => (int) $request->input('health_retries', 0)];
            }
            $res = $this->agentArray('container.create', $payload, 60);
        } catch (UserFacingException $e) {
            return $fail($e->getMessage());
        }
        $jobId = (string) ($res['job_id'] ?? '');
        $id = $this->containers->create($this->server->id(), $this->userId($request), $runtime, $name, $image, $jobId, $public);
        $this->jobs->track($jobId, 'Create container ' . $name, 'container', $name, $this->userId($request));
        // The audit trail names the variables, never their values.
        $this->audit->record('container.create', 'container', $name, AuditLogger::SUCCESS, ['runtime' => $runtime, 'image' => $image, 'env_names' => array_column($env, 'name'), 'public_ports' => $public]);
        return $this->redirectWithSuccess(self::PAGE . '/' . $id, 'Creating ' . $name . '. A new image can take a few minutes to download; this page shows when it is ready.');
    }

    public function show(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $container = null;
        $log = null;
        $error = null;
        try {
            $container = $this->agentArray('container.inspect', ['engine' => $row['runtime'], 'name' => $row['name']]);
            $log = (string) ($this->agentArray('container.logs', ['engine' => $row['runtime'], 'name' => $row['name'], 'tail' => 100])['log'] ?? '');
        } catch (AgentException $e) {
            $error = $e;
        }
        $row['live'] = $container;
        if ($container !== null && $row['status'] !== 'ready') {
            $this->containers->setStatus((int) $row['id'], 'ready');
            $row['status'] = 'ready';
        }
        return $this->render('containers/show', ['row' => $row, 'c' => $container, 'log' => $log, 'agentError' => $error]);
    }

    private const VERBS = [
        'start' => ['container.start', 'started'],
        'stop' => ['container.stop', 'stopped'],
        'restart' => ['container.restart', 'restarted'],
        'pause' => ['container.pause', 'paused'],
        'unpause' => ['container.unpause', 'resumed'],
    ];

    public function control(Request $request, string $id, string $verb): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $row['id'];
        if (!isset(self::VERBS[$verb])) {
            return $this->redirectWithError($to, 'That is not something NimVor can do with a container.');
        }
        [$action, $done] = self::VERBS[$verb];
        try {
            $this->agent->call($action, ['engine' => $row['runtime'], 'name' => $row['name']], 120);
        } catch (UserFacingException $e) {
            $this->audit->record($action, 'container', (string) $row['name'], AuditLogger::FAILURE, []);
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record($action, 'container', (string) $row['name'], AuditLogger::SUCCESS, []);
        return $this->redirectWithSuccess($to, $row['name'] . ' was ' . $done . '.');
    }

    public function rename(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $row['id'];
        $new = trim($request->string('new_name'));
        if ($new !== $row['name'] && $this->containers->exists($this->server->id(), (string) $row['runtime'], $new)) {
            return $this->redirectWithError($to, 'A container named ' . $new . ' already exists.');
        }
        try {
            $this->agent->call('container.rename', ['engine' => $row['runtime'], 'name' => $row['name'], 'new_name' => $new], 60);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->containers->rename((int) $row['id'], $new);
        $this->audit->record('container.rename', 'container', (string) $row['name'], AuditLogger::SUCCESS, ['to' => $new]);
        return $this->redirectWithSuccess($to, 'Renamed to ' . $new . '.');
    }

    public function remove(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $row['id'];
        // A record whose container never came to exist (a failed creation) or is gone has nothing to remove in the runtime.
        $gone = in_array($row['status'], ['failed', 'missing'], true) || $request->input('record_only') === '1';
        if (!$gone) {
            try {
                $this->agent->call('container.remove', ['engine' => $row['runtime'], 'name' => $row['name'], 'force' => $request->input('force') === '1'], 120);
            } catch (AgentException $e) {
                if ($e->errorCode() !== 'not_found') {
                    return $this->redirectWithFailure($to, $e);
                }
            } catch (UserFacingException $e) {
                return $this->redirectWithFailure($to, $e);
            }
        }
        $this->containers->delete((int) $row['id']);
        $this->audit->record('container.remove', 'container', (string) $row['name'], AuditLogger::SUCCESS, ['force' => $request->input('force') === '1']);
        return $this->redirectWithSuccess(self::PAGE, $row['name'] . ' was removed. Its volumes and data folders were kept.');
    }
}
