<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\AuditLogger;
use NimVor\Services\RadioService;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;
use NimVor\View\View;

/**
 * Radio services as their owners see them: a customer the streams of their own websites' accounts, an administrator
 * every stream. Each stream has a page with its figures, the controls its owner may use, its player settings and the
 * embeddable player. Servers, ports, the stream count and deleting stay with the administrator (StreamingController).
 */
final class RadioController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly RadioService $radio,
        private readonly \NimVor\Repositories\WebsiteRepository $sites,
        private readonly \NimVor\Services\ServerContext $server,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly \NimVor\Services\RadioProvisioner $provisioner,
        private readonly \NimVor\Services\FeatureService $features,
        private readonly \NimVor\Services\PlanLimits $limits,
    ) {
        parent::__construct($view, $session);
    }

    private function origin(Request $request): string
    {
        return ($request->isSecure() ? 'https' : 'http') . '://' . $request->header('host', 'localhost');
    }

    /**
     * What the person's plan lets them do with radio streams (everything for staff). The routes enforce it; the pages
     * use it to show only what works.
     *
     * @param array<string, mixed> $user
     * @return array<string, bool>
     */
    private function can(array $user): array
    {
        $on = fn (string $f): bool => $this->features->enabledFor($user, $f);
        return ['manage' => $on('radio_manage'), 'control' => $on('radio_control'), 'connection' => $on('radio_connection'), 'player' => $on('radio_player'), 'create' => $on('radio_create')];
    }

    private function notFound(): Response
    {
        return $this->render('errors/error', ['title' => 'Radio service not found', 'message' => 'This radio service does not exist or you do not have access to it.', 'status' => 404], 404);
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $status = $this->radio->status();
        $streams = $status === null ? [] : $this->radio->streamsFor($user, $status);
        $can = $this->can($user);
        $owner = (int) ($user['id'] ?? 0);
        $accounts = [];
        foreach ($this->sites->all($this->server->id(), $user) as $site) {
            $u = (string) ($site['system_user'] ?? '');
            if ($u !== '') {
                $accounts[$u] = $u . ' (' . $site['domain'] . ')';
            }
        }
        $limit = ($user['role_scope'] ?? 'all') === 'own' ? $this->limits->value($owner, 'max_radio_streams') : 0;
        return $this->render('radio/index', [
            'streams' => $streams, 'summary' => $this->radio->summary($streams), 'agentOk' => $status !== null,
            'origin' => $this->origin($request), 'admin' => ($user['role_scope'] ?? 'all') !== 'own', 'can' => $can,
            'accounts' => $accounts, 'installed' => ['icecast' => !empty($status['icecast_installed']), 'shoutcast' => !empty($status['shoutcast_installed'])],
            'streamLimit' => $limit, 'streamCount' => ($user['role_scope'] ?? 'all') === 'own' && $status !== null ? $this->provisioner->countFor($this->limits->owners($owner), $status) : count($streams),
            'listenerCap' => ($user['role_scope'] ?? 'all') === 'own' ? $this->limits->value($owner, 'radio_listeners') : 0,
            'domains' => array_values(array_unique(array_map(static fn ($s): string => (string) $s['domain'], $this->sites->all($this->server->id(), $user)))),
        ]);
    }

    public function show(Request $request, string $id): Response
    {
        $user = $this->user($request);
        $stream = $this->radio->find($user, $id);
        if ($stream === null) {
            return $this->notFound();
        }
        $origin = $this->origin($request);
        $settings = $this->radio->settings($id);
        $agentStatus = (array) $this->radio->status();
        $logs = null;
        if ($request->query('logs') === '1') {
            try {
                $logs = (array) (((array) json_decode((string) json_encode($this->agent->call('streams.logs', ['id' => $id, 'lines' => 100])), true))['lines'] ?? []);
            } catch (AgentException) {
                $logs = [];
            }
        }
        $conn = $this->radio->connection($stream, (string) ($agentStatus['hostname'] ?? 'localhost'), $origin);
        return $this->render('radio/show', [
            'conn' => $conn, 'can' => $this->can($user),
            'stream' => $stream, 'settings' => $settings, 'origin' => $origin, 'admin' => ($user['role_scope'] ?? 'all') !== 'own',
            'streamUrl' => $this->radio->streamUrl($origin, $stream), 'playerUrl' => $this->radio->playerUrl($origin, $stream),
            'embed' => $this->radio->embed($origin, $stream, $settings), 'history' => $this->radio->history($id), 'uptime' => $this->radio->uptime($id),
            'quota' => $this->radio->quotaOf((string) $stream['user']), 'proxyReady' => (bool) ($agentStatus['proxy_ready'] ?? false), 'host' => (string) ($agentStatus['hostname'] ?? 'localhost'), 'logs' => $logs, 'revealed' => $request->attribute('revealed'),
        ]);
    }

    /** @param callable(array<string, mixed>): string $fn */
    private function act(Request $request, string $id, callable $fn): Response
    {
        $back = '/radio-services/' . rawurlencode($id);
        $stream = $this->radio->find($this->user($request), $id);
        if ($stream === null) {
            return $this->notFound();
        }
        try {
            return $this->redirectWithSuccess($back, $fn($stream));
        } catch (ValidationException $e) {
            return $this->backWithErrors($back, $e, $request->all());
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure($back, $e);
        }
    }

    public function control(Request $request, string $id): Response
    {
        return $this->act($request, $id, function (array $stream) use ($request): string {
            $action = $request->string('action');
            if (!in_array($action, ['start', 'stop', 'restart'], true)) {
                throw new ValidationException(['action' => 'Choose start, stop or restart.']);
            }
            $this->agent->call('streams.control', ['id' => $stream['id'], 'action' => $action], 60);
            $this->audit->record('streams.' . $action, 'stream', (string) $stream['id'], AuditLogger::SUCCESS, ['by' => 'owner']);
            return ['start' => 'Your stream was started.', 'stop' => 'Your stream was stopped.', 'restart' => 'Your stream was restarted.'][$action];
        });
    }

    /** An owner creates a stream of their own (plan: "create and delete own streams", at most the plan's number of streams). */
    public function create(Request $request): Response
    {
        try {
            $r = $this->provisioner->create($this->user($request), $request->all(), false);
        } catch (ValidationException $e) {
            return $this->backWithErrors('/radio-services', $e, $request->all());
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/radio-services', $e);
        }
        $id = (string) ($r['stream']['id'] ?? '');
        return $this->redirectWithSuccess($id !== '' ? '/radio-services/' . rawurlencode($id) : '/radio-services', $r['message'] . ' Show the source password below for your broadcasting software.');
    }

    public function delete(Request $request, string $id): Response
    {
        $stream = $this->radio->find($this->user($request), $id);
        if ($stream === null) {
            return $this->notFound();
        }
        try {
            return $this->redirectWithSuccess('/radio-services', $this->provisioner->remove($this->user($request), (string) $stream['id'], false));
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/radio-services/' . rawurlencode($id), $e);
        }
    }

    /** The stream settings an owner may change: its name, audio format and declared bitrate. */
    public function settings(Request $request, string $id): Response
    {
        return $this->act($request, $id, function (array $stream) use ($request): string {
            $name = trim($request->string('name'));
            $format = $request->string('format');
            $bitrate = (int) $request->input('bitrate_kbps', 0);
            if ($name === '' || mb_strlen($name) > 60 || preg_match('/[<>&"\'\x00-\x1f]/u', $name)) {
                throw new ValidationException(['name' => 'Use 1–60 characters, without < > & or quotes.']);
            }
            if (!in_array($format, $stream['kind'] === 'shoutcast' ? ['mp3', 'aac'] : ['mp3', 'aac', 'ogg', 'opus'], true)) {
                throw new ValidationException(['format' => 'Choose one of the formats offered.']);
            }
            if ($bitrate < 0 || $bitrate > 512) {
                throw new ValidationException(['bitrate_kbps' => 'Use 0 (unknown) to 512 kbps.']);
            }
            $this->agent->call('streams.update', ['id' => $stream['id'], 'name' => $name, 'format' => $format, 'bitrate_kbps' => $bitrate], 60);
            $this->audit->record('streams.update', 'stream', (string) $stream['id'], AuditLogger::SUCCESS, ['by' => 'owner']);
            return 'Your stream settings were saved and the stream restarted.';
        });
    }

    public function player(Request $request, string $id): Response
    {
        return $this->act($request, $id, function (array $stream) use ($request): string {
            $this->radio->saveSettings((string) $stream['id'], $request->all());
            return 'The player settings were saved. Copy the new embed code below.';
        });
    }

    /** Shows the connection details with the source password on this one page (recorded; nothing is kept). */
    public function secrets(Request $request, string $id): Response
    {
        $stream = $this->radio->find($this->user($request), $id);
        if ($stream === null) {
            return $this->notFound();
        }
        try {
            $secrets = (array) json_decode((string) json_encode($this->agent->call('streams.secrets', ['id' => $id])), true);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/radio-services/' . rawurlencode($id), $e);
        }
        $this->audit->record('streams.secrets', 'stream', $id, AuditLogger::SUCCESS, ['by' => 'owner']);
        // Only the broadcaster's (source) password goes to an owner: the administration password stays with the server's staff.
        $admin = ($this->user($request)['role_scope'] ?? 'all') !== 'own';
        $revealed = ['source_password' => (string) $secrets['source_password']] + ($admin ? ['admin_password' => (string) $secrets['admin_password']] : []);
        return $this->show($request->withAttribute('revealed', $revealed), $id);
    }
}
