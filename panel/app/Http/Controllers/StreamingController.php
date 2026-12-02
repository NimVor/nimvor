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
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;
use NimVor\View\View;

/**
 * Streaming servers (Icecast, SHOUTcast) for website accounts. The agent runs each one as the account on a port of its
 * own and keeps its passwords; the panel lists them, starts, stops and deletes them, opens their port in the firewall
 * and shows the passwords to administrators on request (every time is recorded in the audit log).
 */
final class StreamingController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly JobTracker $jobs,
        private readonly WebsiteRepository $sites,
        private readonly ServerContext $server,
        private readonly \NimVor\Services\RadioService $radio,
    ) {
        parent::__construct($view, $session);
    }

    /** @return array<string, mixed>|null */
    private function status(): ?array
    {
        try {
            return (array) json_decode((string) json_encode($this->agent->call('streams.status')), true);
        } catch (AgentException) {
            return null;
        }
    }

    /** @param array<string, mixed> $extra */
    private function page(Request $request, array $extra = []): Response
    {
        $accounts = [];
        foreach ($this->sites->all($this->server->id(), $this->user($request)) as $site) {
            $u = (string) ($site['system_user'] ?? '');
            if ($u !== '') {
                $accounts[$u] = $u . ' (' . $site['domain'] . ')';
            }
        }
        $status = $this->status();
        $user = $this->user($request);
        $streams = $status === null ? [] : $this->radio->streamsFor($user, $status);
        $owners = $this->radio->owners();
        foreach ($streams as $i => $st) {
            $streams[$i]['customer'] = $owners[(string) $st['user']]['customer'] ?? '';
        }
        // Filters and sorting of the table of all streams.
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $kind = (string) $request->query('kind', '');
        $state = (string) $request->query('state', '');
        $account = (string) $request->query('account', '');
        $sort = (string) $request->query('sort', 'name');
        $filtered = array_values(array_filter($streams, static function (array $st) use ($q, $kind, $state, $account): bool {
            if ($kind !== '' && $st['kind'] !== $kind) {
                return false;
            }
            if ($account !== '' && $st['user'] !== $account) {
                return false;
            }
            if ($state === 'online' && empty($st['online'])) {
                return false;
            }
            if ($state === 'offline' && !empty($st['online'])) {
                return false;
            }
            if ($state === 'stopped' && !empty($st['active'])) {
                return false;
            }
            return $q === '' || str_contains(mb_strtolower($st['name'] . ' ' . $st['id'] . ' ' . $st['user'] . ' ' . $st['customer'] . ' ' . $st['mount']), $q);
        }));
        $keys = ['name' => 'name', 'customer' => 'customer', 'type' => 'kind', 'port' => 'port', 'listeners' => 'listeners', 'bandwidth' => 'month_bytes'];
        $key = $keys[$sort] ?? 'name';
        $desc = in_array($sort, ['listeners', 'bandwidth'], true);
        usort($filtered, static function (array $a, array $b) use ($key, $desc): int {
            $r = ($a[$key] ?? 0) <=> ($b[$key] ?? 0);
            return $desc ? -$r : $r;
        });
        return $this->render('streaming/index', [
            'status' => $status, 'accounts' => $accounts, 'streams' => $filtered, 'summary' => $this->radio->summary($streams),
            'filters' => ['q' => $q, 'kind' => $kind, 'state' => $state, 'account' => $account, 'sort' => $sort],
            'origin' => $this->origin($request),
            'accountChoices' => (static function (array $owners): array {
                $out = [];
                foreach ($owners as $account => $o) {
                    $out[$account] = ($o['customer'] !== '' ? $o['customer'] . ' — ' : '') . $account;
                }
                asort($out);
                return $out;
            })($owners),
        ] + $extra);
    }

    private function origin(Request $request): string
    {
        return ($request->isSecure() ? 'https' : 'http') . '://' . $request->header('host', 'localhost');
    }

    public function index(Request $request): Response
    {
        return $this->page($request);
    }

    private function act(Request $request, callable $fn): Response
    {
        try {
            return $this->redirectWithSuccess('/streaming', $fn());
        } catch (ValidationException $e) {
            return $this->backWithErrors('/streaming', $e, $request->all());
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/streaming', $e);
        }
    }

    private function streamId(string $id): string
    {
        if (!preg_match('/^(ic|sc)-[0-9a-f]{8}$/', $id)) {
            throw new UserFacingException('That is not a stream.', status: 404);
        }
        return $id;
    }

    /**
     * Opens a stream's port in the firewall and keeps the change at once: a stream is useless with its port shut, and
     * the guard that undoes firewall changes after two minutes exists for changes that could lock an administrator out.
     * Returns a sentence for the administrator; a failure never fails the stream's creation.
     */
    private function openFirewall(string $ports, string $id): string
    {
        try {
            $res = (array) $this->agent->call('firewall.allow_ports', ['ports' => [['port' => $ports, 'proto' => 'tcp']], 'comment' => 'Stream ' . $id], 90);
            $pending = (array) ($res['pending'] ?? []);
            if (!empty($pending['id'])) {
                $this->agent->call('security.confirm', ['id' => (string) $pending['id']]);
            }
            $this->audit->record('firewall.allow_ports', 'server', 'security', AuditLogger::SUCCESS, ['ports' => [$ports], 'via' => 'streaming']);
            return empty($res['changed']) ? 'Its port ' . $ports . ' was already open in the firewall.' : 'Port ' . $ports . '/tcp was opened in the firewall.';
        } catch (AgentException | UserFacingException $e) {
            return 'Its port ' . $ports . ' could not be opened in the firewall automatically (' . $e->getMessage() . '): use "Open port" in the stream\'s menu.';
        }
    }

    /** Closes the port a stream had opened (the rule NimVor made for it; a rule of the administrator's own is left alone). */
    private function closeFirewall(string $ports, string $id): string
    {
        try {
            $st = (array) json_decode((string) json_encode($this->agent->call('firewall.status')), true);
            if (empty($st['installed'])) {
                return '';
            }
            $own = null;
            $byPort = null;
            foreach ((array) ($st['rules'] ?? []) as $rule) {
                if (($rule['action'] ?? '') !== 'allow' || ($rule['port'] ?? '') !== $ports || !empty($rule['protected']) || ($rule['from'] ?? '') !== '') {
                    continue;
                }
                if (($rule['comment'] ?? '') === 'Stream ' . $id) {
                    $own = $rule;
                } elseif (in_array($rule['proto'] ?? '', ['tcp', ''], true)) {
                    $byPort ??= $rule;
                }
            }
            $rule = $own ?? $byPort;
            if ($rule === null) {
                return '';
            }
            $res = (array) $this->agent->call('firewall.rule_delete', ['spec' => (string) $rule['spec']], 90);
            $pending = (array) ($res['pending'] ?? []);
            if (!empty($pending['id'])) {
                $this->agent->call('security.confirm', ['id' => (string) $pending['id']]);
            }
            $this->audit->record('firewall.rule_delete', 'server', 'security', AuditLogger::SUCCESS, ['ports' => [$ports], 'via' => 'streaming']);
            return ' Port ' . $ports . '/tcp was closed in the firewall.';
        } catch (AgentException | UserFacingException $e) {
            return ' Its firewall rule for port ' . $ports . ' could not be removed (' . $e->getMessage() . '): remove it under Security → Firewall.';
        }
    }

    public function installIcecast(Request $request): Response
    {
        try {
            $res = (array) $this->agent->call('packages.install', ['names' => ['icecast2']]);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/streaming', $e);
        }
        $this->jobs->track((string) $res['job_id'], 'Install Icecast', 'server', (string) $this->server->id(), $this->userId($request));
        $this->audit->record('packages.install', 'server', 'streaming', AuditLogger::SUCCESS, ['names' => ['icecast2']]);
        $this->flashJob((string) $res['job_id']);
        return $this->redirectWithSuccess('/streaming', 'Installing Icecast. Then create a stream below.');
    }

    public function installShoutcast(Request $request): Response
    {
        return $this->act($request, function () use ($request): string {
            if ($request->input('confirm_licence') !== '1') {
                throw new ValidationException(['confirm_licence' => 'Confirm that you accept the SHOUTcast licence.']);
            }
            $res = (array) $this->agent->call('streams.install_shoutcast', ['confirm_licence' => true], 240);
            $this->audit->record('streams.install_shoutcast', 'server', 'streaming', AuditLogger::SUCCESS, ['sha256' => $res['sha256'] ?? null]);
            return 'SHOUTcast was downloaded from shoutcast.com and installed.' . (isset($res['sha256']) ? ' SHA-256 of the program: ' . $res['sha256'] . '.' : '');
        });
    }

    public function create(Request $request): Response
    {
        return $this->act($request, function () use ($request): string {
            $kind = $request->string('kind');
            $account = $request->string('user');
            $name = trim($request->string('name'));
            $listeners = (int) $request->input('max_listeners', 100);
            if (!in_array($kind, ['icecast', 'shoutcast'], true)) {
                throw new ValidationException(['kind' => 'Choose Icecast or SHOUTcast.']);
            }
            if ($account === '') {
                throw new ValidationException(['user' => 'Choose the account the stream is for.']);
            }
            if ($name === '' || mb_strlen($name) > 60) {
                throw new ValidationException(['name' => 'Give the stream a name of up to 60 characters.']);
            }
            if ($listeners < 1 || $listeners > 10000) {
                throw new ValidationException(['max_listeners' => 'Use 1 to 10000 listeners.']);
            }
            $cap = $this->radio->listenerCap($account);
            if ($cap > 0 && $listeners > $cap) {
                throw new ValidationException(['max_listeners' => 'The customer\'s plan allows up to ' . $cap . ' listeners per stream.']);
            }
            $format = $request->string('format', 'mp3');
            $bitrate = (int) $request->input('bitrate_kbps', 128);
            $mount = strtolower(trim($request->string('mount')));
            if (!in_array($format, ['mp3', 'aac', 'ogg', 'opus'], true) || ($kind === 'shoutcast' && !in_array($format, ['mp3', 'aac'], true))) {
                throw new ValidationException(['format' => 'Choose MP3 or AAC (Icecast also takes Ogg and Opus).']);
            }
            if ($bitrate < 0 || $bitrate > 512) {
                throw new ValidationException(['bitrate_kbps' => 'Use 0 (unknown) to 512 kbps.']);
            }
            if ($kind === 'icecast' && $mount !== '' && !preg_match('#^/[a-z0-9][a-z0-9._-]{0,39}$#', $mount)) {
                throw new ValidationException(['mount' => 'Use a path such as /live: lowercase letters, digits, dot, dash or underscore.']);
            }
            $params = ['kind' => $kind, 'user' => $account, 'name' => $name, 'max_listeners' => $listeners, 'format' => $format, 'bitrate_kbps' => $bitrate];
            if ($kind === 'icecast' && $mount !== '') {
                $params['mount'] = $mount;
            }
            $res = (array) $this->agent->call('streams.create', $params, 90);
            $this->audit->record('streams.create', 'stream', (string) ($res['id'] ?? ''), AuditLogger::SUCCESS, ['kind' => $kind, 'user' => $account, 'port' => $res['port'] ?? null]);
            $opened = $this->openFirewall((string) ($res['ports'] ?? (string) ($res['port'] ?? '')), (string) ($res['id'] ?? ''));
            return 'Stream created on port ' . (int) ($res['port'] ?? 0) . '. ' . $opened . ' ' . (!empty($res['proxy_error']) ? 'Its HTTPS address could not be set up: ' . $res['proxy_error'] . ' ' : '') . 'Give the passwords to the broadcaster.';
        });
    }

    public function control(Request $request, string $id): Response
    {
        return $this->act($request, function () use ($request, $id): string {
            $action = $request->string('action');
            if (!in_array($action, ['start', 'stop', 'restart'], true)) {
                throw new ValidationException(['action' => 'Choose start, stop or restart.']);
            }
            $this->agent->call('streams.control', ['id' => $this->streamId($id), 'action' => $action], 60);
            $this->audit->record('streams.' . $action, 'stream', $id);
            return ['start' => 'Stream started.', 'stop' => 'Stream stopped.', 'restart' => 'Stream restarted.'][$action];
        });
    }

    /** Starts or stops every stream of one server software (all SHOUTcast or all Icecast streams). */
    public function controlKind(Request $request, string $kind): Response
    {
        return $this->act($request, function () use ($request, $kind): string {
            $action = $request->string('action');
            if (!in_array($kind, ['icecast', 'shoutcast'], true) || !in_array($action, ['start', 'stop'], true)) {
                throw new ValidationException(['action' => 'Choose start or stop.']);
            }
            $done = 0;
            $failed = [];
            foreach ((array) ($this->status()['streams'] ?? []) as $s) {
                if (($s['kind'] ?? '') !== $kind || (($action === 'start') === !empty($s['active']))) {
                    continue;
                }
                try {
                    $this->agent->call('streams.control', ['id' => (string) $s['id'], 'action' => $action], 60);
                    $this->audit->record('streams.' . $action, 'stream', (string) $s['id'], AuditLogger::SUCCESS, ['via' => 'all']);
                    $done++;
                } catch (AgentException | UserFacingException $e) {
                    $failed[] = (string) $s['name'];
                }
            }
            if ($failed !== []) {
                throw new UserFacingException(($done > 0 ? $done . ' stream(s) changed, but ' : '') . 'these did not ' . $action . ': ' . implode(', ', $failed) . '. Open one for the reason.');
            }
            return $done === 0 ? 'Nothing to ' . $action . '.' : ($action === 'start' ? 'Started ' : 'Stopped ') . $done . ' stream(s).';
        });
    }

    public function update(Request $request, string $id): Response
    {
        if ($request->input('back') === 'detail' && preg_match('/^(ic|sc)-[0-9a-f]{8}$/', $id)) {
            $to = '/radio-services/' . $id;
            try {
                return $this->redirectWithSuccess($to, $this->doUpdate($request, $id));
            } catch (ValidationException $e) {
                return $this->backWithErrors($to, $e, $request->all());
            } catch (UserFacingException $e) {
                return $this->redirectWithFailure($to, $e);
            }
        }
        return $this->act($request, fn (): string => $this->doUpdate($request, $id));
    }

    private function doUpdate(Request $request, string $id): string
    {
        return (function () use ($request, $id): string {
            $params = ['id' => $this->streamId($id)];
            if ($request->input('max_listeners') !== null && $request->input('max_listeners') !== '') {
                $n = (int) $request->input('max_listeners');
                if ($n < 1 || $n > 10000) {
                    throw new ValidationException(['max_listeners' => 'Use 1 to 10000 listeners.']);
                }
                $params['max_listeners'] = $n;
            }
            if ($request->input('rotate_passwords') === '1') {
                $params['rotate_passwords'] = true;
            }
            if (isset($params['max_listeners'])) {
                foreach ((array) ($this->status()['streams'] ?? []) as $st) {
                    $cap = ($st['id'] ?? '') === $id ? $this->radio->listenerCap((string) $st['user']) : 0;
                    if ($cap > 0 && $params['max_listeners'] > $cap) {
                        throw new ValidationException(['max_listeners' => 'The customer\'s plan allows up to ' . $cap . ' listeners per stream.']);
                    }
                }
            }
            $mount = strtolower(trim($request->string('mount')));
            if ($mount !== '') {
                if (!preg_match('#^/[a-z0-9][a-z0-9._-]{0,39}$#', $mount)) {
                    throw new ValidationException(['mount' => 'Use a path such as /live: lowercase letters, digits, dot, dash or underscore.']);
                }
                $params['mount'] = $mount;
            }
            if ($request->input('back') === 'detail' && $request->input('extra_mounts') !== null) {
                $extra = array_values(array_unique(preg_split('/[\s,]+/', strtolower(trim((string) $request->input('extra_mounts'))), -1, PREG_SPLIT_NO_EMPTY) ?: []));
                foreach ($extra as $m) {
                    if (!preg_match('#^/[a-z0-9][a-z0-9._-]{0,39}$#', $m)) {
                        throw new ValidationException(['extra_mounts' => $m . ' is not a valid mountpoint. Use paths such as /rock, separated by commas.']);
                    }
                }
                if (count($extra) > 4) {
                    throw new ValidationException(['extra_mounts' => 'At most 4 extra mountpoints.']);
                }
                $params['extra_mounts'] = $extra;
            }
            if (count($params) === 1) {
                throw new UserFacingException('Nothing to change.');
            }
            $this->agent->call('streams.update', $params, 60);
            $this->audit->record('streams.update', 'stream', $id, AuditLogger::SUCCESS, ['rotated' => isset($params['rotate_passwords']), 'max_listeners' => $params['max_listeners'] ?? null]);
            return isset($params['rotate_passwords']) ? 'The stream has new passwords and was restarted.' : 'The stream was updated and restarted.';
        })();
    }

    /** Shows the passwords once, on the page that answers this request (nothing is stored in the session). */
    public function secrets(Request $request, string $id): Response
    {
        try {
            $secrets = (array) json_decode((string) json_encode($this->agent->call('streams.secrets', ['id' => $this->streamId($id)])), true);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/streaming', $e);
        }
        $this->audit->record('streams.secrets', 'stream', $id);
        return $this->page($request, ['revealed' => $secrets]);
    }

    /** Opens the stream's port again (for a rule that was removed, or a firewall installed later). */
    public function firewall(Request $request, string $id): Response
    {
        return $this->act($request, function () use ($id): string {
            $this->streamId($id);
            $status = $this->status() ?? throw new UserFacingException('The server did not answer.');
            $ports = null;
            foreach ((array) ($status['streams'] ?? []) as $s) {
                if (($s['id'] ?? '') === $id) {
                    $ports = (string) $s['ports'];
                }
            }
            if ($ports === null) {
                throw new UserFacingException('That stream does not exist.', status: 404);
            }
            return $this->openFirewall($ports, $id);
        });
    }

    public function delete(Request $request, string $id): Response
    {
        return $this->act($request, function () use ($id): string {
            $res = (array) $this->agent->call('streams.remove', ['id' => $this->streamId($id)], 90);
            $this->radio->forget($id);
            $this->audit->record('streams.remove', 'stream', $id);
            return 'The stream was deleted.' . $this->closeFirewall((string) ($res['ports'] ?? ''), $id);
        });
    }
}
