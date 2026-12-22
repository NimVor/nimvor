<?php

declare(strict_types=1);

/** A stateful fake of the parts of /api/v1 the module uses. */
final class FakePanel
{
    public array $calls = [];
    public array $users = [];
    public array $sites = [];
    public array $mail = [];
    public array $dbs = [];
    public array $plans = [['id' => 2, 'name' => 'Starter', 'description' => '5 websites', 'owner_id' => null, 'users' => 1, 'limits' => ['max_websites' => 5, 'max_databases' => 10, 'max_email_accounts' => 20, 'disk_quota_mb' => 10240]], ['id' => 3, 'name' => 'Business', 'description' => '', 'owner_id' => null, 'users' => 0, 'limits' => ['max_websites' => 50]]];
    public string $role = 'admin';
    public string $ability = 'write';
    public int $rate = 0;
    public bool $backupFails = false;
    public bool $oldPanel = false;
    public bool $noUsage = false;
    public string $token = 'nimvor_0123456789abcdef0123456789abcdef';

    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $path = preg_replace('#^/api/v1#', '', $path);
        $b = $body === null ? [] : (array) json_decode($body, true);
        $this->calls[] = [$method, $path, $b, $headers];
        if (!in_array('Authorization: Bearer ' . $this->token, $headers, true)) {
            return $this->err(401, 'unauthorized', 'bad token');
        }
        if ($this->rate > 0) { $this->rate--; return ['status' => 429, 'headers' => ['retry-after' => '0'], 'body' => '{}']; }
        $m = [];
        switch (true) {
            case $path === '/me': return $this->ok(['id' => 1, 'username' => 'admin', 'role' => $this->role, 'scope' => 'all', 'token' => ['name' => 't', 'ability' => $this->ability]]);
            case $path === '/server': return $this->ok(['info' => ['agent_version' => '2.47.2', 'os' => ['name' => 'Ubuntu', 'version' => '24.04']]]);
            case $path === '/plans': return $this->ok($this->plans);
            case $path === '/usage/accounts':
                if ($this->noUsage) { return $this->err(404, 'not_found', 'no such API address'); }
                $rows = [];
                foreach ($this->users as $u) {
                    if (isset($query['user_id']) && (int) $query['user_id'] !== $u['id']) { continue; }
                    $lim = [];
                    foreach ($this->plans as $pl) { if ($pl['id'] === ($u['plan_id'] ?? null)) { $lim = $pl['limits']; } }
                    $mine = array_filter($this->sites, static fn ($w) => $w['owner_id'] === $u['id']);
                    $rows[] = ['user_id' => $u['id'], 'username' => $u['username'], 'plan_id' => $u['plan_id'] ?? null, 'plan_name' => null, 'suspended' => !empty($u['suspended']), 'usage' => [
                        'disk' => ['used' => 52, 'limit' => (int) ($lim['disk_quota_mb'] ?? 0)],
                        'bandwidth' => ['used' => 300, 'limit' => (int) ($lim['bandwidth_mb'] ?? 0)],
                        'websites' => ['used' => count($mine), 'limit' => (int) ($lim['max_websites'] ?? 0)],
                        'databases' => ['used' => count(array_filter($this->dbs, static fn ($d) => isset($mine[$d['website_id']]))), 'limit' => (int) ($lim['max_databases'] ?? 0)],
                        'email_accounts' => ['used' => array_sum(array_map(static fn ($m) => $m['owner_id'] === $u['id'] ? $m['mailboxes'] : 0, $this->mail)), 'limit' => (int) ($lim['max_email_accounts'] ?? 0)],
                    ]];
                }
                return $this->ok($rows);
            case $path === '/users' && $method === 'GET': return $this->ok(array_values($this->users));
            case $path === '/accounts':
                if (isset($b['password']) && strlen($b['password']) < 8) { return $this->err(422, 'validation_failed', 'The password is too short.', ['password' => 'at least 8 characters']); }
                $id = 10 + count($this->users);
                $u = ['id' => $id, 'username' => $b['username'], 'email' => $b['email'], 'display_name' => $b['display_name'] ?? '', 'is_active' => true, 'suspended' => false, 'suspend_reason' => '', 'plan_id' => $b['plan_id'] ?? null, 'plan_name' => 'Starter', 'last_login_at' => null];
                $this->users[$id] = $u;
                $sid = 0;
                if (isset($b['domain'])) { $sid = 100 + count($this->sites); $this->sites[$sid] = ['id' => $sid, 'domain' => $b['domain'], 'owner_id' => $id, 'https' => false, 'enabled' => true, 'php_version' => '8.3', 'kind' => 'php']; }
                return $this->ok(['user' => $u, 'website_id' => $sid] + (!empty($b['generate_password']) ? ['password' => 'Gen-Pass-123456'] : []), 201);
            case preg_match('#^/users/(\d+)/suspend$#', $path, $m): $this->users[(int) $m[1]]['suspended'] = true; $this->users[(int) $m[1]]['suspend_reason'] = $b['reason'] ?? ''; return $this->ok(['user' => $this->users[(int) $m[1]], 'warnings' => []]);
            case preg_match('#^/users/(\d+)/unsuspend$#', $path, $m): $this->users[(int) $m[1]]['suspended'] = false; return $this->ok(['user' => $this->users[(int) $m[1]], 'warnings' => []]);
            case preg_match('#^/users/(\d+)/terminate$#', $path, $m):
                if (($b['confirm'] ?? '') !== 'TERMINATE') { return $this->err(422, 'validation_failed', 'confirm'); }
                unset($this->users[(int) $m[1]]);
                return $this->ok(['terminated' => (int) $m[1], 'message' => 'Terminated: 1 website(s).']);
            case preg_match('#^/users/(\d+)/login-link$#', $path, $m):
                if ($this->oldPanel) { return $this->err(404, 'not_found', 'no such API address'); }
                return $this->ok(['url' => 'http://panel.internal:8443/sso/nvl_' . str_repeat('a', 48) . '?r=' . urlencode($b['redirect'] ?? '/'), 'expires_in' => 60, 'redirect' => $b['redirect'] ?? '/'], 201);
            case preg_match('#^/users/(\d+)/plan$#', $path, $m): $this->users[(int) $m[1]]['plan_id'] = $b['plan_id']; return $this->ok(['user' => $this->users[(int) $m[1]], 'warnings' => []]);
            case preg_match('#^/users/(\d+)$#', $path, $m) && $method === 'PATCH': return $this->ok($this->users[(int) $m[1]]);
            case $path === '/websites' && $method === 'GET': return $this->ok(array_values($this->sites));
            case $path === '/databases' && $method === 'GET': return $this->ok(array_values($this->dbs));
            case $path === '/databases' && $method === 'POST': $this->dbs[] = ['id' => 1, 'name' => $b['name'], 'website_id' => $b['website_id']]; return $this->ok(['database_id' => 1, 'user' => 'u_' . $b['name'], 'password' => 'Db-Pass-1234'], 201);
            case $path === '/mail/domains' && $method === 'GET': return $this->ok(array_values($this->mail));
            case preg_match('#^/mail/domains/(\d+)/mailboxes$#', $path, $m): return $this->ok(['mailbox' => ['address' => $b['local'] . '@x'], 'password' => 'Mb-Pass-1234'], 201);
            case preg_match('#^/websites/(\d+)/backups$#', $path, $m) && $method === 'POST': return $this->ok(['job_id' => 'job' . $m[1]], 202);
            case preg_match('#^/websites/(\d+)/backups$#', $path, $m): return $this->ok([['id' => 1, 'label' => 'x', 'status' => 'completed', 'size' => 5, 'created_at' => '2026-12-12T10:00:00Z']]);
            case preg_match('#^/jobs/job(\d+)$#', $path, $m): return $this->ok(['job' => ['id' => 'job' . $m[1], 'status' => $this->backupFails ? 'failed' : 'succeeded'], 'done' => true]);
            case preg_match('#^/websites/(\d+)/(ssl|subdomains|ftp|reapply)$#', $path, $m): return $this->ok(['domain' => 'blog.x', 'login' => 'designer@x', 'password' => 'Ftp-Pass-1234'], 201);
        }
        return $this->err(404, 'not_found', 'no such address');
    }

    private function ok($data, int $status = 200): array { return ['status' => $status, 'headers' => [], 'body' => json_encode(['success' => true, 'data' => $data])]; }
    private function err(int $status, string $code, string $msg, array $fields = []): array { return ['status' => $status, 'headers' => [], 'body' => json_encode(['success' => false, 'error' => ['code' => $code, 'message' => $msg] + ($fields ? ['fields' => $fields] : [])])]; }
    public function paths(): array { return array_map(static fn ($c) => $c[0] . ' ' . $c[1], $this->calls); }
}
