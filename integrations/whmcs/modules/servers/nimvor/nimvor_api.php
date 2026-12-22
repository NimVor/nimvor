<?php

/**
 * Client for the NimVor panel's REST API (/api/v1), used by the NimVor server module.
 *
 * It knows nothing about the billing platform: it takes a panel address and an API token, sends JSON, and returns the `data` of the
 * answer or throws NimVorApiException with the panel's own error code, message and field errors. The token is never written to a
 * log, an exception message or a returned value.
 */
class NimVorApiException extends Exception
{
    public int $httpStatus = 0;
    public string $errorCode = '';
    /** @var array<string, string> */
    public array $fields = [];
    /** @var array<string, mixed> */
    public array $details = [];

    /** A message for the person who has to act: the panel's message plus which fields were refused. */
    public function friendly(): string
    {
        $m = $this->getMessage();
        if ($this->fields !== []) {
            $parts = [];
            foreach ($this->fields as $f => $why) {
                $parts[] = $f . ': ' . (is_array($why) ? implode(' ', $why) : $why);
            }
            $m .= ' (' . implode('; ', $parts) . ')';
        }
        return $m;
    }
}

class NimVorApi
{
    private string $base;
    private string $token;
    /** @var array<string, mixed> */
    private array $opt;
    /** @var array<string, array<string, mixed>> users already looked up in this request, by username */
    private array $userCache = [];

    /**
     * @param array<string, mixed> $opt verify_tls (default true), pin (curl "sha256//…" public key pin), server_id (the panel's X-NimVor-Server),
     *                                  timeout (seconds, default 30), transport (callable, for tests)
     */
    public function __construct(string $baseUrl, string $token, array $opt = [])
    {
        if (preg_match('#^https?://[^\s/]+(/[^\s]*)?$#i', $baseUrl) !== 1) {
            throw new InvalidArgumentException('The panel address is not a valid http(s) address.');
        }
        if (preg_match('/^[A-Za-z0-9_.\-]{16,200}$/', $token) !== 1) {
            throw new InvalidArgumentException('The API token is missing or does not look like a NimVor token.');
        }
        $this->base = rtrim($baseUrl, '/');
        $this->token = $token;
        $this->opt = $opt + ['verify_tls' => true, 'timeout' => 30, 'pin' => '', 'server_id' => 0, 'transport' => null];
    }

    /**
     * Builds the client from the billing platform's server record: address, port, "https://" or "http://", and the API token in the access hash.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $opt
     */
    public static function fromServer(array $server, array $opt = []): self
    {
        $secure = isset($server['is_secure']) ? !str_starts_with((string) $server['is_secure'], 'http:') && $server['is_secure'] !== false && $server['is_secure'] !== 0 && $server['is_secure'] !== '0' : true;
        $host = trim((string) ($server['hostname'] ?? '') !== '' ? (string) $server['hostname'] : (string) ($server['ipaddress'] ?? ''));
        $port = (int) ($server['port'] ?? 0);
        $url = ($secure ? 'https://' : 'http://') . $host . ($port > 0 && !(($secure && $port === 443) || (!$secure && $port === 80)) ? ':' . $port : '');
        return new self($url, trim((string) ($server['accesshash'] ?? '')), $opt);
    }

    public function baseUrl(): string
    {
        return $this->base;
    }

