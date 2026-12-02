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
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
    ) {
        parent::__construct($view, $session);
    }

    private function origin(Request $request): string
    {
        return ($request->isSecure() ? 'https' : 'http') . '://' . $request->header('host', 'localhost');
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
        return $this->render('radio/index', [
            'streams' => $streams, 'summary' => $this->radio->summary($streams), 'agentOk' => $status !== null,
            'origin' => $this->origin($request), 'admin' => ($user['role_scope'] ?? 'all') !== 'own',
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
        return $this->render('radio/show', [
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
