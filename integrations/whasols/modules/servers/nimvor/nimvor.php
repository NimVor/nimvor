<?php

/**
 * NimVor server module for the billing platform: provisions hosting on a NimVor panel through its REST API (/api/v1).
 *
 * Server record: address and port of the panel (default 8443), "https://", and in "access hash" an API token of an administrator (or of a
 * reseller, to sell only that reseller's plans). Create it under Profile → API tokens with the groups "Hosting" and "Administration" (README).
 *
 * The module never runs a command on the server and never stores a customer's password: it sends it once, to the panel.
 */

require_once __DIR__ . '/nimvor_api.php';

function nimvor_config()
{
    return [
        'name' => 'NimVor',
        'description' => 'NimVor hosting control panel (REST API)',
        'version' => '1.1',
        'author' => 'contributed by Hostarina',
        'author_url' => '',
        'RequiresServer' => true,
        'DefaultNonSSLPort' => '',
        'DefaultSSLPort' => '8443',
        'WebmailSSLPort' => '',
        'WebmailNonSSLPort' => '',
        'ServiceSingleSignOnLabel' => 'Open the NimVor panel',
        'AdminSingleSignOnLabel' => 'Open the NimVor panel',
        'PackagesLoader' => 'PackagesLoader',
        'configs' => [
            'VerifyTls' => ['Name' => 'Verify the panel certificate', 'Type' => 'yesno', 'Default' => 'on', 'Description' => 'Leave on. Turn off only for a panel with a self-signed certificate you cannot pin.'],
            'TlsPin' => ['Name' => 'Certificate pin (optional)', 'Type' => 'text', 'Size' => '60', 'Description' => 'sha256//base64 of the panel certificate\'s public key. With a pin, a self-signed certificate is safe.'],
            'NimVorServerId' => ['Name' => 'NimVor server id (optional)', 'Type' => 'text', 'Size' => '5', 'Description' => 'Only when the panel manages several servers: which one hosts these accounts.'],
            'PanelUrl' => ['Name' => 'Panel address for customers (optional)', 'Type' => 'text', 'Size' => '60', 'Description' => 'What customers open to sign in, e.g. https://panel.example.com:8443. Default: the server\'s own address.'],
            'WebmailUrl' => ['Name' => 'Webmail address (optional)', 'Type' => 'text', 'Size' => '60', 'Description' => 'Shown as a button in the client area.'],
            'PhpVersion' => ['Name' => 'PHP version', 'Type' => 'text', 'Size' => '8', 'Description' => 'For the first website, e.g. 8.3. Empty: the server\'s default.'],
            'MailDns' => ['Name' => 'Publish SPF, DKIM and DMARC', 'Type' => 'yesno', 'Default' => 'on', 'Description' => 'In the website\'s DNS zone, when NimVor hosts the DNS.'],
            'SpamFilter' => ['Name' => 'Filter mail for spam', 'Type' => 'yesno', 'Default' => 'on'],
            'BackupBeforeTerminate' => ['Name' => 'Back up before terminating', 'Type' => 'yesno', 'Default' => 'on', 'Description' => 'Terminating deletes everything. With this on, every website is backed up first and the termination stops if a backup fails.'],
            'comments' => ['Name' => 'Notes', 'Type' => 'textarea', 'Rows' => '3', 'Cols' => '50', 'Description' => 'Description goes here', 'Default' => 'Enter notes here'],
        ],
    ];
}

// ---- plumbing ---------------------------------------------------------------------------------------------------------

/** One module option: the product's or server's setting, then the default. */
function _nimvor_opt(array $arg, string $key, $default = '')
{
    foreach ([$arg['configs'] ?? null, $arg['config'] ?? null, $arg['server']['configs'] ?? null, $arg['product']['configs'] ?? null] as $src) {
        if (is_array($src) && array_key_exists($key, $src) && $src[$key] !== '' && $src[$key] !== null) {
            return $src[$key];
        }
    }
    return $default;
}

function _nimvor_yes(array $arg, string $key, bool $default): bool
{
    $v = _nimvor_opt($arg, $key, $default ? 'on' : 'off');
    return in_array(strtolower((string) $v), ['on', 'yes', '1', 'true'], true);
}

