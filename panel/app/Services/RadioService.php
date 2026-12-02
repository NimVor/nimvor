<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Database\Connection;
use NimVor\Repositories\WebsiteRepository;

/**
 * Internet radio: the streams the agent runs (Icecast, SHOUTcast), what they report, the player a stream's owner
 * embeds on other websites, and the history kept for the charts. A stream belongs to its account (the website's system
 * user); a customer sees the streams of the accounts of their own websites, an administrator sees all.
 *
 * The streaming servers are asked for their figures at most once per interval for any number of viewers: every page
 * reads the newest stored sample and only asks again when that is older than it may be. A figure a server does not
 * report is null, which the pages show as "Unavailable".
 */
final class RadioService
{
    /** How long a sample may be used, per kind of page (seconds). */
    public const FRESH_LIST = 60;
    public const FRESH_DETAIL = 20;
    public const FRESH_PUBLIC = 15;
    private const KEEP_DAYS = 62;

    public const DEFAULTS = [
        'title' => '', 'logo_url' => '', 'theme' => 'dark', 'width' => '100%', 'height' => 120,
        'show_name' => true, 'show_listeners' => true, 'show_bitrate' => true, 'show_volume' => true,
    ];

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Connection $db,
        private readonly ServerContext $server,
        private readonly WebsiteRepository $sites,
        private readonly PlanLimits $limits,
        private readonly NotificationService $notifications,
    ) {
    }

    /** Replaces the DNS lookup (tests); receives a host name and returns its IP addresses. @var (\Closure(string): list<string>)|null */
    public static ?\Closure $resolver = null;

    /** @var array<string, list<string>> */
    private array $dnsCache = [];

    /** @return list<string> the IPv4 and IPv6 addresses a name resolves to (empty when it does not) */
    private function addresses(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        if (isset($this->dnsCache[$host])) {
            return $this->dnsCache[$host];
        }
        $out = [];
        foreach ((@dns_get_record($host, DNS_A | DNS_AAAA) ?: []) as $r) {
            $ip = (string) ($r['ip'] ?? $r['ipv6'] ?? '');
            if ($ip !== '') {
                $out[$ip] = $ip;
            }
        }
        return $this->dnsCache[$host] = array_values($out);
    }

    /**
     * How to reach a stream: the host name to hand out (the stream's own domain when its DNS record points at this
     * server, otherwise the server's host name as a fallback), the port, the mountpoint and the addresses built from them.
     * "dns" says what was found, so the pages can tell the administrator or customer what record is missing.
     *
     * @param array<string, mixed> $stream
     * @return array{host: string, server_host: string, custom: string, fallback: bool, dns: array{state: string, found: list<string>, expected: list<string>}, port: int, ports: string, mount: string, listen_url: string, https_url: string, player_url: string, source_url: string}
     */
    public function connection(array $stream, string $serverHost, string $origin): array
    {
        $custom = (string) ($stream['hostname'] ?? '');
        $dns = ['state' => 'none', 'found' => [], 'expected' => []];
        $host = $serverHost;
        if ($custom !== '') {
            $found = $this->addresses($custom);
            $expected = $this->addresses($serverHost);
            $dns = ['state' => $found === [] ? 'missing' : (array_intersect($found, $expected) !== [] ? 'ok' : 'mismatch'), 'found' => $found, 'expected' => $expected];
            if ($dns['state'] === 'ok') {
                $host = $custom;
            }
        }
        $mount = (string) $stream['mount'];
        $port = (int) $stream['port'];
        return [
            'host' => $host, 'server_host' => $serverHost, 'custom' => $custom, 'fallback' => $custom !== '' && $host !== $custom, 'dns' => $dns,
            'port' => $port, 'ports' => (string) ($stream['ports'] ?? (string) $port), 'mount' => $mount,
            'listen_url' => 'http://' . $host . ':' . $port . $mount, 'https_url' => $origin . '/radio/' . $stream['token'], 'player_url' => $origin . '/player/' . $stream['token'],
            'source_url' => ($stream['kind'] === 'icecast' ? 'icecast://source:PASSWORD@' . $host . ':' . $port . $mount : $host . ':' . $port),
        ];
    }

    /** @return array<string, mixed>|null the agent's streaming status, or null when it cannot be read */
    public function status(): ?array
    {
        try {
            return (array) json_decode((string) json_encode($this->agent->call('streams.status')), true);
        } catch (AgentException) {
            return null;
        }
    }

    /** @param array<string, mixed> $user @return list<string> system users the person may see streams of */
    public function accounts(array $user): array
    {
        $out = [];
        foreach ($this->sites->all($this->server->id(), $user) as $site) {
            if (($site['system_user'] ?? '') !== '') {
                $out[(string) $site['system_user']] = (string) $site['domain'];
            }
        }
        return array_keys($out);
    }

    /** @return array<string, array{customer: string, domain: string}> account => who it belongs to (for the administrator's table) */
    public function owners(): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            "SELECT w.system_user, MIN(w.domain) AS domain, COALESCE(NULLIF(u.display_name, ''), u.username, '') AS customer
             FROM websites w LEFT JOIN users u ON u.id = w.owner_id WHERE w.server_id = ? GROUP BY w.system_user",
            [$this->server->id()],
        ) as $r) {
            $out[(string) $r['system_user']] = ['customer' => (string) $r['customer'], 'domain' => (string) $r['domain']];
        }
        return $out;
    }

    /**
     * The streams a person may see, each with its newest figures. An administrator (all scope) sees every stream.
     *
     * @param array<string, mixed> $user
     * @return list<array<string, mixed>>
     */
    public function streamsFor(array $user, ?array $status = null, int $fresh = self::FRESH_LIST): array
    {
        $status ??= $this->status() ?? [];
        $all = (array) ($status['streams'] ?? []);
        if (($user['role_scope'] ?? 'all') === 'own') {
            $mine = $this->accounts($user);
            $all = array_values(array_filter($all, static fn ($s): bool => in_array((string) ($s['user'] ?? ''), $mine, true)));
        }
        if ($all === []) {
            return [];
        }
        $this->refresh($fresh);
        $out = [];
        foreach ($all as $s) {
            $out[] = $s + $this->figures((string) $s['id']);
        }
        return $out;
    }

    /** @param array<string, mixed> $user @return array<string, mixed>|null */
    public function find(array $user, string $id): ?array
    {
        if (!preg_match('/^(ic|sc)-[0-9a-f]{8}$/', $id)) {
            return null;
        }
        foreach ($this->streamsFor($user, null, self::FRESH_DETAIL) as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }
        return null;
    }

    /** @param list<array<string, mixed>> $streams @return array<string, int|string> */
    public function summary(array $streams): array
    {
        $sum = ['total' => count($streams), 'shoutcast' => 0, 'icecast' => 0, 'shoutcast_online' => 0, 'icecast_online' => 0, 'today' => 0, 'shoutcast_listeners' => 0, 'icecast_listeners' => 0, 'shoutcast_today' => 0, 'icecast_today' => 0, 'running' => 0, 'broadcasting' => 0, 'listeners' => 0, 'traffic' => 0, 'listeners_known' => 0];
        foreach ($streams as $s) {
            $k = $s['kind'] === 'shoutcast' ? 'shoutcast' : 'icecast';
            $sum[$k]++;
            $sum[$k . '_online'] += !empty($s['online']) && !empty($s['active']) ? 1 : 0;
            $sum['running'] += !empty($s['active']) ? 1 : 0;
            $sum['broadcasting'] += !empty($s['online']) ? 1 : 0;
            if ($s['listeners'] !== null) {
                $sum['listeners'] += (int) $s['listeners'];
                $sum['listeners_known']++;
            }
            $sum['traffic'] += (int) ($s['month_bytes'] ?? 0);
            $sum['today'] += (int) ($s['today_bytes'] ?? 0);
            $sum[$k . '_listeners'] += (int) ($s['listeners'] ?? 0);
            $sum[$k . '_today'] += (int) ($s['today_bytes'] ?? 0);
        }
        $sum['listeners_trend'] = $this->trend(null);
        $sum['shoutcast_trend'] = $this->trend('sc');
        $sum['icecast_trend'] = $this->trend('ic');
        return $sum;
    }

    // ---- figures: stored samples ------------------------------------------------------------------------

    /**
     * Newest stored figures of a stream; every value is null when nothing was recorded or the server did not report it.
     *
     * @return array<string, mixed>
     */
    public function figures(string $id): array
    {
        $row = $this->db->fetch('SELECT * FROM radio_samples WHERE server_id = ? AND stream_id = ? ORDER BY sampled_at DESC, id DESC LIMIT 1', [$this->server->id(), $id]);
        $month = $this->db->scalar('SELECT SUM(bytes_delta) FROM radio_samples WHERE server_id = ? AND stream_id = ? AND sampled_at >= ?', [$this->server->id(), $id, $this->monthStart()]);
        $peak = $this->db->scalar('SELECT MAX(listeners) FROM radio_samples WHERE server_id = ? AND stream_id = ? AND sampled_at >= ?', [$this->server->id(), $id, time() - 86400]);
        $today = $this->db->scalar('SELECT SUM(bytes_delta) FROM radio_samples WHERE server_id = ? AND stream_id = ? AND sampled_at >= ?', [$this->server->id(), $id, (int) strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC')]);
        $since = $this->db->scalar('SELECT MIN(sampled_at) FROM radio_samples WHERE server_id = ? AND stream_id = ? AND sampled_at >= ?', [$this->server->id(), $id, $this->monthStart()]);
        return [
            'sampled_at' => $row ? (int) $row['sampled_at'] : null,
            'reachable' => $row ? (bool) $row['reachable'] : null,
            'online' => $row ? (bool) $row['online'] : false,
            'listeners' => $row && $row['listeners'] !== null ? (int) $row['listeners'] : null,
            'peak_listeners' => $row && $row['peak'] !== null ? (int) $row['peak'] : null,
            'peak_24h' => $peak !== null && $peak !== false ? (int) $peak : null,
            'live_bitrate' => $row && $row['bitrate'] !== null ? (int) $row['bitrate'] : null,
            'month_bytes' => $month !== null && $month !== false ? (int) $month : null,
            'today_bytes' => $today !== null && $today !== false ? (int) $today : null,
            'month_since' => $since !== null && $since !== false ? (int) $since : null,
        ];
    }

    private function monthStart(): int
    {
        return (int) strtotime(gmdate('Y-m-01 00:00:00') . ' UTC');
    }

    /**
     * Asks the agent for the streams' figures unless the newest sample of any stream is younger than $maxAge seconds,
     * and stores them. Returns false when the agent could not be asked.
     */
    public function refresh(int $maxAge): bool
    {
        $newest = $this->db->scalar('SELECT MAX(sampled_at) FROM radio_samples WHERE server_id = ?', [$this->server->id()]);
        if ($newest !== null && (int) $newest > time() - $maxAge) {
            return true;
        }
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('streams.stats', [], 30)), true);
        } catch (AgentException) {
            return false;
        }
        $this->record((array) ($res['stats'] ?? []));
        return true;
    }

    /**
     * Stores one sample per stream. The traffic of an interval is how far the stream's counter moved; a counter that
     * went down means the broadcaster reconnected, so the new value counts as sent since then.
     *
     * @param list<array<string, mixed>> $stats
     */
    public function record(array $stats, ?int $now = null): void
    {
        $now ??= time();
        $sid = $this->server->id();
        foreach ($stats as $st) {
            $id = (string) ($st['id'] ?? '');
            if (!preg_match('/^(ic|sc)-[0-9a-f]{8}$/', $id)) {
                continue;
            }
            $known = (array) ($st['known'] ?? []);
            $has = static fn (string $k): bool => in_array($k, $known, true);
            $total = $has('bytes_sent') ? (int) $st['bytes_sent'] : null;
            $delta = null;
            if ($total !== null) {
                $prev = $this->db->scalar('SELECT bytes_total FROM radio_samples WHERE server_id = ? AND stream_id = ? AND bytes_total IS NOT NULL ORDER BY sampled_at DESC, id DESC LIMIT 1', [$sid, $id]);
                $delta = $prev === null || $prev === false ? 0 : ($total >= (int) $prev ? $total - (int) $prev : $total);
            }
            $this->db->run(
                'INSERT INTO radio_samples (server_id, stream_id, sampled_at, reachable, online, listeners, peak, bitrate, bytes_total, bytes_delta, account, active)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $sid, $id, $now, !empty($st['reachable']) ? 1 : 0, !empty($st['online']) ? 1 : 0,
                    $has('listeners') ? (int) $st['listeners'] : null, $has('peak_listeners') || $has('peak') ? (int) ($st['peak_listeners'] ?? 0) : null,
                    $has('bitrate') ? (int) $st['bitrate_kbps'] : null, $total, $delta,
                    preg_match('/^[a-z][a-z0-9_-]{1,30}$/', (string) ($st['user'] ?? '')) ? (string) $st['user'] : '', array_key_exists('active', $st) && !$st['active'] ? 0 : 1,
                ],
            );
        }
    }

    /**
     * How the average number of listeners of the last 24 hours compares with the 24 hours before, in percent (null when
     * there is nothing to compare). $prefix limits it to 'ic' or 'sc' streams.
     */
    public function trend(?string $prefix): ?int
    {
        $like = $prefix === null ? '%' : $prefix . '-%';
        $avg = function (int $from, int $to) use ($like): ?float {
            $v = $this->db->scalar(
                'SELECT AVG(t) FROM (SELECT SUM(listeners) AS t FROM radio_samples WHERE server_id = ? AND stream_id LIKE ? AND sampled_at >= ? AND sampled_at < ? AND listeners IS NOT NULL GROUP BY sampled_at)',
                [$this->server->id(), $like, $from, $to],
            );
            return $v === null || $v === false ? null : (float) $v;
        };
        $now = time();
        $current = $avg($now - 86400, $now + 1);
        $before = $avg($now - 172800, $now - 86400);
        if ($current === null || $before === null || $before <= 0.0) {
            return null;
        }
        return (int) round(($current - $before) * 100 / $before);
    }

    /** One scheduler pass: refresh the figures and drop what is too old. @return list<string> */
    public function collect(): array
    {
        $status = $this->status();
        if ($status === null || empty($status['streams'])) {
            return [];
        }
        $ok = $this->refresh(0);
        try {
            $this->alerts();
        } catch (\Throwable) {
            // an alert that cannot be recorded never fails the pass
        }
        $this->db->run('DELETE FROM radio_samples WHERE sampled_at < ?', [time() - self::KEEP_DAYS * 86400]);
        $this->db->run('DELETE FROM radio_hits WHERE minute < ?', [intdiv(time(), 60) - 10]);
        return [$ok ? 'radio: ' . count((array) $status['streams']) . ' stream(s) sampled' : 'radio: the streaming servers could not be asked'];
    }

    /** @return array{owner_id: int|null, website_id: int|null} the customer an account belongs to */
    private function ownerOf(string $account): array
    {
        $row = $this->db->fetch('SELECT id, owner_id FROM websites WHERE server_id = ? AND system_user = ? ORDER BY id LIMIT 1', [$this->server->id(), $account]);
        return ['owner_id' => $row && $row['owner_id'] !== null ? (int) $row['owner_id'] : null, 'website_id' => $row ? (int) $row['id'] : null];
    }

    /**
     * What a customer's radio streams sent this month against the plan, in MB: ['used' => int, 'limit' => int (0 = none), 'percent' => int].
     *
     * @return array{used: int, limit: int, percent: int}
     */
    public function quotaOf(string $account): array
    {
        $owner = $this->ownerOf($account)['owner_id'];
        if ($owner === null) {
            return ['used' => 0, 'limit' => 0, 'percent' => 0];
        }
        $limit = $this->limits->value($owner, 'radio_traffic_mb');
        $used = $this->limits->count('radio_traffic_mb', $this->limits->owners($owner));
        return ['used' => $used, 'limit' => $limit, 'percent' => $limit > 0 ? (int) min(999, round($used * 100 / $limit)) : 0];
    }

    /** The most listeners the plan of an account's owner allows one stream (0 = no limit). */
    public function listenerCap(string $account): int
    {
        $owner = $this->ownerOf($account)['owner_id'];
        return $owner === null ? 0 : $this->limits->value($owner, 'radio_listeners');
    }

    /**
     * Notifications from the newest samples: a stream that stopped, one that lost its broadcaster, and a plan's monthly
     * radio traffic reaching 80% and 100%. Each is recorded once per hour (stopped, off air) or month (quota).
     */
    public function alerts(): int
    {
        $n = 0;
        $hour = gmdate('YmdH');
        $accounts = [];
        foreach ($this->db->fetchAll('SELECT DISTINCT stream_id FROM radio_samples WHERE server_id = ? AND sampled_at > ?', [$this->server->id(), time() - 1800]) as $r) {
            $id = (string) $r['stream_id'];
            $rows = $this->db->fetchAll('SELECT online, active, account FROM radio_samples WHERE server_id = ? AND stream_id = ? ORDER BY sampled_at DESC, id DESC LIMIT 2', [$this->server->id(), $id]);
            if (count($rows) < 2) {
                continue;
            }
            [$cur, $prev] = $rows;
            $account = (string) $cur['account'];
            $accounts[$account] = true;
            $who = $this->ownerOf($account);
            $opts = ['owner_id' => $who['owner_id'], 'website_id' => $who['website_id'], 'link' => '/radio-services/' . $id];
            if (!(int) $cur['active'] && (int) $prev['active']) {
                $n += $this->notifications->notify("radio-stopped:{$id}:{$hour}", 'radio', 'error', 'A radio stream stopped', $opts + ['body' => 'The stream ' . $id . ' is not running. Its listeners were disconnected. Start it from its page.']) !== null ? 1 : 0;
            } elseif ((int) $cur['active'] && !(int) $cur['online'] && (int) $prev['online']) {
                $n += $this->notifications->notify("radio-offair:{$id}:{$hour}", 'radio', 'warning', 'A radio station went off air', $opts + ['body' => 'The broadcaster of the stream ' . $id . ' disconnected. The station plays nothing until it connects again.']) !== null ? 1 : 0;
            }
        }
        $month = gmdate('Ym');
        foreach (array_keys($accounts) as $account) {
            $q = $this->quotaOf($account);
            if ($q['limit'] <= 0) {
                continue;
            }
            $who = $this->ownerOf($account);
            foreach ([100 => 'error', 80 => 'warning'] as $pct => $sev) {
                if ($q['percent'] >= $pct) {
                    $n += $this->notifications->notify("radio-quota{$pct}:{$account}:{$month}", 'radio', $sev, $pct >= 100 ? 'Monthly radio traffic used up' : 'Monthly radio traffic at ' . $pct . '%', ['owner_id' => $who['owner_id'], 'website_id' => $who['website_id'], 'link' => '/radio-services', 'body' => sprintf('The radio streams of %s sent %d MB this month, %d%% of the plan\'s %d MB. Streams keep running; ask your hosting provider for a larger plan.', $account, $q['used'], $q['percent'], $q['limit'])]) !== null ? 1 : 0;
                    break;
                }
            }
        }
        return $n;
    }

    /**
     * Listener counts over the last hours, as points for the chart (an hour is the average of its samples).
     *
     * @return list<array{t: int, listeners: float}>
     */
    public function history(string $id, int $hours = 24): array
    {
        $rows = $this->db->fetchAll(
            'SELECT (sampled_at / 3600) AS h, AVG(listeners) AS l FROM radio_samples
             WHERE server_id = ? AND stream_id = ? AND sampled_at >= ? AND listeners IS NOT NULL GROUP BY h ORDER BY h',
            [$this->server->id(), $id, time() - $hours * 3600],
        );
        return array_map(static fn (array $r): array => ['t' => (int) $r['h'] * 3600, 'listeners' => round((float) $r['l'], 1)], $rows);
    }

    /** How long the stream has been continuously online, from the newest samples (seconds), or null. */
    public function uptime(string $id): ?int
    {
        $rows = $this->db->fetchAll('SELECT sampled_at, online FROM radio_samples WHERE server_id = ? AND stream_id = ? ORDER BY sampled_at DESC, id DESC LIMIT 500', [$this->server->id(), $id]);
        if ($rows === [] || !(int) $rows[0]['online']) {
            return null;
        }
        $since = (int) $rows[0]['sampled_at'];
        foreach ($rows as $r) {
            if (!(int) $r['online']) {
                break;
            }
            $since = (int) $r['sampled_at'];
        }
        return max(0, (int) $rows[0]['sampled_at'] - $since);
    }

    // ---- the player --------------------------------------------------------------------------------------

    /** @return array<string, mixed> the player settings of a stream (defaults where nothing is saved) */
    public function settings(string $id): array
    {
        $json = (string) $this->db->scalar('SELECT player_json FROM radio_settings WHERE server_id = ? AND stream_id = ?', [$this->server->id(), $id]);
        $saved = $json === '' ? [] : (array) json_decode($json, true);
        return $this->normalize($saved);
    }

    /**
     * Checks the settings a customer sends; anything unusable falls back to the default and the problems are returned.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public function normalize(array $in): array
    {
        $out = self::DEFAULTS;
        $title = trim((string) ($in['title'] ?? ''));
        $out['title'] = mb_substr(preg_replace('/[\x00-\x1f<>"\'&]/u', '', $title) ?? '', 0, 60);
        $out['theme'] = ($in['theme'] ?? '') === 'light' ? 'light' : 'dark';
        // A station logo is an https address of an image the owner hosts; anything else is dropped.
        $logo = trim((string) ($in['logo_url'] ?? ''));
        $out['logo_url'] = strlen($logo) <= 300 && preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~%/+@:,;=!$&()*\-]*)?(\?[A-Za-z0-9._~%/+@:,;=!$&()*\-?]*)?$#', $logo) === 1 ? $logo : '';
        $w = trim((string) ($in['width'] ?? '100%'));
        $out['width'] = $w === '100%' || ((ctype_digit($w) && (int) $w >= 200 && (int) $w <= 2000)) ? $w : '100%';
        $h = (int) ($in['height'] ?? 120);
        $out['height'] = $h >= 80 && $h <= 600 ? $h : 120;
        foreach (['show_name', 'show_listeners', 'show_bitrate', 'show_volume'] as $k) {
            $out[$k] = array_key_exists($k, $in) ? filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) : self::DEFAULTS[$k];
        }
        return $out;
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public function saveSettings(string $id, array $in): array
    {
        // A form sends only the boxes that are ticked: an absent box is off.
        foreach (['show_name', 'show_listeners', 'show_bitrate', 'show_volume'] as $k) {
            $in[$k] = isset($in[$k]) && $in[$k] !== '0' ? '1' : '0';
        }
        $s = $this->normalize($in);
        $this->db->run(
            'INSERT INTO radio_settings (server_id, stream_id, player_json, updated_at) VALUES (?, ?, ?, ?)
             ON CONFLICT(server_id, stream_id) DO UPDATE SET player_json = excluded.player_json, updated_at = excluded.updated_at',
            [$this->server->id(), $id, json_encode($s, JSON_UNESCAPED_SLASHES), time()],
        );
        return $s;
    }

    public function forget(string $id): void
    {
        $this->db->run('DELETE FROM radio_settings WHERE server_id = ? AND stream_id = ?', [$this->server->id(), $id]);
        $this->db->run('DELETE FROM radio_samples WHERE server_id = ? AND stream_id = ?', [$this->server->id(), $id]);
    }

    /** The address a listener's player (or any audio software) opens: the panel's HTTPS address, proxied to the stream. */
    public function streamUrl(string $origin, array $stream): string
    {
        return $origin . '/radio/' . $stream['token'];
    }

    public function playerUrl(string $origin, array $stream): string
    {
        return $origin . '/player/' . $stream['token'];
    }

    /**
     * The iframe a customer pastes into another website. Every value is escaped for an HTML attribute; the address
     * carries only the public token.
     *
     * @param array<string, mixed> $stream
     * @param array<string, mixed> $settings
     */
    public function embed(string $origin, array $stream, array $settings): string
    {
        $title = $settings['title'] !== '' ? (string) $settings['title'] : (string) $stream['name'];
        $width = (string) $settings['width'] === '100%' ? '100%' : (string) (int) $settings['width'];
        $attr = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return "<iframe\n    src=\"" . $attr($this->playerUrl($origin, $stream)) . "\"\n    width=\"" . $attr($width) . "\"\n    height=\"" . (int) $settings['height']
            . "\"\n    frameborder=\"0\"\n    allow=\"autoplay\"\n    loading=\"lazy\"\n    title=\"" . $attr($title) . "\"\n></iframe>";
    }

    /**
     * What the public player may show about a stream (looked up by its token): never a password, a path or an account.
     *
     * @return array<string, mixed>|null
     */
    public function publicInfo(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{16}$/', $token)) {
            return null;
        }
        $status = $this->status();
        foreach ((array) ($status['streams'] ?? []) as $s) {
            if (($s['token'] ?? '') !== $token) {
                continue;
            }
            $this->refresh(self::FRESH_PUBLIC);
            $f = $this->figures((string) $s['id']);
            $set = $this->settings((string) $s['id']);
            return [
                'id' => $s['id'], 'token' => $token, 'name' => (string) $s['name'], 'title' => $set['title'] !== '' ? $set['title'] : (string) $s['name'],
                'logo' => (string) $set['logo_url'], 'settings' => $set, 'running' => !empty($s['active']), 'online' => $f['online'] && !empty($s['active']),
                'listeners' => $set['show_listeners'] ? $f['listeners'] : null,
                'bitrate' => $set['show_bitrate'] ? ($f['live_bitrate'] ?? ((int) $s['bitrate_kbps'] > 0 ? (int) $s['bitrate_kbps'] : null)) : null,
                'format' => (string) $s['format'], 'content_type' => ['mp3' => 'audio/mpeg', 'aac' => 'audio/aac', 'ogg' => 'audio/ogg', 'opus' => 'audio/ogg'][(string) $s['format']] ?? 'audio/mpeg',
            ];
        }
        return null;
    }

    /** Counts a request of a client; false when it is over the limit for the minute. */
    public function allow(string $bucket, string $ip, int $perMinute): bool
    {
        $key = $bucket . ':' . substr(hash('sha256', $ip), 0, 16);
        $minute = intdiv(time(), 60);
        $this->db->run('INSERT INTO radio_hits (bucket, minute, hits) VALUES (?, ?, 1) ON CONFLICT(bucket, minute) DO UPDATE SET hits = hits + 1', [$key, $minute]);
        return (int) $this->db->scalar('SELECT hits FROM radio_hits WHERE bucket = ? AND minute = ?', [$key, $minute]) <= $perMinute;
    }
}
