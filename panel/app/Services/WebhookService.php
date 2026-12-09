<?php

declare(strict_types=1);

namespace NimVor\Services;

use Closure;
use NimVor\Database\Connection;
use NimVor\Security\Crypto;
use NimVor\Support\UserFacingException;

/**
 * Outgoing webhooks: account events (a hosting account created, suspended, unsuspended, moved to another plan or terminated, a user created or deleted,
 * a website created or deleted) are posted as JSON to the addresses an administrator listed, for billing systems and other automation.
 *
 * Each delivery is signed (HMAC-SHA256 of "<timestamp>.<body>" with the endpoint's secret, header X-NimVor-Signature: sha256=…), goes only to https
 * addresses that do not resolve to private, loopback or link-local addresses, follows no redirects, and is retried with growing pauses when the
 * receiver does not answer 2xx. Events are queued when they happen and sent by the scheduler, so a slow receiver never slows the panel.
 */
final class WebhookService
{
    /** The audit actions that become events (only successful ones). */
    public const EVENTS = [
        'account.create' => 'A hosting account was created',
        'account.suspend' => 'A hosting account was suspended',
        'account.unsuspend' => 'A hosting account was unsuspended',
        'account.plan_change' => 'A hosting account moved to another plan',
        'account.terminate' => 'A hosting account was terminated',
        'user.create' => 'A user was created',
        'user.delete' => 'A user was deleted',
        'website.create' => 'A website was created',
        'website.delete' => 'A website was deleted',
    ];
    /** Seconds to wait before attempt 2, 3, … (the last failure is final). */
    public const BACKOFF = [60, 300, 1800, 7200, 21600];
    public const MAX_ENDPOINTS = 20;
    public const KEEP_DAYS = 14;

    /** @var Closure(string, string, array<string, string>): array{0: int, 1: string} url, body, headers => [status, error] */
    private Closure $send;
    /** @var Closure(string): list<string> host => addresses */
    private Closure $resolve;