function _nimvor_api(array $arg): NimVorApi
{
    return NimVorApi::fromServer((array) ($arg['server'] ?? []), [
        'verify_tls' => _nimvor_yes($arg, 'VerifyTls', true),
        'pin' => (string) _nimvor_opt($arg, 'TlsPin', ''),
        'server_id' => (int) _nimvor_opt($arg, 'NimVorServerId', 0),
        'transport' => $arg['_transport'] ?? null,
    ]);
}

/** The call's parameters with every secret removed, for the platform's module log. */
function _nimvor_redacted(array $arg): array
{
    foreach (['server' => ['accesshash', 'password'], 'product' => ['password'], 'custom' => ['email_pw', 'password', 'db_password', 'ftp_password']] as $block => $keys) {
        foreach ($keys as $k) {
            if (isset($arg[$block][$k])) {
                $arg[$block][$k] = '***';
            }
        }
    }
    unset($arg['_transport']);
    return $arg;
}

function _nimvor_log(array $arg, string $function, string $message, string $trace = ''): void
{
    if (function_exists('logModule')) {
        logModule('nimvor', $function, _nimvor_redacted($arg), $message, $trace);
    }
}

function _nimvor_error(array $arg, string $function, Throwable $e): array
{
    $msg = $e instanceof NimVorApiException ? $e->friendly() : $e->getMessage();
    _nimvor_log($arg, $function, $msg, $e instanceof NimVorApiException ? 'HTTP ' . $e->httpStatus . ' ' . $e->errorCode : '');
    return ['status' => 'error', 'message' => $msg];
}

/** A NimVor login name from what the platform has: lowercase letters, digits, "-" and "_", starting with a letter, 3 to 31 characters. */
function _nimvor_username(string $wanted, string $domain): string
{
    $u = strtolower(preg_replace('/[^a-z0-9_-]/i', '', $wanted) ?? '');
    if ($u === '') {
        $u = strtolower(preg_replace('/[^a-z0-9]/i', '', explode('.', $domain)[0]) ?? '');
    }
    $u = ltrim($u, '0123456789_-');
    if ($u === '' ) {
        $u = 'site';
    }
    $u = substr($u, 0, 31);
    return strlen($u) < 3 ? str_pad($u, 3, 'x') : $u;
}

function _nimvor_domain_ok(string $d): bool
{
    return preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $d) === 1;
}

function _nimvor_panel_url(array $arg, NimVorApi $api): string
{
    $u = trim((string) _nimvor_opt($arg, 'PanelUrl', ''));
    return preg_match('#^https?://[^\s]+$#i', $u) === 1 ? rtrim($u, '/') : $api->baseUrl();
}

// ---- server -----------------------------------------------------------------------------------------------------------

