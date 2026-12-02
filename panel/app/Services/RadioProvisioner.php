<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;

/**
 * Creating and deleting radio streams, for administrators (any account, any port) and for customers (their own
 * accounts, within their plan). Both go through here so the checks, the audit records and the firewall are the same.
 * Whether a customer may create at all is the plan's feature "Radio: create and delete own streams" (enforced on the
 * routes); how many they may have, how many listeners and how much traffic are the plan's limits (enforced here).
 */
final class RadioProvisioner
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly Connection $db,
        private readonly ServerContext $server,
        private readonly RadioService $radio,
        private readonly PlanLimits $limits,
    ) {
    }

    /**
     * Creates a stream and opens its port.
     *
     * @param array<string, mixed> $actor the signed-in user
     * @param array<string, mixed> $in kind, user (account), name, max_listeners, format, bitrate_kbps, mount, hostname, port
     * @return array{stream: array<string, mixed>, message: string}
     */
    public function create(array $actor, array $in, bool $admin): array
    {
        $kind = (string) ($in['kind'] ?? '');
        $account = (string) ($in['user'] ?? '');
        $name = trim((string) ($in['name'] ?? ''));
        $listeners = (int) ($in['max_listeners'] ?? 100);
        $format = (string) ($in['format'] ?? 'mp3');
        $bitrate = (int) ($in['bitrate_kbps'] ?? 128);
        $mount = strtolower(trim((string) ($in['mount'] ?? '')));
        $hostname = strtolower(trim((string) ($in['hostname'] ?? '')));
        $port = (int) ($in['port'] ?? 0);
        $status = $this->radio->status() ?? throw new UserFacingException('The streaming service did not answer. Try again in a moment.');

        if (!in_array($kind, ['icecast', 'shoutcast'], true)) {
            throw new ValidationException(['kind' => 'Choose Icecast or SHOUTcast.']);
        }
        if (empty($status[$kind . '_installed'])) {
            throw new ValidationException(['kind' => ($kind === 'icecast' ? 'Icecast' : 'SHOUTcast') . ' is not installed on this server.']);
        }
        if ($account === '' || ($admin ? !isset($this->radio->owners()[$account]) : !in_array($account, $this->radio->accounts($actor), true))) {
            throw new ValidationException(['user' => $admin ? 'Choose the customer account the stream is for.' : 'Choose one of your own accounts.']);
        }
        if ($name === '' || mb_strlen($name) > 60 || preg_match('/[<>&"\'\x00-\x1f]/u', $name)) {
            throw new ValidationException(['name' => 'Give the stream a name of up to 60 characters, without < > & or quotes.']);
        }
        $cap = $this->radio->listenerCap($account);
        if ($listeners < 1 || $listeners > 10000) {
            throw new ValidationException(['max_listeners' => 'Use 1 to 10000 listeners.']);
        }
        if ($cap > 0 && $listeners > $cap) {
            throw new ValidationException(['max_listeners' => ($admin ? 'The customer\'s plan' : 'Your plan') . ' allows up to ' . $cap . ' listeners per stream.']);
        }
        if (!in_array($format, ['mp3', 'aac', 'ogg', 'opus'], true) || ($kind === 'shoutcast' && !in_array($format, ['mp3', 'aac'], true))) {
            throw new ValidationException(['format' => 'Choose MP3 or AAC (Icecast also takes Ogg and Opus).']);
        }
        if ($bitrate < 0 || $bitrate > 512) {
            throw new ValidationException(['bitrate_kbps' => 'Use 0 (unknown) to 512 kbps.']);
        }
        if ($kind === 'icecast' && $mount !== '' && !preg_match('#^/[a-z0-9][a-z0-9._-]{0,39}$#', $mount)) {
            throw new ValidationException(['mount' => 'Use a path such as /live: lowercase letters, digits, dot, dash or underscore.']);
        }
        if ($hostname !== '') {
            $this->checkHostname($actor, $hostname, $admin);
        }
        if ($port !== 0 && !$admin) {
            throw new ValidationException(['port' => 'The port is chosen for you.']);
        }
        if (!$admin) {
            $owner = (int) $actor['id'];
            $this->limits->assertCanCreate('radio_streams', $owner, 1, fn (array $owners): int => $this->countFor($owners, $status));
        }

        $params = ['kind' => $kind, 'user' => $account, 'name' => $name, 'max_listeners' => $listeners, 'format' => $format, 'bitrate_kbps' => $bitrate];
        foreach (['mount' => $kind === 'icecast' && $mount !== '' ? $mount : '', 'hostname' => $hostname] as $k => $v) {
            if ($v !== '') {
                $params[$k] = $v;
            }
        }
        if ($port > 0) {
            $params['port'] = $port;
        }
        $res = (array) json_decode((string) json_encode($this->agent->call('streams.create', $params, 90)), true);
        $this->audit->record('streams.create', 'stream', (string) ($res['id'] ?? ''), AuditLogger::SUCCESS, ['kind' => $kind, 'user' => $account, 'port' => $res['port'] ?? null, 'by' => $admin ? 'admin' : 'owner'], (int) $actor['id']);
        $opened = $this->openPorts((string) ($res['ports'] ?? (string) ($res['port'] ?? '')), (string) ($res['id'] ?? ''));
        $message = 'Stream created on port ' . (int) ($res['port'] ?? 0) . '. ' . $opened . ' ' . (!empty($res['proxy_error']) ? 'Its HTTPS address could not be set up: ' . $res['proxy_error'] . ' ' : '');
        return ['stream' => $res, 'message' => trim($message)];
    }

    /**
     * Deletes a stream, its settings and history, and closes its firewall port.
     *
     * @param array<string, mixed> $actor
     */
    public function remove(array $actor, string $id, bool $admin): string
    {
        $res = (array) json_decode((string) json_encode($this->agent->call('streams.remove', ['id' => $id], 90)), true);
        $this->radio->forget($id);
        $this->audit->record('streams.remove', 'stream', $id, AuditLogger::SUCCESS, ['by' => $admin ? 'admin' : 'owner'], (int) $actor['id']);
        return 'The stream was deleted.' . $this->closePorts((string) ($res['ports'] ?? ''), $id);
    }

    /**
     * A custom host name must be a domain name; a customer may only use a domain of their own websites (or a subdomain of
     * one), because the stream's address is announced under it.
     *
     * @param array<string, mixed> $actor
     */
    public function checkHostname(array $actor, string $hostname, bool $admin): void
    {
        if (strlen($hostname) > 253 || !preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $hostname)) {
            throw new ValidationException(['hostname' => 'Enter a domain name such as radio.example.com.']);
        }
        if ($admin) {
            return;
        }
        $mine = array_map(static fn ($d): string => (string) $d, array_column($this->db->fetchAll('SELECT domain FROM websites WHERE server_id = ? AND owner_id = ?', [$this->server->id(), (int) $actor['id']]), 'domain'));
        foreach ($mine as $d) {
            if ($hostname === $d || str_ends_with($hostname, '.' . $d)) {
                return;
            }
        }
        throw new ValidationException(['hostname' => 'Use a domain or subdomain of one of your own websites.']);
    }

    /**
     * How many streams the accounts of these owners have.
     *
     * @param list<int> $owners
     * @param array<string, mixed> $status
     */
    public function countFor(array $owners, array $status): int
    {
        if ($owners === []) {
            return 0;
        }
        $in = implode(',', array_map('intval', $owners));
        $accounts = array_column($this->db->fetchAll("SELECT DISTINCT system_user FROM websites WHERE server_id = ? AND owner_id IN ({$in})", [$this->server->id()]), 'system_user');
        $n = 0;
        foreach ((array) ($status['streams'] ?? []) as $s) {
            $n += in_array((string) ($s['user'] ?? ''), $accounts, true) ? 1 : 0;
        }
        return $n;
    }

    /**
     * Opens a stream's port in the firewall and keeps the change at once: a stream is useless with its port shut, and the
     * guard that undoes firewall changes after two minutes exists for changes that could lock an administrator out.
     * Returns a sentence; a failure never fails the creation.
     */
    public function openPorts(string $ports, string $id): string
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
            return 'Its port ' . $ports . ' could not be opened in the firewall automatically (' . $e->getMessage() . '): ask your administrator to open it.';
        }
    }

    /** Closes the port a stream had opened (the rule NimVor made for it; a rule of the administrator's own is left alone). */
    public function closePorts(string $ports, string $id): string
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
}
