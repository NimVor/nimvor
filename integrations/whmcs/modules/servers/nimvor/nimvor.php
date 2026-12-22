<?php

/**
 * NimVor server module for WHMCS: provisions hosting on a NimVor panel through its REST API (/api/v1).
 *
 * Add a server of this module in WHMCS: the panel's address and port (default 8443), "Secure" on, and an API token of a NimVor
 * administrator (or reseller) in the "Access Hash" field. The module never runs a command on the server and never stores a
 * customer's password: it sends it once, to the panel.
 *
 * Written against the public WHMCS provisioning-module interface; it contains no code of WHMCS's own modules.
 */

if (!defined('WHMCS') && !defined('NIMVOR_TEST')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__ . '/nimvor_api.php';

function nimvor_MetaData()
{
    return [
        'DisplayName' => 'NimVor',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultNonSSLPort' => '80',
        'DefaultSSLPort' => '8443',
        'ServiceSingleSignOnLabel' => 'Open the NimVor panel',
        'AdminSingleSignOnLabel' => 'Open the NimVor panel',
        'ListAccountsUniqueIdentifierDisplayName' => 'Domain',
        'ListAccountsUniqueIdentifierField' => 'domain',
        'ListAccountsProductField' => 'configoption1',
    ];
}

/** configoption1 … configoption10, in this order. */
function nimvor_ConfigOptions(array $params = [])
{
    return [
        'NimVor plan' => ['Type' => 'text', 'Size' => '25', 'Loader' => 'nimvor_ListPlans', 'SimpleMode' => true, 'Description' => 'The plan\'s id or name (the list is read from the panel)'],
        'Publish SPF, DKIM, DMARC' => ['Type' => 'yesno', 'Description' => 'In the website\'s DNS zone, when NimVor hosts the DNS', 'SimpleMode' => true],
        'Filter mail for spam' => ['Type' => 'yesno', 'Description' => 'Spam filter on for new accounts', 'SimpleMode' => true],
        'PHP version' => ['Type' => 'text', 'Size' => '8', 'Description' => 'For the first website, e.g. 8.3 (empty: the server\'s default)'],
        'Back up before terminating' => ['Type' => 'yesno', 'Description' => 'Back every website up first; nothing is deleted if a backup fails', 'SimpleMode' => true],
        'Panel address for customers' => ['Type' => 'text', 'Size' => '40', 'Description' => 'e.g. https://panel.example.com:8443 (empty: the server\'s address)'],
        'Webmail address' => ['Type' => 'text', 'Size' => '40', 'Description' => 'Shown as a button in the client area'],
        'Skip certificate check' => ['Type' => 'yesno', 'Description' => 'Only for a self-signed panel certificate you cannot pin'],
        'Certificate pin' => ['Type' => 'text', 'Size' => '40', 'Description' => 'sha256//… public key pin of the panel certificate'],
        'NimVor server id' => ['Type' => 'text', 'Size' => '5', 'Description' => 'Only when the panel manages several servers'],
    ];
}

// ---- plumbing ---------------------------------------------------------------------------------------------------------

function _nimvor_flag(array $params, string $key): bool
{
    return in_array(strtolower((string) ($params[$key] ?? '')), ['on', 'yes', '1', 'true'], true);
}

function _nimvor_token(array $params): string
{
    $hash = trim((string) ($params['serveraccesshash'] ?? ''));
    return $hash !== '' ? $hash : trim((string) ($params['serverpassword'] ?? ''));
}

function _nimvor_api(array $params): NimVorApi
{
    return NimVorApi::fromServer([
        'hostname' => (string) ($params['serverhostname'] ?? ''),
        'ipaddress' => (string) ($params['serverip'] ?? ''),
        'port' => (string) ($params['serverport'] ?? ''),
        'is_secure' => !empty($params['serversecure']) ? 'https://' : 'http://',
        'accesshash' => _nimvor_token($params),
    ], [
        'verify_tls' => !_nimvor_flag($params, 'configoption8'),
        'pin' => trim((string) ($params['configoption9'] ?? '')),
        'server_id' => (int) ($params['configoption10'] ?? 0),
        'transport' => $params['_transport'] ?? null,
    ]);
}

/** The call's parameters with every secret removed. */
function _nimvor_redacted(array $params): array
{
    foreach (['serverpassword', 'serveraccesshash', 'password', 'configoption9'] as $k) {
        if (isset($params[$k]) && $params[$k] !== '') {
            $params[$k] = '***';
        }
    }
    unset($params['_transport']);
    return $params;
}

function _nimvor_log(array $params, string $action, string $message): void
{
    if (function_exists('logModuleCall')) {
        logModuleCall('nimvor', $action, _nimvor_redacted($params), $message, $message);
    }
}

/** What WHMCS shows the administrator: the panel's message, with the refused fields. */
function _nimvor_fail(array $params, string $action, Throwable $e): string
{
    $msg = $e instanceof NimVorApiException ? $e->friendly() : $e->getMessage();
    _nimvor_log($params, $action, $msg . ($e instanceof NimVorApiException ? ' [HTTP ' . $e->httpStatus . ' ' . $e->errorCode . ']' : ''));
    return $msg;
}

function _nimvor_username(string $wanted, string $domain): string
{
    $u = strtolower(preg_replace('/[^a-z0-9_-]/i', '', $wanted) ?? '');
    if ($u === '') {
        $u = strtolower(preg_replace('/[^a-z0-9]/i', '', explode('.', $domain)[0]) ?? '');
    }
    $u = ltrim($u, '0123456789_-');
    $u = $u === '' ? 'site' : substr($u, 0, 31);
    return strlen($u) < 3 ? str_pad($u, 3, 'x') : $u;
}

function _nimvor_domain_ok(string $d): bool
{
    return preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $d) === 1;
}

