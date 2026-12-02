<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Repositories\WebsiteRepository;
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