    /**
     * @param (Closure(string, string, array<string, string>): array{0: int, 1: string})|null $send
     * @param (Closure(string): list<string>)|null $resolve
     */
    public function __construct(private readonly Connection $db, private readonly Crypto $crypto, ?Closure $send = null, ?Closure $resolve = null)
    {
        $this->send = $send ?? static function (string $url, string $body, array $headers): array {
            $ch = curl_init($url);
            $h = [];
            foreach ($headers as $k => $v) {
                $h[] = $k . ': ' . $v;
            }
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'NimVor-Webhook', CURLOPT_HTTPHEADER => $h]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            return [$code, $err];
        };
        $this->resolve = $resolve ?? static function (string $host): array {
            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                return [$host];
            }
            $out = [];
            foreach ((array) @dns_get_record($host, DNS_A + DNS_AAAA) as $r) {
                $ip = (string) ($r['ip'] ?? $r['ipv6'] ?? '');
                if ($ip !== '') {
                    $out[] = $ip;
                }
            }
            return $out;
        };
    }

    // ---- endpoints -------------------------------------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function endpoints(): array
    {
        return array_map(static function (array $e): array {
            $e['event_list'] = $e['events'] === '*' ? ['*'] : array_values(array_filter(explode(',', (string) $e['events'])));
            unset($e['secret_enc']);
            return $e;
        }, $this->db->fetchAll('SELECT * FROM outgoing_webhook_endpoints ORDER BY id'));
    }

    /**
     * Adds an address. Returns its secret, which is shown once and kept only encrypted.
     *
     * @param list<string> $events
     * @return array{id: int, secret: string}
     */
    public function addEndpoint(string $url, array $events, ?int $userId): array
    {
        $this->assertSafeUrl($url);
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM outgoing_webhook_endpoints') >= self::MAX_ENDPOINTS) {
            throw new UserFacingException('There are already ' . self::MAX_ENDPOINTS . ' webhook addresses.', 'Remove one first.');
        }
        $events = array_values(array_unique(array_intersect($events, array_keys(self::EVENTS))));
        $secret = bin2hex(random_bytes(24));
        $this->db->run('INSERT INTO outgoing_webhook_endpoints (url, secret_enc, events, active, created_by, created_at) VALUES (?, ?, ?, 1, ?, ?)', [$url, $this->crypto->encrypt($secret), $events === [] ? '*' : implode(',', $events), $userId, gmdate('c')]);
        return ['id' => $this->db->lastInsertId(), 'secret' => $secret];
    }

    public function deleteEndpoint(int $id): void
    {
        $this->db->run('DELETE FROM outgoing_webhook_endpoints WHERE id = ?', [$id]);
    }

    public function setActive(int $id, bool $on): void
    {
        $this->db->run('UPDATE outgoing_webhook_endpoints SET active = ? WHERE id = ?', [$on ? 1 : 0, $id]);
    }

    /** Only https, a real host name or public address, no credentials in the address, never a private or loopback address. */
    public function assertSafeUrl(string $url): void
    {
        $p = parse_url($url);
        if ($p === false || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass']) || strlen($url) > 500) {
            throw new UserFacingException('Use an https:// address.', 'For example https://billing.example.com/hooks/nimvor. Addresses with a user name or password are not accepted.');
        }
        $port = (int) ($p['port'] ?? 443);
        if ($port < 1 || $port > 65535) {
            throw new UserFacingException('The port is not valid.');
        }
        $ips = ($this->resolve)((string) $p['host']);
        if ($ips === []) {
            throw new UserFacingException('The address does not resolve.', 'Check the host name.');
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new UserFacingException('That address points inside this network.', 'Webhooks are sent only to public addresses.');
            }
        }
    }

    // ---- events ----------------------------------------------------------------------------------------------------

    /**
     * Queues an event for every active address that wants it.
     *
     * @param array<string, mixed> $data
     * @return int how many deliveries were queued
     */
    public function emit(string $event, array $data): int
    {
        if (!isset(self::EVENTS[$event]) && $event !== 'webhook.test') {
            return 0;
        }
        $n = 0;
        $now = time();
        foreach ($this->db->fetchAll('SELECT id, events FROM outgoing_webhook_endpoints WHERE active = 1') as $e) {
            if ($event !== 'webhook.test' && $e['events'] !== '*' && !in_array($event, explode(',', (string) $e['events']), true)) {
                continue;
            }
            $uid = bin2hex(random_bytes(12));
            $payload = json_encode(['id' => $uid, 'event' => $event, 'created_at' => gmdate('c', $now), 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->db->run('INSERT INTO outgoing_webhook_deliveries (endpoint_id, uid, event, payload, next_attempt_at, created_at) VALUES (?, ?, ?, ?, ?, ?)', [(int) $e['id'], $uid, $event, $payload, $now, gmdate('c', $now)]);
            $n++;
        }
        return $n;
    }

    /** Queues a test event for one address. */
    public function test(int $endpointId): void
    {
        $e = $this->db->fetch('SELECT id FROM outgoing_webhook_endpoints WHERE id = ?', [$endpointId]);
        if ($e === null) {
            throw new UserFacingException('That address no longer exists.');
        }
        $uid = bin2hex(random_bytes(12));
        $now = time();
        $payload = json_encode(['id' => $uid, 'event' => 'webhook.test', 'created_at' => gmdate('c', $now), 'data' => ['message' => 'This is a test from NimVor.']], JSON_THROW_ON_ERROR);
        $this->db->run('INSERT INTO outgoing_webhook_deliveries (endpoint_id, uid, event, payload, next_attempt_at, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$endpointId, $uid, 'webhook.test', $payload, $now, gmdate('c', $now)]);
    }

    // ---- delivery --------------------------------------------------------------------------------------------------

    /** The signature header for a body sent at a time. */
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** One scheduler pass: sends what is due. @return array{sent: int, failed: int} */
    public function deliverDue(int $limit = 50): array
    {
        $sent = $failed = 0;
        $rows = $this->db->fetchAll("SELECT d.*, e.url, e.secret_enc, e.active FROM outgoing_webhook_deliveries d JOIN outgoing_webhook_endpoints e ON e.id = d.endpoint_id WHERE d.status = 'pending' AND d.next_attempt_at <= ? ORDER BY d.id LIMIT ?", [time(), $limit]);
        foreach ($rows as $d) {
            if ((int) $d['active'] !== 1) {
                $this->db->run("UPDATE outgoing_webhook_deliveries SET status = 'cancelled', error = 'The address was turned off.' WHERE id = ?", [(int) $d['id']]);
                continue;
            }
            $ts = time();
            $body = (string) $d['payload'];
            try {
                $this->assertSafeUrl((string) $d['url']);
                $headers = ['Content-Type' => 'application/json', 'X-NimVor-Event' => (string) $d['event'], 'X-NimVor-Delivery' => (string) $d['uid'], 'X-NimVor-Timestamp' => (string) $ts,
                    'X-NimVor-Signature' => self::sign($this->crypto->decrypt((string) $d['secret_enc']), $ts, $body)];
                [$code, $err] = ($this->send)((string) $d['url'], $body, $headers);
            } catch (UserFacingException $e) {
                [$code, $err] = [0, $e->getMessage()];
            }
            $attempts = (int) $d['attempts'] + 1;
            $ok = $code >= 200 && $code < 300;
            if ($ok) {
                $this->db->run("UPDATE outgoing_webhook_deliveries SET status = 'delivered', attempts = ?, response_code = ?, error = '', delivered_at = ? WHERE id = ?", [$attempts, $code, gmdate('c'), (int) $d['id']]);
                $sent++;
            } elseif ($attempts > count(self::BACKOFF)) {
                $this->db->run("UPDATE outgoing_webhook_deliveries SET status = 'failed', attempts = ?, response_code = ?, error = ? WHERE id = ?", [$attempts, $code ?: null, mb_substr($err !== '' ? $err : 'HTTP ' . $code, 0, 300), (int) $d['id']]);
                $failed++;
            } else {
                $this->db->run('UPDATE outgoing_webhook_deliveries SET attempts = ?, response_code = ?, error = ?, next_attempt_at = ? WHERE id = ?', [$attempts, $code ?: null, mb_substr($err !== '' ? $err : 'HTTP ' . $code, 0, 300), time() + self::BACKOFF[$attempts - 1], (int) $d['id']]);
            }
            $this->db->run('UPDATE outgoing_webhook_endpoints SET last_status = ?, last_at = ? WHERE id = ?', [$code, gmdate('c'), (int) $d['endpoint_id']]);
        }
        $this->db->run("DELETE FROM outgoing_webhook_deliveries WHERE status <> 'pending' AND created_at < ?", [gmdate('c', time() - self::KEEP_DAYS * 86400)]);
        return ['sent' => $sent, 'failed' => $failed];
    }

    /** @return list<array<string, mixed>> */
    public function recentDeliveries(int $limit = 30): array
    {
        return $this->db->fetchAll('SELECT d.id, d.endpoint_id, d.event, d.status, d.attempts, d.response_code, d.error, d.created_at, d.delivered_at, e.url FROM outgoing_webhook_deliveries d JOIN outgoing_webhook_endpoints e ON e.id = d.endpoint_id ORDER BY d.id DESC LIMIT ?', [$limit]);
    }
}