function _nimvor_panel_url(array $params, NimVorApi $api): string
{
    $u = trim((string) ($params['configoption6'] ?? ''));
    return preg_match('#^https?://[^\s]+$#i', $u) === 1 ? rtrim($u, '/') : $api->baseUrl();
}

/** A value the customer sent (a client-area form), or '' (tests pass them in $params['_request']). */
function _nimvor_req(array $params, string $key): string
{
    $v = $params['_request'][$key] ?? $_POST[$key] ?? $_GET[$key] ?? '';
    return is_string($v) ? $v : '';
}

/** Gives WHMCS the username the account really got (it may have been made valid). */
function _nimvor_store_username(array $params, string $username): void
{
    if ($username === (string) ($params['username'] ?? '') || empty($params['serviceid']) || !function_exists('localAPI')) {
        return;
    }
    localAPI('UpdateClientProduct', ['serviceid' => (int) $params['serviceid'], 'serviceusername' => $username]);
}

// ---- server -----------------------------------------------------------------------------------------------------------

/** The plans of the panel (the ones this token may assign), for the product's plan list: id => label. */
function nimvor_ListPlans(array $params)
{
    try {
        $list = [];
        foreach (_nimvor_api($params)->plans() as $p) {
            $list[(string) $p['id']] = $p['name'] . ($p['description'] !== '' ? ' (' . $p['description'] . ')' : '');
        }
        return $list;
    } catch (Throwable $e) {
        _nimvor_fail($params, 'ListPlans', $e);
        return [];
    }
}

function nimvor_TestConnection(array $params)
{
    try {
        $api = _nimvor_api($params);
        $me = $api->me();
        if (!in_array((string) ($me['role'] ?? ''), ['admin', 'reseller'], true)) {
            return ['success' => false, 'error' => 'This token belongs to a ' . ($me['role'] ?? 'user') . '. The API is for administrators and resellers: create the token as one.'];
        }
        if (($me['token']['ability'] ?? 'write') === 'read') {
            return ['success' => false, 'error' => 'This token is read-only. Create one that may make changes (Read and write).'];
        }
        $info = $api->server()['info'] ?? [];
        $plans = count($api->plans());
        return ['success' => true, 'error' => '', 'message' => 'Connected as ' . ($me['username'] ?? '?') . ' (' . ($me['role'] ?? '?') . '); NimVor agent ' . ($info['agent_version'] ?? '?') . '; ' . $plans . ' plan(s) can be sold.'];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => _nimvor_fail($params, 'TestConnection', $e)];
    }
}

