<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
use NimVor\Services\AuditLogger;
use NimVor\Services\ServerContext;
use NimVor\Services\WebsiteService;
use NimVor\View\View;

/**
 * Server → Web Server: which web server runs the websites, which one owns ports 80 and 443, the state and resource use of
 * each supported engine (Nginx, Apache, OpenLiteSpeed) and which web server and runtime each website uses. Read-only: Nginx
 * is the default and the only engine NimVor builds website configuration for; starting, stopping and reloading it, and its
 * tuning, stay on the Nginx page and the Services page, with the same checks.
 */
final class WebServerController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly WebsiteRepository $sites,
        private readonly ServerContext $server,
        private readonly AuditLogger $audit,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request, ?array $preview = null, ?array $probe = null): Response
    {
        $status = null;
        try {
            $status = (array) json_decode((string) json_encode($this->agent->call('webserver.status', [], 30)), true);
        } catch (AgentException) {
            // An older agent or one that does not answer: the page says so.
        }
        $tomcat = null;
        try {
            $tomcat = (array) json_decode((string) json_encode($this->agent->call('tomcat.status', [], 30)), true);
        } catch (AgentException) {
        }
        $stage = null;
        try {
            $stage = (array) json_decode((string) json_encode($this->agent->call('webserver.stage_status', [], 30)), true);
        } catch (AgentException) {
        }
        return $this->render('server/webserver', [
            'status' => $status,
            'stage' => $stage,
            'probe' => $probe,
            'tomcat' => $tomcat,
            'preview' => $preview,
            'runtimes' => $this->runtimes($this->user($request)),
        ]);
    }

    /**
     * Previews the Apache virtual hosts the websites would get, with what cannot be translated. Read-only: the agent
     * renders text and writes nothing, and nothing is stored.
     */
    public function preview(Request $request): Response
    {
        $specs = [];
        foreach ($this->sites->all($this->server->id(), $this->user($request)) as $site) {
            $specs[] = WebsiteService::spec($site, false);
        }
        $previews = [];
        try {
            foreach (array_chunk($specs, 100) as $chunk) {
                $res = (array) json_decode((string) json_encode($this->agent->call('sites.apache_preview', ['sites' => $chunk], 60)), true);
                foreach ((array) ($res['previews'] ?? []) as $p) {
                    $previews[] = (array) $p;
                }
            }
        } catch (AgentException $e) {
            return $this->redirectWithFailure('/server/web-server', $e);
        }
        return $this->index($request, ['sites' => $previews]);
    }

    private const BACK = '/server/web-server#ws-tab-migration';
    private const BACK_ENGINES = '/server/web-server#ws-tab-engines';

    /** @return list<array<string, mixed>> the agent specs of the enabled websites */
    private function enabledSpecs(Request $request): array
    {
        $specs = [];
        foreach ($this->sites->all($this->server->id(), $this->user($request)) as $site) {
            if (!empty($site['enabled'])) {
                $specs[] = WebsiteService::spec($site, false);
            }
        }
        return $specs;
    }

    /**
     * Switches the web server (a background task). The agent only does it when every condition of the checklist is met, writes
     * and tests the new configuration while the old server serves, archives Nginx's configuration, compares every website and
     * the panel before and after, and puts Nginx back on any failure.
     */
    public function switchEngine(Request $request): Response
    {
        $to = (string) $request->input('to', '');
        if (!in_array($to, ['apache', 'nginx'], true)) {
            return $this->redirectWithError(self::BACK_ENGINES, 'Choose Apache or Nginx.');
        }
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('webserver.switch', ['to' => $to, 'sites' => $this->enabledSpecs($request)], 60)), true);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK_ENGINES, $e);
        }
        $this->audit->record('webserver.switch', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['to' => $to], $this->userId($request));
        if (!empty($res['job_id'])) {
            $this->flashJob((string) $res['job_id']);
        }
        return $this->redirectWithSuccess(self::BACK_ENGINES, 'Switching the web server to ' . ($to === 'apache' ? 'Apache' : 'Nginx') . '. The panel may be unreachable for a few seconds; if the new server does not answer like the old one, the old one is started again.');
    }

    /** Installs Apache (program and modules only; no Apache service is started or enabled). A background task. */
    public function stageInstall(Request $request): Response
    {
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('webserver.apache_install', [], 60)), true);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK, $e);
        }
        $this->audit->record('webserver.apache_install', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, [], $this->userId($request));
        if (!empty($res['job_id'])) {
            $this->flashJob((string) $res['job_id']);
            return $this->redirectWithSuccess(self::BACK, 'Installing Apache. It is not started: Nginx keeps ports 80 and 443.');
        }
        return $this->redirectWithSuccess(self::BACK, 'Apache is already installed.');
    }

    /** Writes the translated virtual hosts into the staging instance (validated by Apache's own test, rolled back if refused). */
    public function stageApply(Request $request): Response
    {
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('webserver.stage_apply', ['sites' => $this->enabledSpecs($request)], 120)), true);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK, $e);
        }
        $this->audit->record('webserver.stage_apply', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['staged' => (int) ($res['staged'] ?? 0), 'panel' => !empty($res['panel_staged'])], $this->userId($request));
        $unsupported = array_filter((array) ($res['panel_findings'] ?? []), static fn ($f): bool => in_array(((array) $f)['level'] ?? '', ['unsupported', 'invalid'], true));
        return $this->redirectWithSuccess(self::BACK, (int) ($res['staged'] ?? 0) . ' website(s)' . (!empty($res['panel_staged']) ? ' and the panel\'s own site' : '') . ' staged on Apache (loopback only). Nginx still serves everything.' . ($unsupported !== [] ? ' The panel\'s site has parts that are not translated yet: see the staging card.' : ''));
    }

    public function stageControl(Request $request): Response
    {
        $op = (string) $request->input('op', '');
        if (!in_array($op, ['start', 'stop', 'restart'], true)) {
            return $this->redirectWithError(self::BACK, 'Choose start, stop or restart.');
        }
        try {
            $this->agent->call('webserver.stage_control', ['op' => $op], 60);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK, $e);
        }
        $this->audit->record('webserver.stage_' . $op, 'server', (string) $this->server->id(), AuditLogger::SUCCESS, [], $this->userId($request));
        return $this->redirectWithSuccess(self::BACK, 'The staging Apache was ' . ($op === 'stop' ? 'stopped' : ($op === 'start' ? 'started' : 'restarted')) . '.');
    }

    /** Installs Tomcat from the distribution's packages (a job); its connectors end up on 127.0.0.1 only. */
    public function tomcatInstall(Request $request): Response
    {
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('tomcat.install', [], 60)), true);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK, $e);
        }
        $this->audit->record('tomcat.install', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, [], $this->userId($request));
        if (!empty($res['job_id'])) {
            $this->flashJob((string) $res['job_id']);
            return $this->redirectWithSuccess(self::BACK, 'Installing Tomcat. Its connectors will listen on 127.0.0.1 only.');
        }
        return $this->redirectWithSuccess(self::BACK, 'Tomcat is already installed.');
    }

    /** Makes Tomcat's connectors listen on 127.0.0.1 only (server.xml is changed in one validated step and Tomcat restarted). */
    public function tomcatRestrict(Request $request): Response
    {
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('tomcat.restrict_to_loopback', [], 90)), true);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK, $e);
        }
        $this->audit->record('tomcat.restrict_to_loopback', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['changed' => !empty($res['changed'])], $this->userId($request));
        return $this->redirectWithSuccess(self::BACK, !empty($res['changed']) ? 'Tomcat now listens on 127.0.0.1 only.' : 'Tomcat already listened on 127.0.0.1 only.');
    }

    public function stageRemove(Request $request): Response
    {
        try {
            $this->agent->call('webserver.stage_remove', [], 60);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK, $e);
        }
        $this->audit->record('webserver.stage_remove', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, [], $this->userId($request));
        return $this->redirectWithSuccess(self::BACK, 'The Apache staging configuration was removed.');
    }

    /** Requests every staged website from Apache (staging) and from Nginx, both on the loopback address, and compares the answers. */
    public function stageProbe(Request $request): Response
    {
        try {
            $st = (array) json_decode((string) json_encode($this->agent->call('webserver.stage_status', [], 30)), true);
            $domains = array_values(array_map('strval', (array) ($st['sites'] ?? [])));
            $panel = !empty($st['panel_staged']);
            if ($domains === [] && !$panel) {
                return $this->redirectWithError(self::BACK, 'Nothing is staged yet. Stage the websites first.');
            }
            $res = (array) json_decode((string) json_encode($this->agent->call('webserver.stage_probe', ['domains' => $domains, 'panel' => $panel], 120)), true);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK, $e);
        }
        return $this->index($request, null, ['results' => array_map(static fn ($r): array => (array) $r, (array) ($res['results'] ?? [])), 'panel' => isset($res['panel']) ? (array) $res['panel'] : null]);
    }

    /**
     * What each website runs on: the web server that serves it (always the active one) and how its application runs.
     *
     * @param array<string, mixed> $user
     * @return list<array{domain: string, kind: string, runtime: string, detail: string}>
     */
    private function runtimes(array $user): array
    {
        $out = [];
        foreach ($this->sites->all($this->server->id(), $user) as $site) {
            $kind = (string) ($site['kind'] ?? '');
            [$runtime, $detail] = match ($kind) {
                'php' => ['PHP-FPM' . ((string) ($site['php_version'] ?? '') !== '' ? ' ' . $site['php_version'] : ''), 'through a Unix socket, one pool per website'],
                'proxy' => ['Reverse proxy', (string) ($site['proxy_pass'] ?? '')],
                'static' => ['Static files', 'no application runtime'],
                default => [$kind !== '' ? ucfirst($kind) : 'Unknown', ''],
            };
            $out[] = ['domain' => (string) $site['domain'], 'kind' => $kind, 'runtime' => $runtime, 'detail' => $detail];
        }
        return $out;
    }
}
