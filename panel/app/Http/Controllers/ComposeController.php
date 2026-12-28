<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Hosting\Scope;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\ComposeAppRepository;
use NimVor\Services\AuditLogger;
use NimVor\Services\JobTracker;
use NimVor\Services\ServerContext;
use NimVor\Support\UserFacingException;
use NimVor\View\View;

/**
 * Containers → Applications: Docker Compose applications. The compose file is edited here, checked by Docker Compose and
 * by NimVor (options that give containers access to the host are refused), deployed as a job that goes back to the
 * previous version when an update does not stay up, and managed afterwards. The environment (.env) is write-only: its
 * names are listed, a line NAME=***** keeps the stored value, and values are never shown or audited.
 */
final class ComposeController extends Controller
{
    private const PAGE = '/containers/compose';
    private const KEEP = '*****';
    private const VERBS = [
        'start' => ['compose.start', 'started'],
        'stop' => ['compose.stop', 'stopped'],
        'restart' => ['compose.restart', 'restarted'],
        'update' => ['compose.update', 'updated to the newest images'],
    ];

    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly ServerContext $server,
        private readonly ComposeAppRepository $apps,
        private readonly JobTracker $jobs,
        private readonly \NimVor\Services\ContainerSiteService $sites,
        private readonly \NimVor\Services\ContainerUsageService $usage,
        private readonly \NimVor\Services\ContainerCustomerService $customers,
        private readonly \NimVor\Database\Connection $db,
    ) {
        parent::__construct($view, $session);
    }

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
        $row = $this->apps->find($this->server->id(), (int) $id);
        if ($row === null || ($this->ownerFilter($request) !== null && (int) $row['owner_user_id'] !== $this->userId($request))) {
            return null;
        }
        return $row;
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Not found', 'message' => 'That application does not exist.'], 404);
    }

    /** @return array<string, mixed> */
    private function call(string $action, array $params, int $timeout = 90): array
    {
        return (array) json_decode((string) json_encode($this->agent->call($action, $params, $timeout)), true);
    }

    /**
     * Brings the stored deployment status in line with the job that ran it.
     *
     * @param array<string, mixed> $row
     */
    private function settle(array $row): array
    {
        if ($row['status'] !== 'deploying') {
            return $row;
        }
        try {
            $job = $this->call('jobs.get', ['id' => (string) $row['job_id']], 30);
        } catch (AgentException $e) {
            if ($e->errorCode() === 'not_found' && strtotime((string) $row['updated_at']) < time() - 120) {
                $this->apps->settled((int) $row['id'], (int) $row['deployed'] === 1 ? 'ready' : 'failed', (int) $row['deployed'] === 1, 'The deployment was interrupted (the agent restarted). Deploy again.');
                return $this->apps->find($this->server->id(), (int) $row['id']) ?? $row;
            }
            return $row;
        }
        $st = (string) ($job['status'] ?? '');
        if ($st === 'succeeded') {
            $this->apps->settled((int) $row['id'], 'ready', true, '');
        } elseif ($st === 'failed') {
            $deployed = (int) $row['deployed'] === 1;
            $this->apps->settled((int) $row['id'], $deployed ? 'ready' : 'failed', $deployed, (string) ($job['error'] ?? 'It failed.'));
        } else {
            return $row;
        }
        return $this->apps->find($this->server->id(), (int) $row['id']) ?? $row;
    }

    /** The list of applications is the Applications tab of the containers dashboard. */
    public function index(Request $request): Response
    {
        return Response::redirect('/containers');
    }

    private function form(array $data, int $status = 200): Response
    {
        return $this->render('containers/compose_form', array_merge(['row' => null, 'name' => '', 'yaml' => self::example(), 'env' => '', 'public' => false, 'check' => null, 'error' => null], $data), $status);
    }

    private static function example(): string
    {
        return "services:\n  web:\n    image: nginx:1.27\n    restart: unless-stopped\n    ports:\n      - \"127.0.0.1:8080:80\"\n    volumes:\n      - web-data:/usr/share/nginx/html\nvolumes:\n  web-data: {}\n";
    }

    public function create(Request $request): Response
    {
        return $this->form([]);
    }

    /** @return array{0: array<string, mixed>, 1: bool} */
    private function payload(Request $request, string $name): array
    {
        $public = $request->input('public') === '1' && $request->input('public_confirm') === '1';
        return [[
            'name' => $name, 'yaml' => (string) $request->input('yaml', ''), 'env' => (string) $request->input('env', ''),
            'owner' => (string) $this->userId($request), 'allow_public' => $public,
        ], $public];
    }

    /** Checks the file without deploying anything. */
    public function check(Request $request): Response
    {
        $name = trim($request->string('name'));
        $data = ['name' => $name, 'yaml' => (string) $request->input('yaml', ''), 'env' => (string) $request->input('env', ''), 'public' => $request->input('public') === '1'];
        try {
            [$payload] = $this->payload($request, $name);
            $data['check'] = $this->call('compose.validate', $payload);
        } catch (UserFacingException $e) {
            $data['error'] = $e->getMessage();
            return $this->form($data, 422);
        }
        return $this->form($data);
    }

    public function store(Request $request): Response
    {
        $name = trim($request->string('name'));
        $data = ['name' => $name, 'yaml' => (string) $request->input('yaml', ''), 'env' => (string) $request->input('env', ''), 'public' => $request->input('public') === '1'];
        if ($this->apps->exists($this->server->id(), $name)) {
            $data['error'] = 'An application named ' . $name . ' already exists.';
            return $this->form($data, 422);
        }
        if ($request->input('public') === '1' && $request->input('public_confirm') !== '1') {
            $data['error'] = 'To publish a port on every address, tick the confirmation under it.';
            return $this->form($data, 422);
        }
        try {
            [$payload, $public] = $this->payload($request, $name);
            $res = $this->call('compose.deploy', $payload, 60);
        } catch (UserFacingException $e) {
            $data['error'] = $e->getMessage();
            return $this->form($data, 422);
        }
        $jobId = (string) ($res['job_id'] ?? '');
        $id = $this->apps->create($this->server->id(), $this->userId($request), $name, $jobId, $public);
        $this->jobs->track($jobId, 'Deploy application ' . $name, 'compose', $name, $this->userId($request));
        $this->audit->record('compose.deploy', 'compose', $name, AuditLogger::SUCCESS, ['env_names' => self::envNames((string) $payload['env']), 'public_ports' => $public]);
        return $this->redirectWithSuccess(self::PAGE . '/' . $id, 'Deploying ' . $name . '. New images can take a few minutes to download; this page shows how it went.');
    }

    /** @return list<string> */
    private static function envNames(string $env): array
    {
        $out = [];
        foreach (preg_split('/\R/', $env) ?: [] as $l) {
            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=/', $l, $m)) {
                $out[] = $m[1];
            }
        }
        return $out;
    }

    public function show(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $row = $this->settle($row);
        $info = null;
        $log = null;
        $agentError = null;
        try {
            $info = $this->call('compose.status', ['name' => $row['name']]);
            $log = (string) ($this->call('compose.logs', ['name' => $row['name'], 'tail' => 100])['log'] ?? '');
        } catch (AgentException $e) {
            // A first deployment that has not written its files yet has nothing to show.
            if ($row['status'] !== 'deploying') {
                $agentError = $e;
            }
        }
        $env = '';
        foreach ((array) ($info['env_names'] ?? []) as $n) {
            $env .= $n . '=' . self::KEEP . "\n";
        }
        $siteData = ['siteLinks' => $this->sites->links('compose', (int) $row['id']), 'siteTargets' => \NimVor\Services\ContainerSiteService::composeTargets((array) ($info['services'] ?? [])), 'siteCandidates' => $this->sites->candidates($this->user($request))];
        return $this->render('containers/compose_show', ['row' => $row, 'info' => $info, 'log' => $log, 'agentError' => $agentError, 'yaml' => (string) ($info['yaml'] ?? ''), 'env' => $env, 'check' => null] + $siteData + $this->dashboardData($request, $row, $info));
    }

    /**
     * What the application's dashboard shows besides the file and the services.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $info
     * @return array<string, mixed>
     */
    private function dashboardData(Request $request, array $row, ?array $info): array
    {
        $stats = [];
        if ($info !== null && (array) ($info['services'] ?? []) !== []) {
            try {
                $stats = array_values((array) ($this->call('compose.stats', ['name' => $row['name']])['apps'][0]['services'] ?? []));
            } catch (AgentException) {
            }
        }
        $tenant = (int) ($row['containers'] ?? 0) > 0;
        $admin = Scope::isAll($this->user($request));
        $since = time() - 86400;
        return [
            'stats' => array_map(static fn ($s): array => (array) $s, $stats), 'tenant' => $tenant, 'serverAdmin' => $admin,
            'events' => $this->jobs->recentFor('compose', (string) $row['name'], 20),
            'since' => $since, 'history' => $tenant ? $this->usage->history((int) $row['id'], $since) : [],
            'updates' => $tenant ? $this->customers->updates($row) : null,
            'owners' => $tenant && $admin ? $this->db->fetchAll("SELECT u.id, u.username FROM users u JOIN roles r ON r.id = u.role_id WHERE r.scope = 'own' AND u.is_active = 1 AND u.suspended_at IS NULL ORDER BY u.username") : [],
        ];
    }

    /** The Storage tab: what each volume of the application holds. Measuring takes a moment, so it is loaded when asked for. */
    public function storage(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $storage = null;
        $error = null;
        try {
            $storage = $this->call('compose.storage', ['name' => $row['name']]);
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }
        return Response::html($this->view->render('containers/_storage', ['storage' => $storage, 'error' => $error], null));
    }

    /** Checks an edited file of an existing application. */
    public function checkExisting(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $check = null;
        $error = null;
        try {
            [$payload] = $this->payload($request, (string) $row['name']);
            $check = $this->call('compose.validate', $payload);
        } catch (UserFacingException $e) {
            $error = $e->getMessage();
        }
        $info = null;
        try {
            $info = $this->call('compose.status', ['name' => $row['name']]);
        } catch (AgentException) {
        }
        $siteData = ['siteLinks' => $this->sites->links('compose', (int) $row['id']), 'siteTargets' => \NimVor\Services\ContainerSiteService::composeTargets((array) ($info['services'] ?? [])), 'siteCandidates' => $this->sites->candidates($this->user($request))];
        return $this->render('containers/compose_show', ['row' => $row, 'info' => $info, 'log' => null, 'agentError' => null, 'yaml' => (string) $request->input('yaml', ''), 'env' => (string) $request->input('env', ''), 'check' => $check, 'error' => $error] + $siteData + $this->dashboardData($request, $row, $info), $error === null ? 200 : 422);
    }

    public function redeploy(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $row['id'];
        try {
            [$payload] = $this->payload($request, (string) $row['name']);
            // Public ports approved when the application was created stay approved.
            $payload['allow_public'] = (int) $row['public_ports'] === 1 || $payload['allow_public'];
            $res = $this->call('compose.deploy', $payload, 60);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->apps->deploying((int) $row['id'], (string) ($res['job_id'] ?? ''), (bool) $payload['allow_public']);
        $this->jobs->track((string) ($res['job_id'] ?? ''), 'Deploy application ' . $row['name'], 'compose', (string) $row['name'], $this->userId($request));
        $this->audit->record('compose.deploy', 'compose', (string) $row['name'], AuditLogger::SUCCESS, ['env_names' => self::envNames((string) $payload['env']), 'update' => true]);
        return $this->redirectWithSuccess($to, 'Deploying the new version. If it does not stay up, the previous version is put back.');
    }

    public function control(Request $request, string $id, string $verb): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $to = $request->input('back') === 'dashboard' ? '/containers' : self::PAGE . '/' . $row['id'];
        if (!isset(self::VERBS[$verb])) {
            return $this->redirectWithError($to, 'That is not something NimVor can do with an application.');
        }
        if ((int) $row['suspended'] === 1 && $verb !== 'stop') {
            return $this->redirectWithError($to, $row['name'] . ' is suspended. Resume it first.');
        }
        [$action, $done] = self::VERBS[$verb];
        try {
            $res = $this->call($action, ['name' => $row['name']], 60);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        if ($verb !== 'update') {
            $this->apps->running((int) $row['id'], $verb !== 'stop');
        }
        $this->jobs->track((string) ($res['job_id'] ?? ''), ucfirst($verb) . ' application ' . $row['name'], 'compose', (string) $row['name'], $this->userId($request));
        $this->audit->record($action, 'compose', (string) $row['name'], AuditLogger::SUCCESS, []);
        return $this->redirectWithSuccess($to, $row['name'] . ' is being ' . $done . '. Reload this page in a moment.');
    }

    public function remove(Request $request, string $id): Response
    {
        $row = $this->mine($request, $id);
        if ($row === null) {
            return $this->notFound();
        }
        $to = self::PAGE . '/' . $row['id'];
        $volumes = $request->input('volumes') === '1';
        // Deleting data is its own decision: the name has to be typed.
        if ($volumes && trim($request->string('confirm_name')) !== $row['name']) {
            return $this->redirectWithError($to, 'The application was not removed: to delete its volumes (its data) too, type its name.');
        }
        try {
            $res = $this->call('compose.remove', ['name' => $row['name'], 'volumes' => $volumes], 60);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($to, $e);
        }
        $this->jobs->track((string) ($res['job_id'] ?? ''), 'Remove application ' . $row['name'], 'compose', (string) $row['name'], $this->userId($request));
        $domains = $this->sites->forget('compose', (int) $row['id']);
        $this->apps->delete((int) $row['id']);
        $this->audit->record('compose.remove', 'compose', (string) $row['name'], AuditLogger::SUCCESS, ['volumes' => $volumes, 'websites' => $domains]);
        return $this->redirectWithSuccess(self::PAGE, $row['name'] . ' is being removed.' . ($volumes ? ' Its volumes are deleted.' : ' Its volumes are kept.') . ($domains === [] ? '' : ' The websites ' . implode(', ', $domains) . ' still point at it and now show an error: change their target or delete them under Websites.'));
    }
}