// ---- the account's life -----------------------------------------------------------------------------------------------

function nimvor_CreateAccount(array $params)
{
    try {
        $api = _nimvor_api($params);
        $client = (array) ($params['clientsdetails'] ?? []);
        $domain = strtolower(trim((string) ($params['domain'] ?? '')));
        if ($domain !== '' && !_nimvor_domain_ok($domain)) {
            return '"' . $domain . '" is not a valid domain name.';
        }
        $email = trim((string) ($client['email'] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'The client has no valid email address.';
        }
        $username = _nimvor_username((string) ($params['username'] ?? ''), $domain);

        // Safe to repeat: an account that already exists for the same client is kept; one that belongs to someone else is refused.
        $existing = $api->findUser($username);
        if ($existing !== null) {
            if (strcasecmp((string) $existing['email'], $email) !== 0) {
                return 'The username "' . $username . '" is already used by another customer on this server. Change the username of this service and try again.';
            }
            _nimvor_store_username($params, $username);
            return 'success';
        }

        $ref = trim((string) ($params['configoption1'] ?? ''));
        $plan = $ref === '' ? null : $api->plan($ref);
        if ($ref !== '' && $plan === null) {
            return 'The plan "' . $ref . '" does not exist on this panel (or the token may not assign it). Reload the plan list of the product.';
        }

        $name = trim((string) ($client['firstname'] ?? '') . ' ' . (string) ($client['lastname'] ?? ''));
        $fields = ['username' => $username, 'email' => $email, 'display_name' => $name !== '' ? $name : ((string) ($client['companyname'] ?? '') ?: $username)];
        $password = (string) ($params['password'] ?? '');
        $password !== '' ? $fields['password'] = $password : $fields['generate_password'] = true;
        if ($domain !== '') {
            $fields['domain'] = $domain;
            $fields['www'] = true;
            $php = trim((string) ($params['configoption4'] ?? ''));
            if ($php !== '') {
                $fields['php_version'] = $php;
            }
            if (_nimvor_flag($params, 'configoption2')) {
                $fields += ['dns_spf' => true, 'dns_dkim' => true, 'dns_dmarc' => true];
            }
        }
        if (_nimvor_flag($params, 'configoption3')) {
            $fields += ['spam_filter' => true, 'spam_box' => true];
        }
        if ($plan !== null) {
            $fields['plan_id'] = (int) $plan['id'];
        }
        $res = $api->createAccount($fields);
        _nimvor_store_username($params, $username);
        if (isset($res['password']) && function_exists('localAPI') && !empty($params['serviceid'])) {
            localAPI('UpdateClientProduct', ['serviceid' => (int) $params['serviceid'], 'servicepassword' => (string) $res['password']]);
        }
        return 'success';
    } catch (Throwable $e) {
        return _nimvor_fail($params, 'CreateAccount', $e);
    }
}

function nimvor_SuspendAccount(array $params)
{
    try {
        $api = _nimvor_api($params);
        $u = $api->requireUser((string) $params['username']);
        if (empty($u['suspended'])) {
            $api->suspend((int) $u['id'], (string) ($params['suspendreason'] ?? '') !== '' ? (string) $params['suspendreason'] : 'Suspended by WHMCS');
        }
        return 'success';
    } catch (Throwable $e) {
        return _nimvor_fail($params, 'SuspendAccount', $e);
    }
}

function nimvor_UnsuspendAccount(array $params)
{
    try {
        $api = _nimvor_api($params);
        $api->unsuspend((int) $api->requireUser((string) $params['username'])['id']);
        return 'success';
    } catch (Throwable $e) {
        return _nimvor_fail($params, 'UnsuspendAccount', $e);
    }
}

/** Deletes everything of the account. With "Back up before terminating" on, every website is backed up first and a failed backup stops it. */
function nimvor_TerminateAccount(array $params)
{
    try {
        $api = _nimvor_api($params);
        $u = $api->findUser((string) $params['username']);
        if ($u === null) {
            return 'success';
        }
        if (_nimvor_flag($params, 'configoption5')) {
            foreach ($api->websitesOf((int) $u['id']) as $w) {
                $job = (array) $api->request('POST', '/websites/' . (int) $w['id'] . '/backups', ['files' => true, 'databases' => true, 'label' => 'before termination']);
                if (!$api->waitForJob((string) ($job['job_id'] ?? ''), 300)) {
                    return 'The backup of ' . $w['domain'] . ' did not finish, so nothing was deleted. Check it in the panel, then terminate again (or turn the backup option off).';
                }
            }
        }
        $api->terminate((int) $u['id']);
        return 'success';
    } catch (Throwable $e) {
        return _nimvor_fail($params, 'TerminateAccount', $e);
    }
}

function nimvor_Renew(array $params)
{
    return 'success';
}

function nimvor_ChangePassword(array $params)
{
    try {
        $api = _nimvor_api($params);
        if ((string) ($params['password'] ?? '') === '') {
            return 'No password was given.';
        }
        $api->setPassword((int) $api->requireUser((string) $params['username'])['id'], (string) $params['password']);
        return 'success';
    } catch (Throwable $e) {
        return _nimvor_fail($params, 'ChangePassword', $e);
    }
}

function nimvor_ChangePackage(array $params)
{
    try {
        $api = _nimvor_api($params);
        $plan = $api->plan(trim((string) ($params['configoption1'] ?? '')));
        if ($plan === null) {
            return 'The plan "' . ($params['configoption1'] ?? '') . '" does not exist on this panel.';
        }
        $api->setPlan((int) $api->requireUser((string) $params['username'])['id'], (int) $plan['id']);
        return 'success';
    } catch (Throwable $e) {
        return _nimvor_fail($params, 'ChangePackage', $e);
    }
}

// ---- signing in -------------------------------------------------------------------------------------------------------

/** WHMCS's "app" parameter (the cPanel module's names) to the panel page that matches; anything else opens the dashboard. */
function _nimvor_page(string $app): string
{
    return [
        'Email_Accounts' => '/mail', 'Email_Forwarders' => '/mail', 'Email_AutoResponders' => '/mail',
        'Domains_SubDomains' => '/websites', 'Domains_AddonDomains' => '/websites', 'FileManager_Home' => '/websites',
        'Database_MySQL' => '/databases', 'Database_phpMyAdmin' => '/databases',
        'Backups_Home' => '/backups', 'Cron_Home' => '/cron',
    ][$app] ?? '/';
}

/**
 * Single sign-on: asks the panel for a one-time address (valid once, for a minute) that signs the client in as their account.
 * A panel older than 2.48.0 has no such address; the client then lands on the sign-in page and uses the service's username and password.
 */
function nimvor_ServiceSingleSignOn(array $params)
{
    try {
        $api = _nimvor_api($params);
        $app = (string) ($params['_request']['app'] ?? $_GET['app'] ?? '');
        $u = $api->requireUser((string) $params['username']);
        try {
            $link = $api->loginLink((int) $u['id'], _nimvor_page($app));
        } catch (NimVorApiException $e) {
            if (in_array($e->httpStatus, [404, 405], true)) {
                return ['success' => true, 'redirectTo' => _nimvor_panel_url($params, $api)];
            }
            throw $e;
        }
        $url = (string) $link['url'];
        $public = trim((string) ($params['configoption6'] ?? ''));
        if (preg_match('#^https?://[^\s]+$#i', $public) === 1 && ($pos = strpos($url, '/sso/')) !== false) {
            $url = rtrim($public, '/') . substr($url, $pos);
        }
        return ['success' => true, 'redirectTo' => $url];
    } catch (Throwable $e) {
        return ['success' => false, 'errorMsg' => _nimvor_fail($params, 'ServiceSingleSignOn', $e)];
    }
}

/** The administrator is sent to the panel's sign-in page (a panel administrator has their own login). */
function nimvor_AdminSingleSignOn(array $params)
{
    try {
        return ['success' => true, 'redirectTo' => _nimvor_panel_url($params, _nimvor_api($params))];
    } catch (Throwable $e) {
        return ['success' => false, 'errorMsg' => _nimvor_fail($params, 'AdminSingleSignOn', $e)];
    }
}

// ---- usage ------------------------------------------------------------------------------------------------------------

/**
 * Writes what each account uses (disk space and this month's bandwidth, in MB) and the plan's limits into the services of this server.
 * From NimVor 2.49.0 the panel reports the usage itself; an older panel gives no usage figure, so only the limits are written and the
 * usage columns keep what they have.
 */
function nimvor_UsageUpdate(array $params)
{
    try {
        $api = _nimvor_api($params);
        $rows = null;
        try {
            $rows = $api->accountUsage();
        } catch (NimVorApiException $e) {
            if (!in_array($e->httpStatus, [404, 405], true)) {
                throw $e;
            }
        }
        $n = 0;
        $now = date('Y-m-d H:i:s');
        if ($rows !== null) {
            foreach ($rows as $r) {
                $u = (array) $r['usage'];
                $row = [
                    'diskusage' => (int) ($u['disk']['used'] ?? 0), 'disklimit' => (int) ($u['disk']['limit'] ?? 0),
                    'bwusage' => (int) ($u['bandwidth']['used'] ?? 0), 'bwlimit' => (int) ($u['bandwidth']['limit'] ?? 0),
                    'lastupdate' => $now,
                ];
                if (_nimvor_db_update((int) ($params['serverid'] ?? 0), (string) $r['username'], $row)) {
                    $n++;
                }
            }
        } else {
            $limits = [];
            foreach ($api->plans() as $p) {
                $limits[(int) $p['id']] = (array) ($p['limits'] ?? []);
            }
            foreach ($api->request('GET', '/users') as $u) {
                if (($u['role']['name'] ?? '') === 'admin') {
                    continue;
                }
                $lim = $limits[(int) ($u['plan_id'] ?? 0)] ?? [];
                if (_nimvor_db_update((int) ($params['serverid'] ?? 0), (string) $u['username'], ['disklimit' => (int) ($lim['disk_quota_mb'] ?? 0), 'bwlimit' => (int) ($lim['bandwidth_mb'] ?? 0), 'lastupdate' => $now])) {
                    $n++;
                }
            }
        }
        return $n . ' account(s) updated.';
    } catch (Throwable $e) {
        return _nimvor_fail($params, 'UsageUpdate', $e);
    }
}

/** @param array<string, mixed> $row */
function _nimvor_db_update(int $serverId, string $username, array $row): bool
{
    if (!class_exists('\\WHMCS\\Database\\Capsule')) {
        return false;
    }
    return \WHMCS\Database\Capsule::table('tblhosting')->where('server', $serverId)->where('username', $username)->whereIn('domainstatus', ['Active', 'Suspended'])->update($row) > 0;
}

// ---- import and counts (the "import accounts" tools of WHMCS) -----------------------------------------------------------

function nimvor_ListAccounts(array $params)
{
    try {
        $api = _nimvor_api($params);
        $plans = [];
        foreach ($api->plans() as $p) {
            $plans[(int) $p['id']] = (string) $p['id'];
        }
        $sites = [];
        foreach ($api->websites() as $w) {
            $sites[(int) ($w['owner_id'] ?? 0)][] = $w;
        }
        $accounts = [];
        foreach ($api->request('GET', '/users') as $u) {
            if (($u['role']['name'] ?? '') === 'admin') {
                continue;
            }
            $first = ($sites[(int) $u['id']][0] ?? []);
            $accounts[] = [
                'name' => (string) ($u['display_name'] ?? ''),
                'email' => (string) $u['email'],
                'username' => (string) $u['username'],
                'domain' => (string) ($first['domain'] ?? ''),
                'uniqueIdentifier' => (string) ($first['domain'] ?? $u['username']),
                'product' => $plans[(int) ($u['plan_id'] ?? 0)] ?? '',
                'primaryip' => '',
                'created' => (string) ($u['created_at'] ?? ''),
                'status' => !empty($u['suspended']) ? 'Suspended' : 'Active',
            ];
        }
        return ['success' => true, 'accounts' => $accounts];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => _nimvor_fail($params, 'ListAccounts', $e)];
    }
}