/** The plans of the panel (the ones this token may assign), for the product's package list. */
function nimvor_PackagesLoader($arg)
{
    try {
        $list = [];
        foreach (_nimvor_api($arg)->plans() as $p) {
            $list[(string) $p['id']] = $p['name'] . ($p['description'] !== '' ? ' (' . $p['description'] . ')' : '');
        }
        return $list;
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_TestConnection($arg)
{
    try {
        $api = _nimvor_api($arg);
        $me = $api->me();
        if (!in_array((string) ($me['role'] ?? ''), ['admin', 'reseller'], true)) {
            return ['status' => 'error', 'message' => 'This token belongs to a ' . ($me['role'] ?? 'user') . '. The API is for administrators and resellers: create the token as one.'];
        }
        if (($me['token']['ability'] ?? 'write') === 'read') {
            return ['status' => 'error', 'message' => 'This token is read-only. Create one that may make changes.'];
        }
        $srv = $api->server();
        $plans = count($api->plans());
        $info = $srv['info'] ?? [];
        return ['status' => 'success', 'message' => 'Connected as ' . ($me['username'] ?? '?') . ' (' . ($me['role'] ?? '?') . '); NimVor agent ' . ($info['agent_version'] ?? '?') . ' on ' . ($info['os']['name'] ?? '?') . ' ' . ($info['os']['version'] ?? '') . '; ' . $plans . ' plan(s) can be sold.'];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

// ---- the account's life -----------------------------------------------------------------------------------------------

function nimvor_CreateAccount($arg)
{
    try {
        $api = _nimvor_api($arg);
        $product = (array) ($arg['product'] ?? []);
        $client = (array) ($arg['client'] ?? []);
        $domain = strtolower(trim((string) ($product['domain'] ?? '')));
        if ($domain !== '' && !_nimvor_domain_ok($domain)) {
            return ['status' => 'error', 'message' => '"' . $domain . '" is not a valid domain name.'];
        }
        $email = trim((string) ($client['email'] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['status' => 'error', 'message' => 'The customer has no valid email address.'];
        }
        $username = _nimvor_username((string) ($product['username'] ?? ''), $domain);

        // Safe to repeat: an account that already exists for the same customer is reused, one that belongs to someone else is refused.
        $existing = $api->findUser($username);
        if ($existing !== null) {
            if (strcasecmp((string) $existing['email'], $email) !== 0) {
                return ['status' => 'error', 'message' => 'The username "' . $username . '" is already used by another customer. Choose another username for this service.'];
            }
            return ['status' => 'success', 'message' => 'The account "' . $username . '" already exists on the server; it was kept.', 'username' => $username, 'remote_id' => (int) $existing['id']];
        }

        $package = trim((string) ($product['package'] ?? ''));
        $plan = $package === '' ? null : $api->plan($package);
        if ($package !== '' && $plan === null) {
            return ['status' => 'error', 'message' => 'The plan "' . $package . '" does not exist on this panel (or the token may not assign it). Reload the package list of the product.'];
        }

        $name = trim((string) ($client['firstname'] ?? '') . ' ' . (string) ($client['lastname'] ?? ''));
        $fields = ['username' => $username, 'email' => $email, 'display_name' => $name !== '' ? $name : ($client['company'] ?? $username)];
        $password = (string) ($product['password'] ?? '');
        if ($password !== '') {
            $fields['password'] = $password;
        } else {
            $fields['generate_password'] = true;
        }
        if ($domain !== '') {
            $fields['domain'] = $domain;
            $fields['www'] = true;
            $php = trim((string) _nimvor_opt($arg, 'PhpVersion', ''));
            if ($php !== '') {
                $fields['php_version'] = $php;
            }
            if (_nimvor_yes($arg, 'MailDns', true)) {
                $fields += ['dns_spf' => true, 'dns_dkim' => true, 'dns_dmarc' => true];
            }
        }
        if (_nimvor_yes($arg, 'SpamFilter', true)) {
            $fields += ['spam_filter' => true, 'spam_box' => true];
        }
        if ($plan !== null) {
            $fields['plan_id'] = (int) $plan['id'];
        }
        $res = $api->createAccount($fields);
        $out = ['status' => 'success', 'message' => 'Account "' . $username . '" created' . ($domain !== '' ? ' with the website ' . $domain : '') . '.', 'username' => $username, 'remote_id' => (int) ($res['user']['id'] ?? 0), 'website_id' => (int) ($res['website_id'] ?? 0)];
        if (isset($res['password'])) {
            $out['password'] = (string) $res['password'];
        }
        return $out;
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_SuspendAccount($arg)
{
    try {
        $api = _nimvor_api($arg);
        $u = $api->requireUser((string) $arg['product']['username']);
        if (!empty($u['suspended'])) {
            return ['status' => 'success', 'message' => 'The account was already suspended.'];
        }
        $r = $api->suspend((int) $u['id'], (string) ($arg['reason'] ?? 'Suspended by the billing system'));
        $w = (array) ($r['warnings'] ?? []);
        return ['status' => 'success', 'message' => 'Account suspended.' . ($w ? ' Some parts need another attempt: ' . implode('; ', array_map('strval', $w)) : '')];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_UnsuspendAccount($arg)
{
    try {
        $api = _nimvor_api($arg);
        $u = $api->requireUser((string) $arg['product']['username']);
        $r = $api->unsuspend((int) $u['id']);
        $w = (array) ($r['warnings'] ?? []);
        return ['status' => 'success', 'message' => 'Account resumed.' . ($w ? ' Some parts need another attempt: ' . implode('; ', array_map('strval', $w)) : '')];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

/** Deletes everything of the account. With "Back up before terminating" on, every website is backed up first and a failed backup stops it. */
function nimvor_TerminateAccount($arg)
{
    try {
        $api = _nimvor_api($arg);
        $u = $api->findUser((string) $arg['product']['username']);
        if ($u === null) {
            return ['status' => 'success', 'message' => 'The account was already gone.'];
        }
        $backups = 0;
        if (_nimvor_yes($arg, 'BackupBeforeTerminate', true)) {
            foreach ($api->websitesOf((int) $u['id']) as $w) {
                $job = (array) $api->request('POST', '/websites/' . (int) $w['id'] . '/backups', ['files' => true, 'databases' => true, 'label' => 'before termination']);
                if (!$api->waitForJob((string) ($job['job_id'] ?? ''), 300)) {
                    return ['status' => 'error', 'message' => 'The backup of ' . $w['domain'] . ' did not finish, so nothing was deleted. Check it in the panel, then terminate again.'];
                }
                $backups++;
            }
        }
        $r = $api->terminate((int) $u['id']);
        return ['status' => 'success', 'message' => (string) ($r['message'] ?? 'Account terminated.') . ($backups ? ' ' . $backups . ' backup(s) were made first.' : '')];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_Renew($arg)
{
    return ['status' => 'success', 'message' => ''];
}

function nimvor_ChangePassword($arg)
{
    try {
        $api = _nimvor_api($arg);
        $password = (string) ($arg['product']['password'] ?? '');
        if ($password === '') {
            return ['status' => 'error', 'message' => 'No password was given.'];
        }
        $u = $api->requireUser((string) $arg['product']['username']);
        $api->setPassword((int) $u['id'], $password);
        return ['status' => 'success', 'message' => 'Password changed. The customer is signed out of other sessions.'];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_ChangePackage($arg)
{
    try {
        $api = _nimvor_api($arg);
        $plan = $api->plan((string) ($arg['product']['package'] ?? ''));
        if ($plan === null) {
            return ['status' => 'error', 'message' => 'The plan "' . ($arg['product']['package'] ?? '') . '" does not exist on this panel.'];
        }
        $u = $api->requireUser((string) $arg['product']['username']);
        $r = $api->setPlan((int) $u['id'], (int) $plan['id']);
        $w = (array) ($r['warnings'] ?? []);
        return ['status' => 'success', 'message' => 'Plan changed to ' . $plan['name'] . '.' . ($w ? ' ' . implode('; ', array_map('strval', $w)) : '')];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

// ---- signing in -------------------------------------------------------------------------------------------------------

/** The panel page that matches the platform's "app" names (the cPanel ones the client area used to pass); anything else opens the dashboard. */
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
 * Single sign-on: asks the panel for a one-time address (valid once, for a minute) that signs the customer in as their account, and returns it.
 * A panel that does not have the endpoint yet (older than 2.48.0) gets the plain sign-in page instead, where the customer uses the service's
 * username and password.
 */
function nimvor_ServiceSingleSignOn($arg)
{
    try {
        $api = _nimvor_api($arg);
        $user = (string) ($arg['product']['username'] ?? '');
        if ($user === '') {
            return ['status' => 'success', 'message' => 'Sign in with your username.', 'url' => _nimvor_panel_url($arg, $api)];
        }
        $u = $api->requireUser($user);
        try {
            $link = $api->loginLink((int) $u['id'], _nimvor_page((string) ($arg['app'] ?? '')));
        } catch (NimVorApiException $e) {
            if (in_array($e->httpStatus, [404, 405], true)) {
                return ['status' => 'success', 'message' => 'Sign in with the username of your service.', 'url' => _nimvor_panel_url($arg, $api)];
            }
            throw $e;
        }
        // The panel builds the address from its own "panel address" setting; a customer-facing address set here replaces only the start of it.
        $url = (string) $link['url'];
        $public = trim((string) _nimvor_opt($arg, 'PanelUrl', ''));
        if (preg_match('#^https?://[^\s]+$#i', $public) === 1 && ($pos = strpos($url, '/sso/')) !== false) {
            $url = rtrim($public, '/') . substr($url, $pos);
        }
        return ['status' => 'success', 'message' => 'Login session created.', 'url' => $url];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_AdminSingleSignOn($arg)
{
    return nimvor_ServiceSingleSignOn($arg);
}

// ---- usage ------------------------------------------------------------------------------------------------------------

/** The panel's usage for every account, or null when the panel is older than 2.49.0 and has no such answer. */
function _nimvor_usage_rows(NimVorApi $api): ?array
{
    try {
        return $api->accountUsage();
    } catch (NimVorApiException $e) {
        if (in_array($e->httpStatus, [404, 405], true)) {
            return null;
        }
        throw $e;
    }
}

/**
 * What each account uses against its plan: disk space and this month's bandwidth (MB), websites, databases, email accounts, with the
 * plan's limits. From NimVor 2.49.0 the panel reports all of it itself; an older panel gives only the counts and limits, which the
 * module works out from the lists, and the disk and bandwidth columns stay as they are.
 */
function nimvor_UsageUpdate($arg)
{
    $server = (array) ($arg['server'] ?? []);
    try {
        $api = _nimvor_api($arg);
        $count = 0;
        $rows = _nimvor_usage_rows($api);
        if ($rows !== null) {
            foreach ($rows as $r) {
                $u = (array) $r['usage'];
                $v = static fn (string $k, string $f): int => (int) ($u[$k][$f] ?? 0);
                $row = [
                    'disk_usage' => $v('disk', 'used'), 'disk_limit' => $v('disk', 'limit'),
                    'bandwidth_usage' => $v('bandwidth', 'used'), 'bandwidth_limit' => $v('bandwidth', 'limit'),
                    'domains_usage' => $v('websites', 'used'), 'domains_limit' => $v('websites', 'limit'),
                    'databases_usage' => $v('databases', 'used'), 'databases_limit' => $v('databases', 'limit'),
                    'email_accounts_usage' => $v('email_accounts', 'used'), 'email_accounts_limit' => $v('email_accounts', 'limit'),
                    'sub_domains_usage' => $v('subdomains', 'used'), 'sub_domains_limit' => $v('subdomains', 'limit'),
                    'parked_domains_usage' => $v('parked_domains', 'used'), 'parked_domains_limit' => $v('parked_domains', 'limit'),
                    'last_update' => date('Y-m-d H:i:s'),
                ];
                if (function_exists('update_query') && update_query('hosting', $row, ['server_id' => $server['id'] ?? 0, 'user_name' => $r['username']])) {
                    $count++;
                }
            }
        } else {
            $count = _nimvor_usage_from_lists($api, $server);
        }
        if (function_exists('update_query') && (int) ($server['id'] ?? 0) > 0) {
            update_query('hosting_servers', ['remote_acct_usage' => $count, 'up_status' => 'Up', 'last_check_date' => date('Y-m-d H:i:s')], ['id' => $server['id']]);
        }
        return ['status' => 'success', 'message' => $count . ' account(s) updated.'];
    } catch (Throwable $e) {
        if (function_exists('update_query') && (int) ($server['id'] ?? 0) > 0) {
            update_query('hosting_servers', ['up_status' => 'Down', 'last_check_date' => date('Y-m-d H:i:s')], ['id' => $server['id']]);
        }
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

/** The older way (a panel before 2.49.0): counts and limits from the lists; no disk or bandwidth figure. */
function _nimvor_usage_from_lists(NimVorApi $api, array $server): int
{
    $plans = [];
    foreach ($api->plans() as $p) {
        $plans[(int) $p['id']] = (array) ($p['limits'] ?? []);
    }
    $siteOwner = [];
    $perOwner = [];
    foreach ($api->websites() as $w) {
        $siteOwner[(int) $w['id']] = (int) ($w['owner_id'] ?? 0);
        $perOwner[(int) ($w['owner_id'] ?? 0)]['websites'] = ($perOwner[(int) ($w['owner_id'] ?? 0)]['websites'] ?? 0) + 1;
    }
    foreach ($api->databases() as $d) {
        $o = $siteOwner[(int) ($d['website_id'] ?? 0)] ?? 0;
        $perOwner[$o]['databases'] = ($perOwner[$o]['databases'] ?? 0) + 1;
    }
    foreach ($api->mailDomains() as $m) {
        $o = (int) ($m['owner_id'] ?? 0);
        $perOwner[$o]['mailboxes'] = ($perOwner[$o]['mailboxes'] ?? 0) + (int) ($m['mailboxes'] ?? 0);
    }
    $count = 0;
    foreach ($api->request('GET', '/users') as $u) {
        if (($u['role']['name'] ?? '') === 'admin') {
            continue; // administrators are not hosting accounts
        }
        $lim = $plans[(int) ($u['plan_id'] ?? 0)] ?? [];
        $use = $perOwner[(int) $u['id']] ?? [];
        $row = [
            'disk_limit' => (int) ($lim['disk_quota_mb'] ?? 0),
            'domains_limit' => (int) ($lim['max_websites'] ?? 0),
            'databases_limit' => (int) ($lim['max_databases'] ?? 0),
            'email_accounts_limit' => (int) ($lim['max_email_accounts'] ?? 0),
            'sub_domains_limit' => (int) ($lim['max_subdomains'] ?? 0),
            'parked_domains_limit' => (int) ($lim['max_parked_domains'] ?? 0),
            'domains_usage' => (int) ($use['websites'] ?? 0),
            'databases_usage' => (int) ($use['databases'] ?? 0),
            'email_accounts_usage' => (int) ($use['mailboxes'] ?? 0),
            'last_update' => date('Y-m-d H:i:s'),
        ];
        if (function_exists('update_query') && update_query('hosting', $row, ['server_id' => $server['id'] ?? 0, 'user_name' => $u['username']])) {
            $count++;
        }
    }
    return $count;
}

// ---- the client area --------------------------------------------------------------------------------------------------

/** Everything the page shows, read live from the panel. A panel that is down gives a notice instead of an error page. */
function nimvor_ClientArea($arg)
{
    $vars = ['nimvor' => ['ok' => false, 'error' => '']];
    try {
        $api = _nimvor_api($arg);
        $u = $api->requireUser((string) $arg['product']['username']);
        $plan = null;
        foreach ($api->plans() as $p) {
            if ((int) $p['id'] === (int) ($u['plan_id'] ?? 0)) {
                $plan = $p;
            }
        }
        $sites = $api->websitesOf((int) $u['id']);
        $siteIds = array_map(static fn ($w): int => (int) $w['id'], $sites);
        $dbs = array_values(array_filter($api->databases(), static fn ($d): bool => in_array((int) ($d['website_id'] ?? 0), $siteIds, true)));
        $mail = array_values(array_filter($api->mailDomains(), static fn ($m): bool => (int) ($m['owner_id'] ?? 0) === (int) $u['id']));
        $mailboxes = array_sum(array_map(static fn ($m): int => (int) ($m['mailboxes'] ?? 0), $mail));
        $lim = (array) ($plan['limits'] ?? []);
        $meter = static fn (string $label, int $used, int $limit): array => ['label' => $label, 'used' => $used, 'limit' => $limit, 'percent' => $limit > 0 ? min(100, (int) round($used * 100 / $limit)) : 0, 'unlimited' => $limit <= 0];
        $backups = [];
        foreach (array_slice($sites, 0, 5) as $w) {
            foreach (array_slice($api->backups((int) $w['id']), 0, 3) as $b) {
                $backups[] = ['domain' => $w['domain'], 'label' => (string) ($b['label'] ?? ''), 'status' => (string) $b['status'], 'size' => (int) ($b['size'] ?? 0), 'created_at' => (string) $b['created_at']];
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
            'ok' => true,
            'error' => '',
            'username' => $u['username'],
            'suspended' => !empty($u['suspended']),
            'suspend_reason' => (string) ($u['suspend_reason'] ?? ''),
            'plan' => (string) ($plan['name'] ?? $u['plan_name'] ?? ''),
            'panel_url' => _nimvor_panel_url($arg, $api),
            'webmail_url' => (string) _nimvor_opt($arg, 'WebmailUrl', ''),
            'last_login_at' => (string) ($u['last_login_at'] ?? ''),
            'websites' => array_map(static fn ($w): array => ['id' => (int) $w['id'], 'domain' => $w['domain'], 'https' => !empty($w['https']), 'enabled' => !empty($w['enabled']), 'php_version' => (string) ($w['php_version'] ?? ''), 'kind' => (string) ($w['kind'] ?? '')], $sites),
            'mail_domains' => array_map(static fn ($m): array => ['id' => (int) $m['id'], 'domain' => $m['domain'], 'mailboxes' => (int) ($m['mailboxes'] ?? 0)], $mail),
            'databases' => array_map(static fn ($d): array => ['name' => $d['name']], $dbs),
            'meters' => array_merge($disk, [
                $meter('Websites', count($sites), (int) ($lim['max_websites'] ?? 0)),
                $meter('Databases', count($dbs), (int) ($lim['max_databases'] ?? 0)),
                $meter('Email accounts', $mailboxes, (int) ($lim['max_email_accounts'] ?? 0)),
            ]),
            'backups' => $backups,
        ];
    } catch (Throwable $e) {
        $vars['nimvor']['error'] = $e instanceof NimVorApiException ? $e->friendly() : 'The hosting panel could not be reached right now.';
        _nimvor_log($arg, __FUNCTION__, $e->getMessage());
    }
    return ['templatefile' => 'overview.tpl', 'templatepath' => 'modules/servers/nimvor/templates/', 'vars' => $vars];
}

/**
 * The actions the client area offers, each one a function the platform calls with the form's fields in $arg['custom'].
 * The token can reach every account of the server, so each one first checks that the website or domain belongs to THIS service's account.
 */
function nimvor_ClientAreaCustomButtonArray()
{
    return [];
}

function _nimvor_owned(array $arg, NimVorApi $api, string $field = 'website_id'): array
{
    $u = $api->requireUser((string) $arg['product']['username']);
    if (!empty($u['suspended'])) {
        throw new NimVorApiException('The account is suspended.');
    }
    $site = $api->ownedWebsite((int) $u['id'], (int) ($arg['custom'][$field] ?? 0));
    return [$u, $site];
}

function nimvor_createEmailAcct($arg)
{
    try {
        $api = _nimvor_api($arg);
        $u = $api->requireUser((string) $arg['product']['username']);
        if (!empty($u['suspended'])) {
            return ['status' => 'error', 'message' => 'The account is suspended.'];
        }
        $custom = (array) ($arg['custom'] ?? []);
        $domainId = (int) ($custom['mail_domain_id'] ?? 0);
        $mine = array_values(array_filter($api->mailDomains(), static fn ($m): bool => (int) $m['owner_id'] === (int) $u['id'] && (int) $m['id'] === $domainId));
        if ($mine === []) {
            return ['status' => 'error', 'message' => 'That email domain does not belong to this hosting account.'];
        }
        $local = strtolower(trim((string) ($custom['email_prefix'] ?? '')));
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $local) !== 1) {
            return ['status' => 'error', 'message' => 'The name before @ may have letters, digits, dots, dashes and underscores.'];
        }
        $body = ['local' => $local, 'quota_mb' => max(10, min(10240, (int) ($custom['email_quota'] ?? 500)))];
        $pw = (string) ($custom['email_pw'] ?? '');
        $pw !== '' ? $body['password'] = $pw : $body['generate_password'] = true;
        $r = (array) $api->request('POST', '/mail/domains/' . $domainId . '/mailboxes', $body);
        return ['status' => 'success', 'message' => 'Mailbox ' . ($r['mailbox']['address'] ?? $local) . ' created.' . (isset($r['password']) ? ' Password: ' . $r['password'] : '')];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_createDatabase($arg)
{
    try {
        $api = _nimvor_api($arg);
        [, $site] = _nimvor_owned($arg, $api);
        $name = strtolower(trim((string) ($arg['custom']['db_name'] ?? '')));
        if (preg_match('/^[a-z][a-z0-9_]{1,30}$/', $name) !== 1) {
            return ['status' => 'error', 'message' => 'The database name may have letters, digits and underscores, and must start with a letter.'];
        }
        $r = (array) $api->request('POST', '/databases', ['name' => $name, 'website_id' => (int) $site['id'], 'create_user' => true]);
        return ['status' => 'success', 'message' => 'Database created. User: ' . ($r['user'] ?? '') . (isset($r['password']) ? '  Password: ' . $r['password'] : '')];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_addSubdomain($arg)
{
    try {
        $api = _nimvor_api($arg);
        [, $site] = _nimvor_owned($arg, $api);
        $sub = strtolower(trim((string) ($arg['custom']['subdomain'] ?? '')));
        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $sub) !== 1) {
            return ['status' => 'error', 'message' => 'A subdomain has letters, digits and dashes only.'];
        }
        $r = (array) $api->request('POST', '/websites/' . (int) $site['id'] . '/subdomains', ['subdomain' => $sub, 'dns' => true]);
        return ['status' => 'success', 'message' => ($r['domain'] ?? $sub) . ' created.'];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_issueSsl($arg)
{
    try {
        $api = _nimvor_api($arg);
        [$u, $site] = _nimvor_owned($arg, $api);
        $api->request('POST', '/websites/' . (int) $site['id'] . '/ssl', ['email' => $u['email'], 'include_aliases' => true]);
        return ['status' => 'success', 'message' => 'HTTPS is on for ' . $site['domain'] . '.'];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_startBackup($arg)
{
    try {
        $api = _nimvor_api($arg);
        [, $site] = _nimvor_owned($arg, $api);
        $r = (array) $api->request('POST', '/websites/' . (int) $site['id'] . '/backups', ['files' => true, 'databases' => true, 'label' => 'from the client area']);
        return ['status' => 'success', 'message' => 'Backup of ' . $site['domain'] . ' started (it runs in the background).', 'job_id' => (string) ($r['job_id'] ?? '')];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

function nimvor_createFtp($arg)
{
    try {
        $api = _nimvor_api($arg);
        [, $site] = _nimvor_owned($arg, $api);
        $name = strtolower(trim((string) ($arg['custom']['ftp_name'] ?? '')));
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,30}$/', $name) !== 1) {
            return ['status' => 'error', 'message' => 'The FTP name may have letters, digits, dots, dashes and underscores.'];
        }
        $r = (array) $api->request('POST', '/websites/' . (int) $site['id'] . '/ftp', ['name' => $name, 'generate' => true]);
        return ['status' => 'success', 'message' => 'FTP account ' . ($r['login'] ?? $name) . ' created.' . (isset($r['password']) ? ' Password: ' . $r['password'] : '')];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}

// ---- the administrator's buttons --------------------------------------------------------------------------------------

function nimvor_AdminCustomButtonArray()
{
    return ['Update usage figures' => 'syncUsage', 'Re-apply website settings' => 'reapplySites'];
}

function nimvor_syncUsage($arg)
{
    return nimvor_UsageUpdate($arg);
}

/** Writes every website of the account's configuration again (after a server move, a web server switch or a manual change). */
function nimvor_reapplySites($arg)
{
    try {
        $api = _nimvor_api($arg);
        $u = $api->requireUser((string) $arg['product']['username']);
        $n = 0;
        foreach ($api->websitesOf((int) $u['id']) as $w) {
            $api->request('POST', '/websites/' . (int) $w['id'] . '/reapply', []);
            $n++;
        }
        return ['status' => 'success', 'message' => $n . ' website(s) written again.'];
    } catch (Throwable $e) {
        return _nimvor_error($arg, __FUNCTION__, $e);
    }
}