    // ---- transport ----------------------------------------------------------------------------------------------------

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $body
     * @return mixed the answer's `data`
     */
    public function request(string $method, string $path, ?array $body = null, array $query = [])
    {
        $url = $this->base . '/api/v1' . $path . ($query === [] ? '' : '?' . http_build_query($query));
        $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json'];
        if ((int) $this->opt['server_id'] > 0) {
            $headers[] = 'X-NimVor-Server: ' . (int) $this->opt['server_id'];
        }
        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        }
        for ($try = 0; ; $try++) {
            $r = $this->send($method, $url, $headers, $payload);
            // The panel allows 120 requests a minute per token: wait for what it asks, once, a few seconds at most.
            if ($r['status'] === 429 && $try === 0) {
                $wait = (int) ($r['headers']['retry-after'] ?? 2);
                usleep(max(1, min(5, $wait)) * 1000000);
                continue;
            }
            break;
        }
        $json = json_decode($r['body'], true);
        if ($r['status'] >= 200 && $r['status'] < 300 && is_array($json) && ($json['success'] ?? false) === true) {
            return $json['data'] ?? null;
        }
        $e = new NimVorApiException($this->message($r['status'], $json));
        $e->httpStatus = $r['status'];
        $err = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : [];
        $e->errorCode = (string) ($err['code'] ?? ($r['status'] === 0 ? 'unreachable' : 'http_' . $r['status']));
        $e->fields = is_array($err['fields'] ?? null) ? $err['fields'] : [];
        $e->details = $err;
        throw $e;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function send(string $method, string $url, array $headers, ?string $payload): array
    {
        $t = $this->opt['transport'];
        if (is_callable($t)) {
            return $t($method, $url, $headers, $payload);
        }
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'headers' => [], 'body' => ''];
        }
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => (int) $this->opt['timeout'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => (bool) $this->opt['verify_tls'],
            CURLOPT_SSL_VERIFYHOST => $this->opt['verify_tls'] ? 2 : 0,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if ($this->opt['pin'] !== '') {
            curl_setopt($ch, CURLOPT_PINNEDPUBLICKEY, (string) $this->opt['pin']);
        }
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            return ['status' => 0, 'headers' => ['error' => $err], 'body' => ''];
        }
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $body];
    }

    private function message(int $status, mixed $json): string
    {
        if (is_array($json) && is_array($json['error'] ?? null) && ($json['error']['message'] ?? '') !== '') {
            return (string) $json['error']['message'];
        }
        return match (true) {
            $status === 0 => 'The panel could not be reached (check the address, the port, the firewall and the TLS certificate).',
            $status === 401 => 'The panel refused the API token (it is wrong, expired or revoked).',
            $status === 403 => 'The API token is not allowed to do that.',
            $status === 404 => 'The panel has no such API address (is this a NimVor panel, and is it up to date?).',
            $status === 429 => 'The panel is limiting requests (120 per minute per token). Try again in a minute.',
            default => 'The panel answered with HTTP ' . $status . '.',
        };
    }

    // ---- the calls ---------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function me(): array
    {
        return (array) $this->request('GET', '/me');
    }

    /** @return array<string, mixed> */
    public function server(): array
    {
        return (array) $this->request('GET', '/server');
    }

    /** @return list<array<string, mixed>> */
    public function plans(): array
    {
        return array_values((array) $this->request('GET', '/plans'));
    }

    /** @return array<string, mixed>|null the plan whose id, or name (any case), is $ref */
    public function plan(string $ref): ?array
    {
        foreach ($this->plans() as $p) {
            if ((string) $p['id'] === $ref || mb_strtolower((string) $p['name']) === mb_strtolower($ref)) {
                return $p;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    public function findUser(string $username): ?array
    {
        if (isset($this->userCache[$username])) {
            return $this->userCache[$username];
        }
        foreach ((array) $this->request('GET', '/users') as $u) {
            if (is_array($u) && ($u['username'] ?? '') === $username) {
                return $this->userCache[$username] = $u;
            }
        }
        return null;
    }

    /** @return array<string, mixed> */
    public function requireUser(string $username): array
    {
        $u = $this->findUser($username);
        if ($u === null) {
            $e = new NimVorApiException('There is no NimVor account named "' . $username . '" on this server.');
            $e->errorCode = 'account_missing';
            throw $e;
        }
        return $u;
    }

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    public function createAccount(array $fields): array
    {
        return (array) $this->request('POST', '/accounts', $fields);
    }

    /**
     * What each account uses against its plan (disk and this month's bandwidth in MB, websites, databases, email accounts, ...).
     * Needs NimVor 2.49.0 or later; an older panel answers 404 (the caller falls back to counting what it can see).
     *
     * @return list<array<string, mixed>>
     */
    public function accountUsage(?int $userId = null): array
    {
        return array_values((array) $this->request('GET', '/usage/accounts', null, $userId === null ? [] : ['user_id' => $userId]));
    }

    /** @return array<string, mixed> */
    public function suspend(int $userId, string $reason): array
    {
        return (array) $this->request('POST', '/users/' . $userId . '/suspend', ['reason' => mb_substr($reason, 0, 250)]);
    }

    /** @return array<string, mixed> */
    public function unsuspend(int $userId): array
    {
        return (array) $this->request('POST', '/users/' . $userId . '/unsuspend', []);
    }

    /** @return array<string, mixed> */
    public function terminate(int $userId): array
    {
        return (array) $this->request('POST', '/users/' . $userId . '/terminate', ['confirm' => 'TERMINATE']);
    }

    /**
     * A one-time sign-in address for the account (valid once, for a minute). Needs NimVor 2.48.0 or later.
     *
     * @return array{url: string, expires_in: int}
     */
    public function loginLink(int $userId, string $redirect = '/'): array
    {
        return (array) $this->request('POST', '/users/' . $userId . '/login-link', ['redirect' => $redirect]);
    }

    /** @return array<string, mixed> */
    public function setPassword(int $userId, string $password): array
    {
        return (array) $this->request('PATCH', '/users/' . $userId, ['password' => $password]);
    }

    /** @return array<string, mixed> */
    public function setPlan(int $userId, int $planId): array
    {
        return (array) $this->request('PUT', '/users/' . $userId . '/plan', ['plan_id' => $planId]);
    }

    /** @return list<array<string, mixed>> every website of the server the token may see */
    public function websites(): array
    {
        return array_values((array) $this->request('GET', '/websites'));
    }

    /** @return list<array<string, mixed>> the websites of one account */
    public function websitesOf(int $userId): array
    {
        return array_values(array_filter($this->websites(), static fn ($w): bool => is_array($w) && (int) ($w['owner_id'] ?? 0) === $userId));
    }

    /** @return array<string, mixed> a website that belongs to the account, or an exception: the token can see every account's websites, so this is the guard */
    public function ownedWebsite(int $userId, int $websiteId): array
    {
        foreach ($this->websitesOf($userId) as $w) {
            if ((int) $w['id'] === $websiteId) {
                return $w;
            }
        }
        $e = new NimVorApiException('That website does not belong to this hosting account.');
        $e->errorCode = 'not_owned';
        throw $e;
    }

    /** @return list<array<string, mixed>> */
    public function mailDomains(): array
    {
        return array_values((array) $this->request('GET', '/mail/domains'));
    }

    /** @return list<array<string, mixed>> */
    public function databases(): array
    {
        return array_values((array) $this->request('GET', '/databases'));
    }

    /** @return list<array<string, mixed>> */
    public function backups(int $websiteId): array
    {
        return array_values((array) $this->request('GET', '/websites/' . $websiteId . '/backups'));
    }

    /** @return array<string, mixed> a job's state */
    public function job(string $id): array
    {
        return (array) $this->request('GET', '/jobs/' . rawurlencode($id));
    }

    /** Waits for a background job; true when it finished well, false when it failed or did not finish in time. */
    public function waitForJob(string $id, int $seconds = 120): bool
    {
        $until = time() + $seconds;
        do {
            $j = $this->job($id);
            $status = (string) (($j['job'] ?? [])['status'] ?? '');
            if (in_array($status, ['succeeded', 'success', 'completed', 'done'], true) || (($j['done'] ?? false) === true && !in_array($status, ['failed', 'error'], true))) {
                return true;
            }
            if (in_array($status, ['failed', 'error', 'cancelled'], true)) {
                return false;
            }
            usleep(1500000);
        } while (time() < $until);
        return false;
    }
}