function nimvor_GetUserCount(array $params)
{
    try {
        $n = 0;
        foreach (_nimvor_api($params)->request('GET', '/users') as $u) {
            if (($u['role']['name'] ?? '') !== 'admin') {
                $n++;
            }
        }
        return ['success' => true, 'totalAccounts' => $n, 'ownedAccounts' => $n];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => _nimvor_fail($params, 'GetUserCount', $e)];
    }
}

// ---- the client area --------------------------------------------------------------------------------------------------

/** Everything the page shows, read live from the panel. A panel that is down gives a notice instead of an error page. */
function nimvor_ClientArea(array $params)
{
    $vars = ['nimvor' => ['ok' => false, 'error' => ''], 'serviceid' => (int) ($params['serviceid'] ?? 0)];
    try {
        $api = _nimvor_api($params);
        $u = $api->requireUser((string) $params['username']);
        $plan = null;
        foreach ($api->plans() as $p) {
            if ((int) $p['id'] === (int) ($u['plan_id'] ?? 0)) {
                $plan = $p;
            }
        }
        $sites = $api->websitesOf((int) $u['id']);
        $ids = array_map(static fn ($w): int => (int) $w['id'], $sites);
        $dbs = array_values(array_filter($api->databases(), static fn ($d): bool => in_array((int) ($d['website_id'] ?? 0), $ids, true)));
        $mail = array_values(array_filter($api->mailDomains(), static fn ($m): bool => (int) ($m['owner_id'] ?? 0) === (int) $u['id']));
        $boxes = array_sum(array_map(static fn ($m): int => (int) ($m['mailboxes'] ?? 0), $mail));
        $lim = (array) ($plan['limits'] ?? []);
        $meter = static fn (string $label, int $used, int $limit): array => ['label' => $label, 'used' => $used, 'limit' => $limit, 'percent' => $limit > 0 ? min(100, (int) round($used * 100 / $limit)) : 0, 'unlimited' => $limit <= 0];
        $backups = [];
        foreach (array_slice($sites, 0, 5) as $w) {
            foreach (array_slice($api->backups((int) $w['id']), 0, 3) as $b) {
                $backups[] = ['domain' => $w['domain'], 'status' => (string) $b['status'], 'created_at' => (string) $b['created_at']];
            }
        }
        $disk = [];
        try {
            $mine = $api->accountUsage((int) $u['id'])[0]['usage'] ?? [];
            foreach (['disk' => 'Disk space (MB)', 'bandwidth' => 'Bandwidth this month (MB)'] as $k => $label) {
                if (isset($mine[$k])) {
                    $disk[] = $meter($label, (int) $mine[$k]['used'], (int) $mine[$k]['limit']);
                }
            }
        } catch (NimVorApiException $e) {
            // A panel before 2.49.0 has no usage answer: the page shows the counts only.
        }
        $vars['nimvor'] = [
            'ok' => true, 'error' => '',
            'username' => $u['username'],
            'suspended' => !empty($u['suspended']),
            'plan' => (string) ($plan['name'] ?? $u['plan_name'] ?? ''),
            'webmail_url' => (string) ($params['configoption7'] ?? ''),
            'last_login_at' => (string) ($u['last_login_at'] ?? ''),
            'websites' => array_map(static fn ($w): array => ['id' => (int) $w['id'], 'domain' => $w['domain'], 'https' => !empty($w['https']), 'enabled' => !empty($w['enabled'])], $sites),
            'mail_domains' => array_map(static fn ($m): array => ['id' => (int) $m['id'], 'domain' => $m['domain']], $mail),
            'databases' => array_map(static fn ($d): array => ['name' => $d['name']], $dbs),
            'meters' => array_merge($disk, [$meter('Websites', count($sites), (int) ($lim['max_websites'] ?? 0)), $meter('Databases', count($dbs), (int) ($lim['max_databases'] ?? 0)), $meter('Email accounts', $boxes, (int) ($lim['max_email_accounts'] ?? 0))]),
            'backups' => $backups,
        ];
    } catch (Throwable $e) {
        $vars['nimvor']['error'] = $e instanceof NimVorApiException ? $e->friendly() : 'The hosting panel could not be reached right now.';
        _nimvor_log($params, 'ClientArea', $e->getMessage());
    }
    return ['templatefile' => 'templates/overview', 'vars' => $vars];
}

