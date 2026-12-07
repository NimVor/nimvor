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
use NimVor\Services\JobTracker;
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
        private readonly JobTracker $jobs,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request, ?array $preview = null): Response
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
        return $this->render('server/webserver', [
            'status' => $status,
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
    private const BACK_JAVA = '/server/web-server#ws-tab-java';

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
            $res = (array) json_decode((string) json_encode($this->agent->call('webserver.switch', ['to' => $to, 'sites' => $this->enabledSpecs($request), 'accept_unmanaged' => $request->string('accept_unmanaged') === '1'], 60)), true);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK_ENGINES, $e);
        }
        $this->audit->record('webserver.switch', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['to' => $to], $this->userId($request));
        if (!empty($res['job_id'])) {
            $this->jobs->track((string) $res['job_id'], 'Switch the web server to ' . ($to === 'apache' ? 'Apache' : 'Nginx'), 'server', (string) $this->server->id(), $this->userId($request));
            $this->flashJob((string) $res['job_id']);
        }
        return $this->redirectWithSuccess(self::BACK_ENGINES, 'Switching the web server to ' . ($to === 'apache' ? 'Apache' : 'Nginx') . ': every step is checked in turn and the switch stops at the first one that fails. The panel may be unreachable for a few seconds at the end.');
    }

    /** Installs Tomcat from the distribution's packages (a job); its connectors end up on 127.0.0.1 only. */
    public function tomcatInstall(Request $request): Response
    {
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('tomcat.install', [], 60)), true);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK_JAVA, $e);
        }
        $this->audit->record('tomcat.install', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, [], $this->userId($request));
        if (!empty($res['job_id'])) {
            $this->jobs->track((string) $res['job_id'], 'Install Tomcat', 'server', (string) $this->server->id(), $this->userId($request));
            $this->flashJob((string) $res['job_id']);
            return $this->redirectWithSuccess(self::BACK_JAVA, 'Installing Tomcat. Its connectors will listen on 127.0.0.1 only.');
        }
        return $this->redirectWithSuccess(self::BACK_JAVA, 'Tomcat is already installed.');
    }

    /** Makes Tomcat's connectors listen on 127.0.0.1 only (server.xml is changed in one validated step and Tomcat restarted). */
    public function tomcatRestrict(Request $request): Response
    {
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('tomcat.restrict_to_loopback', [], 90)), true);
        } catch (AgentException $e) {
            return $this->redirectWithFailure(self::BACK_JAVA, $e);
        }
        $this->audit->record('tomcat.restrict_to_loopback', 'server', (string) $this->server->id(), AuditLogger::SUCCESS, ['changed' => !empty($res['changed'])], $this->userId($request));
        return $this->redirectWithSuccess(self::BACK_JAVA, !empty($res['changed']) ? 'Tomcat now listens on 127.0.0.1 only.' : 'Tomcat already listened on 127.0.0.1 only.');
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
