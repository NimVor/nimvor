<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Support\TableView;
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
        private readonly \NimVor\Services\ContainerSiteService $sites,
        private readonly \NimVor\Repositories\SettingRepository $settings,
        private readonly \NimVor\Repositories\ComposeAppRepository $apps,
        private readonly \NimVor\Services\ContainerUsageService $usage,
        private readonly \NimVor\Services\ContainerCustomerService $customers,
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

    private const APP_STATES = ['running', 'stopped', 'unhealthy', 'failed', 'deploying', 'suspended'];

    /**
     * What the runtime says about every Compose application, by name.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: string|null}
     */
    private function composeLive(bool $any): array
    {
        if (!$any) {
            return [[], null];
        }
        try {
            $live = [];
            foreach ((array) ($this->agentArray('compose.list', [], 90)['applications'] ?? []) as $a) {
                $live[(string) ($a['name'] ?? '')] = (array) $a;
            }
            return [$live, null];
        } catch (AgentException $e) {
            return [[], $e->getMessage()];
        }
    }

    /**
     * One word for how an application is doing.
     *
     * @param array<string, mixed> $app
     * @param array<string, mixed>|null $live
     */
    private static function appState(array $app, ?array $live): string
    {
        if ((int) $app['suspended'] === 1) {
            return 'suspended';
        }
        if ($app['status'] !== 'ready') {
            return (string) $app['status'];
        }
        foreach ((array) ($live['services'] ?? []) as $s) {
            if ((((array) $s)['health'] ?? '') === 'unhealthy') {
                return 'unhealthy';
            }
        }
        $total = (int) ($live['total'] ?? 0);
        if ($total > 0 && (int) ($live['running'] ?? 0) === $total) {
            return 'running';
        }
        return (int) ($app['running'] ?? 1) === 1 && $live !== null && (int) ($live['running'] ?? 0) > 0 ? 'unhealthy' : 'stopped';
    }

    /** The dashboard: Compose applications, each shown as one thing, with the counts over them and the single containers. */
    public function index(Request $request): Response
    {
        $owner = $this->ownerFilter($request);
        // A finished deployment must not go on showing as one.
        $apps = array_values(array_filter(array_map(fn (array $a): ?array => $this->customers->refreshed($a), $this->apps->visible($this->server->id(), $owner))));
        [$live, $composeError] = $this->composeLive($apps !== []);
        $domains = [];
        foreach ($apps as &$app) {
            $app['live'] = $live[$app['name']] ?? null;
            $app['state'] = self::appState($app, $app['live']);
            $domains[(int) $app['id']] = array_column($this->sites->links('compose', (int) $app['id']), 'domain');
        }
        unset($app);
        $single = $this->containers->visible($this->server->id(), $owner);
        $count = ['applications' => count($apps), 'containers' => 0, 'running' => 0, 'stopped' => 0, 'unhealthy' => 0, 'single' => count($single)];
        foreach ($apps as $app) {
            foreach ((array) ($app['live']['services'] ?? []) as $s) {
                $s = (array) $s;
                $count['containers']++;
                $count[($s['state'] ?? '') === 'running' ? 'running' : 'stopped']++;
                $count['unhealthy'] += ($s['health'] ?? '') === 'unhealthy' ? 1 : 0;
            }
        }
        $errors = [];
        foreach (array_unique(array_column($single, 'runtime')) as $rt) {
            $names = array_column(array_filter($single, static fn (array $r): bool => $r['runtime'] === $rt), 'name');
            try {
                foreach ((array) ($this->agentArray('container.list', ['engine' => $rt])['containers'] ?? []) as $c) {
                    $c = (array) $c;
                    if (!in_array((string) ($c['name'] ?? ''), $names, true)) {
                        continue;
                    }
                    $count['containers']++;
                    $count[!empty($c['running']) ? 'running' : 'stopped']++;
                    $count['unhealthy'] += ($c['health'] ?? '') === 'unhealthy' ? 1 : 0;
                }
            } catch (AgentException $e) {
                $errors[$rt] = $e->getMessage();
            }
        }
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $state = (string) $request->query('state', '');
        $state = in_array($state, self::APP_STATES, true) ? $state : '';
        $matches = array_values(array_filter($apps, static fn (array $a): bool => ($state === '' || $a['state'] === $state)
            && ($q === '' || mb_stripos($a['name'] . ' ' . $a['template'] . ' ' . ($a['owner_name'] ?? '') . ' ' . implode(' ', $domains[(int) $a['id']]), $q) !== false)));
        $table = TableView::of($matches, $request, [
            'name' => static fn (array $a): string => (string) $a['name'],
            'state' => static fn (array $a): string => (string) $a['state'],
            'owner' => static fn (array $a): string => (string) ($a['owner_name'] ?? ''),
            'storage' => static fn (array $a): float => (float) ($a['storage_mb'] ?? 0),
            'created' => static fn (array $a): string => (string) ($a['created_at'] ?? ''),
        ], 12);
        return $this->render('containers/dashboard', [
            'apps' => $table->rows, 'table' => $table, 'domains' => $domains, 'count' => $count,
            'matched' => $table->total, 'q' => $q, 'state' => $state, 'states' => self::APP_STATES,
            'errors' => $errors, 'composeError' => $composeError, 'showUsage' => $owner === null,
        ]);
    }

    /** Use of the applications and the runtimes, for the dashboard to fill in after it has been shown. */
    public function usageData(Request $request): Response
    {
        if ($this->ownerFilter($request) !== null) {
            return Response::json(['success' => false, 'error' => ['message' => 'Only server administrators see this.']], 403);
        }
        $out = ['success' => true, 'runtimes' => [], 'cpu' => 0.0, 'memory' => 0, 'storage' => 0, 'apps' => []];
        foreach (self::RUNTIMES as $rt) {
            try {
                $o = $this->agentArray('container.overview', ['engine' => $rt]);
            } catch (AgentException) {
                continue;
            }
            $status = (array) ($o['runtime'] ?? []);
            if (empty($status['installed'])) {
                continue;
            }
            $out['runtimes'][] = ['name' => ucfirst($rt), 'version' => (string) ($status['version'] ?? ''), 'reachable' => !empty($status['reachable'])];
            $out['cpu'] += (float) ($o['cpu_percent'] ?? 0);
            $out['memory'] += (int) ($o['mem_bytes'] ?? 0);
            foreach ((array) ($o['disk'] ?? []) as $d) {
                $out['storage'] += (int) (((array) $d)['size_bytes'] ?? 0);
            }
        }
        $rows = [];
        foreach ($this->apps->visible($this->server->id(), null) as $a) {
            $rows[(string) $a['name']] = $a;
        }
        if ($rows !== []) {
            try {
                foreach ((array) ($this->agentArray('compose.stats', ['all' => true], 90)['apps'] ?? []) as $a) {
                    $a = (array) $a;
                    $name = (string) ($a['name'] ?? '');
                    if (!isset($rows[$name])) {
                        continue;
                    }
                    $cpu = 0.0;
                    $mem = 0;
                    foreach ((array) ($a['services'] ?? []) as $s) {
                        $s = (array) $s;
                        $cpu += (float) ($s['cpu_percent'] ?? 0);
                        $mem += (int) ($s['mem_bytes'] ?? 0);
                    }
                    $out['apps'][$name] = ['cpu' => number_format($cpu, 1) . ' %', 'memory' => format_bytes($mem)];
                }
            } catch (AgentException) {
                // Docker does not answer or an older agent: the cells stay empty.
            }
        }
        $out['cpu'] = number_format($out['cpu'], 1) . ' %';
        $out['memory'] = format_bytes($out['memory']);
        $out['storage'] = format_bytes($out['storage']);
        return Response::json($out);
    }

    /** Every container: the single ones and those that belong to an application. */
    public function all(Request $request): Response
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

        // Search and filter on the page itself: the list is short and the state comes from the runtime.
        $q = trim((string) $request->query('q', ''));
        $state = (string) $request->query('state', '');
        $apps = $this->apps->visible($this->server->id(), $this->ownerFilter($request));
        [$appLive, $composeError] = $this->composeLive($apps !== []);
        foreach ($apps as $app) {
            foreach ((array) ($appLive[$app['name']]['services'] ?? []) as $s) {
                $s = (array) $s;
                $running = ($s['state'] ?? '') === 'running';
                $rows[] = [
                    'id' => 0, 'app_id' => (int) $app['id'], 'app' => (string) $app['name'], 'name' => $app['name'] . '-' . ($s['name'] ?? '') . '-1',
                    'service' => (string) ($s['name'] ?? ''), 'image' => (string) ($s['image'] ?? ''), 'runtime' => 'docker', 'status' => 'ready',
                    'owner_name' => (string) ($app['owner_name'] ?? ''),
                    'live' => ['state' => (string) ($s['state'] ?? ''), 'running' => $running, 'paused' => ($s['state'] ?? '') === 'paused', 'health' => (string) ($s['health'] ?? ''), 'ports' => [], 'port_lines' => (array) ($s['ports'] ?? [])],
                ];
            }
        }
        $total = count($rows);
        if ($q !== '') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => stripos((string) $r['name'], $q) !== false || stripos((string) (($r['live']['image'] ?? null) ?: $r['image']), $q) !== false));
        }
        if (in_array($state, ['running', 'stopped', 'paused', 'unhealthy', 'failed'], true)) {
            $rows = array_values(array_filter($rows, static function (array $r) use ($state): bool {
                $live = (array) ($r['live'] ?? []);
                return match ($state) {
                    'running' => !empty($live['running']) && empty($live['paused']),
                    'paused' => !empty($live['paused']),
                    'unhealthy' => ($live['health'] ?? '') === 'unhealthy',
                    'failed' => in_array($r['status'], ['failed', 'missing'], true),
                    default => $live !== [] && empty($live['running']),
                };
            }));
        }
        $table = TableView::of($rows, $request, [
            'name' => static fn (array $r): string => (string) $r['name'],
            'app' => static fn (array $r): string => (string) ($r['app'] ?? ''),
            'image' => static fn (array $r): string => (string) (($r['live']['image'] ?? null) ?: $r['image']),
            'state' => static fn (array $r): string => (string) ($r['live']['state'] ?? $r['status']),
            'owner' => static fn (array $r): string => (string) ($r['owner_name'] ?? ''),
        ]);
        return $this->render('containers/index', ['rows' => $table->rows, 'table' => $table, 'errors' => $errors + ($composeError !== null ? ['docker' => $composeError] : []), 'q' => $q, 'state' => $state, 'matched' => $table->total, 'total' => $total, 'showOverview' => $this->ownerFilter($request) === null]);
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

    /** Everything the wizard collects. Each step shows its own fields; the others travel along as hidden fields. */
    private const FIELDS = [
        1 => ['runtime', 'name', 'image', 'start', 'restart', 'mode'],
        2 => ['ports', 'public', 'public_confirm', 'network'],
        3 => ['mounts', 'env_text'],
        4 => ['cpus', 'memory', 'workdir', 'user', 'entrypoint', 'command', 'health_cmd', 'health_interval', 'health_retries', 'allow_escalation'],
    ];

    /** @return array<string, string> */
    private function wizardData(Request $request): array
    {
        $out = [];
        foreach (self::FIELDS as $names) {
            foreach ($names as $n) {
                $v = $request->input($n, '');
                $out[$n] = is_scalar($v) ? (string) $v : '';
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $extra */
    private function wizard(int $step, array $old, array $extra = [], int $status = 200): Response
    {
        return $this->render('containers/create', array_merge(['old' => $old, 'step' => $step, 'runtimes' => $this->runtimes(), 'fields' => self::FIELDS, 'error' => null, 'plan' => null, 'summary' => null, 'notice' => null], $extra), $status);
    }

    public function create(Request $request): Response
    {
        $all = $this->settings->all();
        return $this->wizard(1, [
            'mode' => 'basic', 'runtime' => (string) ($all['containers_default_runtime'] ?? ''),
            'restart' => (string) ($all['containers_default_restart'] ?? ''), 'start' => (string) ($all['containers_default_start'] ?? ''),
            'network' => (string) ($all['containers_default_network'] ?? ''),
        ]);
    }

    private static function nextStep(int $step, string $mode): int
    {
        return match (true) {
            $step <= 1 => 2,
            $step === 2 => 3,
            $step === 3 => $mode === 'advanced' ? 4 : 5,
            default => 5,
        };
    }

    private static function previousStep(int $step, string $mode): int
    {
        return match (true) {
            $step >= 5 => $mode === 'advanced' ? 4 : 3,
            $step === 4 => 3,
            $step === 3 => 2,
            default => 1,
        };
    }

    /** What is wrong with the fields of one step, in words for the person typing, or null. */
    private function checkStep(int $step, Request $request): ?string
    {
        try {
            if ($step === 1) {
                $runtime = $request->string('runtime');
                $name = trim($request->string('name'));
                if (!in_array($runtime, self::RUNTIMES, true)) {
                    return 'Choose Docker or Podman.';
                }
                if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$/', $name)) {
                    return 'The name may use letters, digits, dots, dashes and underscores, and must start with a letter or digit (63 characters at most).';
                }
                if (trim($request->string('image')) === '') {
                    return 'Type the image to run, for example nginx:1.27.';
                }
                if ($this->containers->exists($this->server->id(), $runtime, $name)) {
                    return 'A container named ' . $name . ' already exists.';
                }
            } elseif ($step === 2) {
                if ($request->input('public') === '1' && $request->input('public_confirm') !== '1') {
                    return 'To make a port reachable from other computers, tick the confirmation under it.';
                }
                self::portLines($request->string('ports'), $request->input('public') === '1');
            } elseif ($step === 3) {
                self::envLines($request->string('env_text'));
                self::mountLines($request->string('mounts'));
            }
        } catch (UserFacingException $e) {
            return $e->getMessage();
        }
        return null;
    }

    /**
     * The creation request the fields describe. Throws a message for the person typing when a field is not usable.
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function payload(Request $request): array
    {
        $runtime = $request->string('runtime');
        $name = trim($request->string('name'));
        $image = trim($request->string('image'));
        if (!in_array($runtime, self::RUNTIMES, true)) {
            throw new UserFacingException('Choose Docker or Podman.');
        }
        if ($name === '' || $image === '') {
            throw new UserFacingException('A container needs a name and an image.');
        }
        if ($this->containers->exists($this->server->id(), $runtime, $name)) {
            throw new UserFacingException('A container named ' . $name . ' already exists.');
        }
        $public = $request->input('public') === '1';
        if ($public && $request->input('public_confirm') !== '1') {
            throw new UserFacingException('To make a port reachable from other computers, tick the confirmation under it.');
        }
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
        return [$payload, array_column($env, 'name')];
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
        $old = $this->wizardData($request);
        $go = $request->string('go');
        $step = max(1, min(5, (int) $request->input('step', 1)));
        $mode = ($old['mode'] ?? '') === 'advanced' ? 'advanced' : 'basic';
        $old['mode'] = $mode;

        if ($go === 'back') {
            return $this->wizard(self::previousStep($step, $mode), $old);
        }
        if ($go === 'next') {
            if (($error = $this->checkStep($step, $request)) !== null) {
                return $this->wizard($step, $old, ['error' => $error], 422);
            }
            $to = self::nextStep($step, $mode);
            return $to === 5 ? $this->review($request, $old) : $this->wizard($to, $old);
        }

        // Creating: the review step's button (or a direct post): everything is checked again, here and by the agent.
        try {
            [$payload, $envNames] = $this->payload($request);
            $res = $this->agentArray('container.create', $payload, 60);
        } catch (UserFacingException $e) {
            return $this->wizard(1, $old, ['error' => $e->getMessage()], 422);
        }
        $runtime = (string) $payload['engine'];
        $name = (string) $payload['name'];
        $image = (string) $payload['image'];
        $jobId = (string) ($res['job_id'] ?? '');
        $id = $this->containers->create($this->server->id(), $this->userId($request), $runtime, $name, $image, $jobId, (bool) $payload['allow_public']);
        $this->jobs->track($jobId, 'Create container ' . $name, 'container', $name, $this->userId($request));
        // The audit trail names the variables, never their values.
        $this->audit->record('container.create', 'container', $name, AuditLogger::SUCCESS, ['runtime' => $runtime, 'image' => $image, 'env_names' => $envNames, 'public_ports' => (bool) $payload['allow_public']]);
        return $this->redirectWithSuccess(self::PAGE . '/' . $id, 'Creating ' . $name . '. A new image can take a few minutes to download; this page shows when it is ready.');
    }

    /** The last step: what will be created, and what the server says about it, before anything is. */
    private function review(Request $request, array $old): Response
    {
        try {
            [$payload, $envNames] = $this->payload($request);
            $plan = $this->agentArray('container.plan', $payload, 60);
        } catch (UserFacingException $e) {
            return $this->wizard(1, $old, ['error' => $e->getMessage()], 422);
        }
        $summary = [
            'runtime' => ucfirst((string) $payload['engine']), 'name' => $payload['name'], 'image' => $payload['image'],
            'ports' => array_map(static fn (array $p): string => $p['host_ip'] . ':' . $p['host_port'] . ' → ' . $p['container_port'] . '/' . $p['proto'], (array) $payload['ports']),
            'mounts' => array_map(static fn (array $m): string => $m['source'] . ' → ' . $m['target'] . (!empty($m['read_only']) ? ' (read-only)' : ''), (array) $payload['mounts']),
            'env_names' => $envNames, 'network' => $payload['network'] !== '' ? $payload['network'] : 'default', 'restart' => $payload['restart'],
            'cpus' => $payload['cpus'], 'memory' => $payload['memory'], 'workdir' => $payload['workdir'], 'user' => $payload['user'],
            'entrypoint' => $payload['entrypoint'], 'command' => implode(' ', (array) $payload['command']), 'start' => $payload['start'],
            'health' => $payload['health']['command'] ?? '', 'escalation' => $payload['allow_escalation'],
        ];
        return $this->wizard(5, $old, ['plan' => $plan, 'summary' => $summary]);
    }

    /** The creation form filled with the settings of an existing container, to make a second one like it. */
    public function duplicate(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        try {
            $c = $this->agentArray('container.inspect', ['engine' => $row['runtime'], 'name' => $row['name']]);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::PAGE . '/' . $row['id'], $e);
        }
        $ports = [];
        foreach ((array) ($c['ports'] ?? []) as $p) {
            $p = (array) $p;
            $ports[] = (int) $p['host_port'] . ':' . (int) $p['container_port'] . (($p['proto'] ?? 'tcp') === 'udp' ? '/udp' : '');
        }
        $mounts = [];
        $prefix = '/var/lib/nimvor-containers/data/' . $row['name'] . '/';
        foreach ((array) ($c['mounts'] ?? []) as $m) {
            $m = (array) $m;
            $src = (string) $m['source'];
            // A copy must not share storage with the original: it gets its own, empty.
            $src = str_starts_with($src, $prefix) ? 'data:' . substr($src, strlen($prefix)) : $src . '-copy';
            $mounts[] = $src . ':' . $m['target'] . (!empty($m['read_only']) ? ':ro' : '');
        }
        $old = [
            'mode' => 'advanced', 'runtime' => (string) $row['runtime'], 'name' => $row['name'] . '-copy', 'image' => (string) ($c['image'] ?? $row['image']),
            'start' => '1', 'restart' => (string) ($c['restart'] ?? 'unless-stopped'), 'ports' => implode("\n", $ports), 'network' => in_array((string) ($c['network'] ?? ''), ['', 'default', 'bridge'], true) ? '' : (string) $c['network'],
            'mounts' => implode("\n", $mounts), 'env_text' => '', 'cpus' => (float) ($c['cpus'] ?? 0) > 0 ? (string) $c['cpus'] : '', 'memory' => (int) ($c['memory_mb'] ?? 0) > 0 ? $c['memory_mb'] . 'm' : '',
            'workdir' => (string) ($c['workdir'] ?? ''), 'user' => (string) ($c['user'] ?? ''), 'command' => '',
        ];
        $names = array_values(array_diff(array_map('strval', (array) ($c['env_names'] ?? [])), ['PATH', 'HOSTNAME', 'HOME', 'TERM']));
        $note = 'A copy of ' . $row['name'] . '. Choose other host ports, because the original still uses its own. Storage is new and empty (it is not shared with the original). The command and the values of the environment are not copied.' . ($names !== [] ? ' The original sets: ' . implode(', ', $names) . '.' : '');
        return $this->wizard(1, $old, ['notice' => $note]);
    }

    /** Replace a container by a new one with the same data and environment and the changes asked for; the old one is put back if it fails. */
    public function recreate(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $row['id'];
        try {
            $changes = ['engine' => $row['runtime'], 'name' => $row['name'], 'allow_public' => (int) $row['public_ports'] === 1, 'pull' => $request->input('pull') === '1'];
            if (trim($request->string('image')) !== '') {
                $changes['image'] = trim($request->string('image'));
            }
            if ($request->input('ports') !== null) {
                $changes['set_ports'] = true;
                $changes['ports'] = self::portLines($request->string('ports'), (int) $row['public_ports'] === 1);
            }
            foreach (['network', 'cpus', 'memory'] as $f) {
                if ($request->input($f) !== null) {
                    $changes[$f] = trim($request->string($f));
                }
            }
            if ($request->string('restart') !== '') {
                $changes['restart'] = $request->string('restart');
            }
            $res = $this->agentArray('container.recreate', $changes, 60);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->jobs->track((string) ($res['job_id'] ?? ''), 'Recreate container ' . $row['name'], 'container', (string) $row['name'], $this->userId($request));
        $this->audit->record('container.recreate', 'container', (string) $row['name'], AuditLogger::SUCCESS, ['image' => $changes['image'] ?? '', 'pull' => $changes['pull']]);
        return $this->redirectWithSuccess($to, 'Replacing ' . $row['name'] . '. It is stopped for a moment; if the new one does not start, the old one is put back. Reload this page when it is done.');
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
        $leftover = $this->leftover($row);
        $siteData = ['leftover' => $leftover, 'siteLinks' => $this->sites->links('container', (int) $row['id']), 'siteTargets' => \NimVor\Services\ContainerSiteService::containerTargets((array) ($container['ports'] ?? [])), 'siteCandidates' => $this->sites->candidates($this->user($request))];
        return $this->render('containers/show', ['row' => $row, 'c' => $container, 'log' => $log, 'agentError' => $error] + $siteData);
    }

    /**
     * The container an interrupted replacement set aside as "<name>-old", or null. One that is a container of its own in
     * the panel is not a leftover.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function leftover(array $row): ?array
    {
        $name = $row['name'] . '-old';
        if ($this->containers->exists($this->server->id(), (string) $row['runtime'], $name)) {
            return null;
        }
        try {
            $old = $this->agentArray('container.inspect', ['engine' => $row['runtime'], 'name' => $name]);
        } catch (AgentException) {
            return null;
        }
        return ($old['name'] ?? '') === $name ? $old : null;
    }

    public function recover(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $row['id'];
        $keep = (string) $request->input('keep', '');
        if (!in_array($keep, ['current', 'old'], true) || $this->leftover($row) === null) {
            return $this->redirectWithError($to, 'There is nothing left over to settle for this container.');
        }
        try {
            $this->agent->call('container.recover', ['engine' => $row['runtime'], 'name' => $row['name'], 'keep' => $keep], 150);
        } catch (UserFacingException $e) {
            $this->audit->record('container.recover', 'container', (string) $row['name'], AuditLogger::FAILURE, ['keep' => $keep]);
            return $this->redirectWithFailure($to, $e);
        }
        $this->audit->record('container.recover', 'container', (string) $row['name'], AuditLogger::SUCCESS, ['keep' => $keep]);
        return $this->redirectWithSuccess($to, $keep === 'old' ? 'The earlier container is back.' : 'The leftover container was removed.');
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
        $domains = $this->sites->forget('container', (int) $row['id']);
        $this->containers->delete((int) $row['id']);
        $this->audit->record('container.remove', 'container', (string) $row['name'], AuditLogger::SUCCESS, ['force' => $request->input('force') === '1', 'websites' => $domains]);
        return $this->redirectWithSuccess(self::PAGE, $row['name'] . ' was removed. Its volumes and data folders were kept.' . ($domains === [] ? '' : ' The websites ' . implode(', ', $domains) . ' still point at its port and now show an error: change their target or delete them under Websites.'));
    }
}