/** The functions the client area may call (modop=custom&a=…). */
function nimvor_ClientAreaAllowedFunctions()
{
    return ['CreateEmailAccount', 'CreateDatabase', 'AddSubdomain', 'IssueSsl', 'StartBackup', 'CreateFtpAccount'];
}

function _nimvor_json(bool $ok, string $message): array
{
    return ['jsonResponse' => $ok ? ['success' => true, 'message' => $message] : ['success' => false, 'errorMsg' => $message]];
}

/** The token reaches every account of the server: a website must belong to THIS service's account before anything is done to it. */
function _nimvor_owned(array $params, NimVorApi $api): array
{
    $u = $api->requireUser((string) $params['username']);
    if (!empty($u['suspended'])) {
        throw new NimVorApiException('The account is suspended.');
    }
    return [$u, $api->ownedWebsite((int) $u['id'], (int) _nimvor_req($params, 'website_id'))];
}

function nimvor_CreateEmailAccount(array $params)
{
    try {
        $api = _nimvor_api($params);
        $u = $api->requireUser((string) $params['username']);
        if (!empty($u['suspended'])) {
            return _nimvor_json(false, 'The account is suspended.');
        }
        $domainId = (int) _nimvor_req($params, 'mail_domain_id');
        $mine = array_filter($api->mailDomains(), static fn ($m): bool => (int) $m['owner_id'] === (int) $u['id'] && (int) $m['id'] === $domainId);
        if ($mine === []) {
            return _nimvor_json(false, 'That email domain does not belong to this hosting account.');
        }
        $local = strtolower(trim(_nimvor_req($params, 'email_prefix')));
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $local) !== 1) {
            return _nimvor_json(false, 'The name before @ may have letters, digits, dots, dashes and underscores.');
        }
        $body = ['local' => $local, 'quota_mb' => max(10, min(10240, (int) (_nimvor_req($params, 'email_quota') ?: 500)))];
        $pw = _nimvor_req($params, 'email_pw');
        $pw !== '' ? $body['password'] = $pw : $body['generate_password'] = true;
        $r = (array) $api->request('POST', '/mail/domains/' . $domainId . '/mailboxes', $body);
        return _nimvor_json(true, 'Mailbox ' . ($r['mailbox']['address'] ?? $local) . ' created.' . (isset($r['password']) ? ' Password: ' . $r['password'] : ''));
    } catch (Throwable $e) {
        return _nimvor_json(false, _nimvor_fail($params, 'CreateEmailAccount', $e));
    }
}

