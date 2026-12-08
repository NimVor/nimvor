<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Agent\AgentException;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;

/**
 * A proxy website's pool: several local copies of its application that Nginx (or Apache) spreads requests over, taking a failing one out
 * for a while and trying the next. The backends stay on this machine, like the website's single target.
 */
final class UpstreamService
{
    public const MAX = 16;
    public const METHODS = [
        'round_robin' => ['Round robin', 'Each backend in turn, by weight.'],
        'least_conn' => ['Least connections', 'The backend with the fewest open requests: better when requests take very different times.'],
        'ip_hash' => ['Visitor sticks to one backend', 'The same visitor reaches the same backend (for applications that keep sessions in memory). Cannot be combined with backup backends; Apache has no equivalent and spreads by count.'],
    ];
    private const ADDR = '/^(127\.0\.0\.1|\[::1\]|localhost):([0-9]{2,5})$/';

    public function __construct(
        private readonly WebsiteService $websites,
        private readonly AgentClient $agent,
    ) {
    }

    /**
     * @param array<string, mixed> $site
     * @return array{servers: list<array{addr: string, weight: int, backup: bool}>, method: string, max_fails: int, fail_timeout: int, keepalive: int, health_path: string}
     */
    public function pool(array $site): array
    {
        $p = (array) ($site['upstream'] ?? []);
        $servers = [];
        foreach ((array) ($p['servers'] ?? []) as $s) {
            $servers[] = ['addr' => (string) ($s['addr'] ?? ''), 'weight' => max(1, (int) ($s['weight'] ?? 1)), 'backup' => !empty($s['backup'])];
        }
        if ($servers === [] && ($site['proxy_pass'] ?? '') !== '' && preg_match('#^http://([^/]+)#', (string) $site['proxy_pass'], $m)) {
            $servers[] = ['addr' => $m[1], 'weight' => 1, 'backup' => false];
        }
        return [
            'servers' => $servers,
            'method' => isset(self::METHODS[(string) ($p['method'] ?? '')]) ? (string) $p['method'] : 'round_robin',
            'max_fails' => (int) ($p['max_fails'] ?? 3) ?: 3,
            'fail_timeout' => (int) ($p['fail_timeout'] ?? 30) ?: 30,
            'keepalive' => (int) ($p['keepalive'] ?? 16),
            'health_path' => (string) ($p['health_path'] ?? ''),
        ];
    }

    /** Whether the website balances over more than one backend. @param array<string, mixed> $site */
    public function active(array $site): bool
    {
        return count((array) (((array) ($site['upstream'] ?? []))['servers'] ?? [])) > 1;
    }

    /**
     * One backend per line: "127.0.0.1:3001", optionally followed by "weight=3" and/or "backup".
     *
     * @return list<array{addr: string, weight: int, backup: bool}>
     */
    public static function parseServers(string $text, array &$errors): array
    {
        $out = [];
        $seen = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $line) ?: [];
            $addr = strtolower((string) array_shift($parts));
            if (!preg_match(self::ADDR, $addr) || isset($seen[$addr])) {
                $errors['servers'] = isset($seen[$addr]) ? $addr . ' is listed twice.' : 'Each line is a local address such as 127.0.0.1:3001 (the backends must run on this server).';
                return [];
            }
            $seen[$addr] = true;
            $weight = 1;
            $backup = false;
            foreach ($parts as $opt) {
                if (preg_match('/^weight=(\d{1,3})$/', $opt, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 100) {
                    $weight = (int) $m[1];
                } elseif ($opt === 'backup') {
                    $backup = true;
                } else {
                    $errors['servers'] = 'After the address you can write weight=1 to 100 and/or backup (got “' . $opt . '”).';
                    return [];
                }
            }
            $out[] = ['addr' => $addr, 'weight' => $weight, 'backup' => $backup];
        }
        if (count($out) > self::MAX) {
            $errors['servers'] = 'At most ' . self::MAX . ' backends.';
            return [];
        }
        return $out;
    }

    /**
     * Saves the pool and applies the website; the website's single target becomes the first backend, so removing the pool later leaves
     * a working website. Undone by the website service if the agent refuses it.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $in
     */
    public function save(array $site, array $in): string
    {
        if (($site['kind'] ?? '') !== 'proxy') {
            throw new UserFacingException('Only reverse-proxy websites can use a pool of backends.');
        }
        $errors = [];
        $servers = self::parseServers((string) ($in['servers'] ?? ''), $errors);
        if ($servers === [] && !isset($errors['servers'])) {
            $errors['servers'] = 'Add at least one backend.';
        }
        $method = (string) ($in['method'] ?? 'round_robin');
        if (!isset(self::METHODS[$method])) {
            $errors['method'] = 'Choose how requests are spread.';
        }
        if ($servers !== [] && count(array_filter($servers, static fn (array $s): bool => !$s['backup'])) === 0) {
            $errors['servers'] = 'At least one backend must not be a backup.';
        }
        if ($method === 'ip_hash' && array_filter($servers, static fn (array $s): bool => $s['backup']) !== []) {
            $errors['method'] = 'A visitor that sticks to one backend cannot be combined with backup backends.';
        }
        $maxFails = filter_var($in['max_fails'] ?? 3, FILTER_VALIDATE_INT);
        $failTimeout = filter_var($in['fail_timeout'] ?? 30, FILTER_VALIDATE_INT);
        $keepalive = filter_var($in['keepalive'] ?? 16, FILTER_VALIDATE_INT);
        if ($maxFails === false || $maxFails < 1 || $maxFails > 20) {
            $errors['max_fails'] = 'Use 1 to 20.';
        }
        if ($failTimeout === false || $failTimeout < 5 || $failTimeout > 600) {
            $errors['fail_timeout'] = 'Use 5 to 600 seconds.';
        }
        if ($keepalive === false || $keepalive < 0 || $keepalive > 128) {
            $errors['keepalive'] = 'Use 0 to 128.';
        }
        $path = trim((string) ($in['health_path'] ?? ''));
        if ($path !== '' && !preg_match('#^/[A-Za-z0-9._~/%-]{0,120}$#', $path)) {
            $errors['health_path'] = 'A path such as /health.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $fields = ['upstream' => count($servers) > 1 ? [
            'servers' => $servers, 'method' => $method, 'max_fails' => (int) $maxFails, 'fail_timeout' => (int) $failTimeout, 'keepalive' => (int) $keepalive, 'health_path' => $path,
        ] : []];
        // The single target follows the first backend.
        $tail = preg_match('#^http://[^/]+(/.*)?$#', (string) $site['proxy_pass'], $m) ? ($m[1] ?? '') : '';
        $fields['proxy_pass'] = 'http://' . $servers[0]['addr'] . $tail;
        $this->websites->patch($site, $fields, 'website.upstream');
        return count($servers) > 1
            ? sprintf('The pool of %d backends is on.', count($servers))
            : 'One backend: the website uses it alone (no pool).';
    }

    /**
     * Asks the agent which backends answer now.
     *
     * @param array<string, mixed> $site
     * @return list<array<string, mixed>>
     */
    public function health(array $site): array
    {
        $pool = $this->pool($site);
        $addrs = array_column($pool['servers'], 'addr');
        if ($addrs === []) {
            return [];
        }
        try {
            $res = (array) json_decode((string) json_encode($this->agent->call('sites.upstream_health', ['servers' => $addrs, 'path' => $pool['health_path']], 30)), true);
        } catch (AgentException $e) {
            throw new UserFacingException($e->getMessage());
        }
        return array_map(static fn ($r): array => (array) $r, (array) ($res['servers'] ?? []));
    }
}