function nimvor_CreateDatabase(array $params)
{
    try {
        $api = _nimvor_api($params);
        [, $site] = _nimvor_owned($params, $api);
        $name = strtolower(trim(_nimvor_req($params, 'db_name')));
        if (preg_match('/^[a-z][a-z0-9_]{1,30}$/', $name) !== 1) {
            return _nimvor_json(false, 'The database name may have letters, digits and underscores, and must start with a letter.');
        }
        $r = (array) $api->request('POST', '/databases', ['name' => $name, 'website_id' => (int) $site['id'], 'create_user' => true]);
        return _nimvor_json(true, 'Database created. User: ' . ($r['user'] ?? '') . (isset($r['password']) ? '  Password: ' . $r['password'] : ''));
    } catch (Throwable $e) {
        return _nimvor_json(false, _nimvor_fail($params, 'CreateDatabase', $e));
    }
}

function nimvor_AddSubdomain(array $params)
{
    try {
        $api = _nimvor_api($params);
        [, $site] = _nimvor_owned($params, $api);
        $sub = strtolower(trim(_nimvor_req($params, 'subdomain')));
        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $sub) !== 1) {
            return _nimvor_json(false, 'A subdomain has letters, digits and dashes only.');
        }
        $r = (array) $api->request('POST', '/websites/' . (int) $site['id'] . '/subdomains', ['subdomain' => $sub, 'dns' => true]);
        return _nimvor_json(true, ($r['domain'] ?? $sub) . ' created.');
    } catch (Throwable $e) {
        return _nimvor_json(false, _nimvor_fail($params, 'AddSubdomain', $e));
    }
}

function nimvor_IssueSsl(array $params)
{
    try {
        $api = _nimvor_api($params);
        [$u, $site] = _nimvor_owned($params, $api);
        $api->request('POST', '/websites/' . (int) $site['id'] . '/ssl', ['email' => $u['email'], 'include_aliases' => true]);
        return _nimvor_json(true, 'HTTPS is on for ' . $site['domain'] . '.');
    } catch (Throwable $e) {
        return _nimvor_json(false, _nimvor_fail($params, 'IssueSsl', $e));
    }
}

function nimvor_StartBackup(array $params)
{
    try {
        $api = _nimvor_api($params);
        [, $site] = _nimvor_owned($params, $api);
        $api->request('POST', '/websites/' . (int) $site['id'] . '/backups', ['files' => true, 'databases' => true, 'label' => 'from the client area']);
        return _nimvor_json(true, 'Backup of ' . $site['domain'] . ' started (it runs in the background).');
    } catch (Throwable $e) {
        return _nimvor_json(false, _nimvor_fail($params, 'StartBackup', $e));
    }
}

function nimvor_CreateFtpAccount(array $params)
{
    try {
        $api = _nimvor_api($params);
        [, $site] = _nimvor_owned($params, $api);
        $name = strtolower(trim(_nimvor_req($params, 'ftp_name')));
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,30}$/', $name) !== 1) {
            return _nimvor_json(false, 'The FTP name may have letters, digits, dots, dashes and underscores.');
        }
        $r = (array) $api->request('POST', '/websites/' . (int) $site['id'] . '/ftp', ['name' => $name, 'generate' => true]);
        return _nimvor_json(true, 'FTP account ' . ($r['login'] ?? $name) . ' created.' . (isset($r['password']) ? ' Password: ' . $r['password'] : ''));
    } catch (Throwable $e) {
        return _nimvor_json(false, _nimvor_fail($params, 'CreateFtpAccount', $e));
    }
}

// ---- the administrator's page -----------------------------------------------------------------------------------------

/** On the service's admin page: what the panel says about this account. */
function nimvor_AdminServicesTabFields(array $params)
{
    $h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    try {
        $api = _nimvor_api($params);
        $u = $api->findUser((string) $params['username']);
        if ($u === null) {
            return ['NimVor account' => '<span class="label label-danger">not found</span> There is no account named <code>' . $h($params['username'] ?? '') . '</code> on this panel.'];
        }
        $sites = $api->websitesOf((int) $u['id']);
        return [
            'NimVor account' => $h($u['username']) . ' · ' . $h($u['email']) . (!empty($u['suspended']) ? ' · <span class="label label-warning">suspended</span>' : ' · <span class="label label-success">active</span>'),
            'NimVor plan' => $h($u['plan_name'] ?? 'none'),
            'NimVor websites' => $sites === [] ? 'none' : implode(', ', array_map(static fn ($w): string => $h($w['domain']) . (empty($w['https']) ? '' : ' (HTTPS)'), $sites)),
            'NimVor last sign-in' => $h($u['last_login_at'] ?? 'never'),
        ];
    } catch (Throwable $e) {
        return ['NimVor account' => '<span class="label label-danger">' . $h(_nimvor_fail($params, 'AdminServicesTabFields', $e)) . '</span>'];
    }
}

function nimvor_AdminCustomButtonArray()
{
    return ['Update plan limits' => 'syncLimits', 'Re-apply website settings' => 'reapplySites'];
}

function nimvor_syncLimits(array $params)
{
    $r = nimvor_UsageUpdate($params);
    return strpos($r, 'account(s) updated') !== false ? 'success' : $r;
}

/** Writes every website of the account's configuration again (after a server move, a web server switch or a manual change). */
function nimvor_reapplySites(array $params)
{
    try {
        $api = _nimvor_api($params);
        $u = $api->requireUser((string) $params['username']);
        foreach ($api->websitesOf((int) $u['id']) as $w) {
            $api->request('POST', '/websites/' . (int) $w['id'] . '/reapply', []);
        }
        return 'success';
    } catch (Throwable $e) {
        return _nimvor_fail($params, 'reapplySites', $e);
    }
}
