<?php

/**
 * Tests of the NimVor WHMCS module against a stateful fake NimVor API (no network, no WHMCS needed):
 *   php integrations/whmcs/tests/run.php
 * Exits 1 on a failed expectation.
 */

declare(strict_types=1);

namespace WHMCS\Database {
    /** A stand-in for WHMCS's query builder: records the update and says one row changed. */
    final class Capsule
    {
        public static array $updates = [];
        private array $where = [];
        public static function table(string $t): self { $o = new self(); $o->where['_table'] = $t; return $o; }
        public function where(string $c, $v): self { $this->where[$c] = $v; return $this; }
        public function whereIn(string $c, array $v): self { $this->where[$c] = $v; return $this; }
        public function update(array $row): int { self::$updates[] = [$this->where, $row]; return 1; }
    }
}

namespace {
    define('NIMVOR_TEST', true);
    $logs = [];
    $locals = [];
    function logModuleCall($module, $action, $request, $response, $processed = '', $replace = []) { $GLOBALS['logs'][] = json_encode([$module, $action, $request, $response, $processed]); }
    function localAPI($cmd, $values) { $GLOBALS['locals'][] = [$cmd, $values]; return ['result' => 'success']; }

    require __DIR__ . '/../modules/servers/nimvor/nimvor.php';
    require __DIR__ . '/../../common/FakePanel.php';

    $fails = 0;
    $n = 0;
    function ok($cond, string $what): void { global $fails, $n; $n++; if (!$cond) { $fails++; fwrite(STDERR, "FAIL: $what\n"); } }
    function same($a, $b, string $what): void { ok($a === $b, $what . ' (got ' . json_encode($a) . ', wanted ' . json_encode($b) . ')'); }

    /** What WHMCS passes to a module function. */
    function params(FakePanel $p, array $extra = []): array
    {
        return array_replace_recursive([
            'serverid' => 4, 'serverhostname' => '', 'serverip' => '203.0.113.9', 'serverport' => '8443', 'serversecure' => true,
            'serveraccesshash' => $p->token, 'serverpassword' => '', 'serverusername' => '',
            'serviceid' => 77, 'pid' => 3, 'domain' => 'Bluebird-Cafe.example', 'username' => 'bluebird', 'password' => 'Str0ng-Pass-9',
            'clientsdetails' => ['email' => 'owner@example.com', 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'companyname' => ''],
            'configoption1' => 'Starter', 'configoption2' => 'on', 'configoption3' => 'on', 'configoption4' => '', 'configoption5' => 'on', 'configoption6' => '', 'configoption7' => '', 'configoption8' => '', 'configoption9' => '', 'configoption10' => '',
            '_transport' => $p,
        ], $extra);
    }

    // ---- the contract WHMCS reads ----
    $meta = nimvor_MetaData();
    same([$meta['DisplayName'], $meta['APIVersion'], $meta['DefaultSSLPort']], ['NimVor', '1.1', '8443'], 'metadata');
    ok(isset($meta['ServiceSingleSignOnLabel']) && isset($meta['AdminSingleSignOnLabel']), 'sign-on labels');
    $cfg = nimvor_ConfigOptions();
    same(count($cfg), 10, 'ten product options (configoption1..10)');
    same(array_keys($cfg)[0], 'NimVor plan', 'the first option is the plan');
    ok(function_exists($cfg['NimVor plan']['Loader']), 'the plan list loader exists');
    same(nimvor_ClientAreaAllowedFunctions(), ['CreateEmailAccount', 'CreateDatabase', 'AddSubdomain', 'IssueSsl', 'StartBackup', 'CreateFtpAccount'], 'client-area functions');
    foreach (nimvor_ClientAreaAllowedFunctions() as $f) { ok(function_exists('nimvor_' . $f), "nimvor_$f exists"); }

    // ---- connection ----
    $p = new FakePanel();
    $r = nimvor_TestConnection(params($p));
    same($r['success'], true, 'test connection');
    ok(str_contains($r['message'], 'admin') && str_contains($r['message'], '2 plan'), 'it names the user and plans');
    $p->role = 'customer'; $r = nimvor_TestConnection(params($p)); same([$r['success'], str_contains($r['error'], 'customer')], [false, true], 'a customer token is refused'); $p->role = 'admin';
    $p->ability = 'read'; ok(str_contains(nimvor_TestConnection(params($p))['error'], 'read-only'), 'a read-only token is refused'); $p->ability = 'write';
    $r = nimvor_TestConnection(params($p, ['serveraccesshash' => 'nimvor_wrongwrongwrongwrongwrong0000']));
    ok($r['success'] === false && str_contains($r['error'], 'bad token'), 'a wrong token gives the panel\'s message');
    $r = nimvor_TestConnection(params($p, ['serveraccesshash' => '', 'serverpassword' => $p->token]));
    same($r['success'], true, 'the token may also be in the password field');
    $dead = params($p); $dead['_transport'] = static fn () => ['status' => 0, 'headers' => [], 'body' => ''];
    ok(str_contains(nimvor_TestConnection($dead)['error'], 'could not be reached'), 'an unreachable panel is explained');
    $nohash = params($p, ['serveraccesshash' => '']);
    same(nimvor_TestConnection($nohash)['success'], false, 'no token at all is refused before any request');
    same(nimvor_ListPlans(params($p)), ['2' => 'Starter (5 websites)', '3' => 'Business'], 'plans for the product form');
    same(nimvor_ListPlans($dead), [], 'a panel that is down gives an empty list, not an error');
    $url = (new ReflectionFunction('_nimvor_api'))->invoke(params($p, ['serversecure' => false, 'serverport' => '80', 'serverhostname' => 'panel.example.com']));
    same($url->baseUrl(), 'http://panel.example.com', 'host name, port 80 and plain http');
    $url = (new ReflectionFunction('_nimvor_api'))->invoke(params($p));
    same($url->baseUrl(), 'https://203.0.113.9:8443', 'address and port, https');

    // ---- creating ----
    $p = new FakePanel();
    same(nimvor_CreateAccount(params($p)), 'success', 'create');
    $post = array_values(array_filter($p->calls, static fn ($c) => $c[1] === '/accounts'))[0][2];
    same([$post['username'], $post['domain'], $post['plan_id'], $post['password'], $post['dns_dkim'], $post['spam_filter'], $post['display_name']], ['bluebird', 'bluebird-cafe.example', 2, 'Str0ng-Pass-9', true, true, 'Ada Lovelace'], 'plan, domain, mail DNS, spam filter and the name are sent');
    $before = count($p->calls);
    same(nimvor_CreateAccount(params($p)), 'success', 'creating twice is safe');
    ok(!in_array('POST /accounts', array_slice($p->paths(), $before), true), 'no second account');
    $r = nimvor_CreateAccount(params($p, ['clientsdetails' => ['email' => 'someone@else.example']]));
    ok(str_contains($r, 'another customer'), 'a username used by someone else is refused');
    $np = new FakePanel(); $GLOBALS['locals'] = [];
    same(nimvor_CreateAccount(params($np, ['username' => 'Odd Name!!', 'domain' => 'shop.example'])), 'success', 'an odd username is made valid');
    same($GLOBALS['locals'][0], ['UpdateClientProduct', ['serviceid' => 77, 'serviceusername' => 'oddname']], 'WHMCS is told the username the account really got');
    $np = new FakePanel(); $GLOBALS['locals'] = [];
    nimvor_CreateAccount(params($np, ['password' => '']));
    $g = array_values(array_filter($GLOBALS['locals'], static fn ($l) => isset($l[1]['servicepassword'])));
    same($g[0][1]['servicepassword'] ?? null, 'Gen-Pass-123456', 'a generated password is handed back to WHMCS');
    ok(str_contains(nimvor_CreateAccount(params(new FakePanel(), ['domain' => 'not a domain'])), 'not a valid domain'), 'a bad domain is refused before the panel is asked');
    ok(str_contains(nimvor_CreateAccount(params(new FakePanel(), ['clientsdetails' => ['email' => 'nope']])), 'valid email'), 'a bad email is refused');
    $np = new FakePanel(); $r = nimvor_CreateAccount(params($np, ['configoption1' => 'Nonexistent']));
    ok(str_contains($r, 'does not exist') && !in_array('POST /accounts', $np->paths(), true), 'an unknown plan stops before anything is created');
    $np = new FakePanel(); nimvor_CreateAccount(params($np, ['configoption1' => '3']));
    same(array_values(array_filter($np->calls, static fn ($c) => $c[1] === '/accounts'))[0][2]['plan_id'], 3, 'the plan can be its id');
    ok(str_contains(nimvor_CreateAccount(params(new FakePanel(), ['password' => 'short'])), 'password: at least 8'), 'the password-policy answer reaches the administrator');

    // ---- the life of the account ----
    $p = new FakePanel(); nimvor_CreateAccount(params($p)); $uid = array_key_first($p->users);
    same(nimvor_SuspendAccount(params($p, ['suspendreason' => 'Overdue invoice'])), 'success', 'suspend');
    same([$p->users[$uid]['suspended'], $p->users[$uid]['suspend_reason']], [true, 'Overdue invoice'], 'the reason is kept');
    same(nimvor_SuspendAccount(params($p)), 'success', 'suspending twice is harmless');
    same(nimvor_UnsuspendAccount(params($p)), 'success', 'unsuspend'); same($p->users[$uid]['suspended'], false, 'resumed');
    same(nimvor_ChangePassword(params($p, ['password' => 'New-Pass-12345'])), 'success', 'change password');
    same(array_values(array_filter($p->calls, static fn ($c) => $c[0] === 'PATCH'))[0][2], ['password' => 'New-Pass-12345'], 'the password goes to the panel');
    same(nimvor_ChangePassword(params($p, ['password' => ''])), 'No password was given.', 'an empty password is refused');
    same(nimvor_ChangePackage(params($p, ['configoption1' => 'Business'])), 'success', 'change package'); same($p->users[$uid]['plan_id'], 3, 'plan changed');
    ok(str_contains(nimvor_ChangePackage(params($p, ['configoption1' => 'Nope'])), 'does not exist'), 'an unknown plan is refused');
    ok(str_contains(nimvor_SuspendAccount(params($p, ['username' => 'ghost'])), 'no NimVor account'), 'a missing account is an error, not a crash');
    same(nimvor_Renew(params($p)), 'success', 'renew');

    $t = new FakePanel(); nimvor_CreateAccount(params($t)); $t->calls = [];
    same(nimvor_TerminateAccount(params($t)), 'success', 'terminate');
    $paths = $t->paths();
    ok(array_search('POST /websites/100/backups', $paths, true) < array_search('POST /users/10/terminate', $paths, true), 'the backup is made before the termination');
    $t = new FakePanel(); nimvor_CreateAccount(params($t)); $t->backupFails = true; $t->calls = [];
    $r = nimvor_TerminateAccount(params($t));
    ok(str_contains($r, 'nothing was deleted') && !in_array('POST /users/10/terminate', $t->paths(), true) && isset($t->users[10]), 'a failed backup stops the termination');
    $t = new FakePanel(); nimvor_CreateAccount(params($t)); $t->calls = [];
    nimvor_TerminateAccount(params($t, ['configoption5' => '']));
    ok(!in_array('POST /websites/100/backups', $t->paths(), true), 'with the option off no backup is made');
    same(nimvor_TerminateAccount(params(new FakePanel())), 'success', 'terminating what is already gone succeeds');

    // ---- usage, import, counts ----
$u = new FakePanel(); nimvor_CreateAccount(params($u));
\WHMCS\Database\Capsule::$updates = [];
same(nimvor_UsageUpdate(params($u)), '1 account(s) updated.', 'usage update');
[$where, $row] = \WHMCS\Database\Capsule::$updates[0];
same([$where['server'], $where['username'], $row['diskusage'], $row['disklimit'], $row['bwusage'], $row['bwlimit']], [4, 'bluebird', 52, 10240, 300, 0], 'disk and bandwidth usage and the plan\'s limits go to the right services');
// A panel before 2.49.0 has no usage answer: only the limits are written.
$old = new FakePanel(); nimvor_CreateAccount(params($old)); $old->noUsage = true;
\WHMCS\Database\Capsule::$updates = [];
same(nimvor_UsageUpdate(params($old)), '1 account(s) updated.', 'usage update on an older panel');
[, $row] = \WHMCS\Database\Capsule::$updates[0];
ok($row['disklimit'] === 10240 && !array_key_exists('diskusage', $row) && !array_key_exists('bwusage', $row), 'the older way writes limits and invents no usage');
$l = nimvor_ListAccounts(params($u));
    same([$l['success'], $l['accounts'][0]['username'], $l['accounts'][0]['domain'], $l['accounts'][0]['status']], [true, 'bluebird', 'bluebird-cafe.example', 'Active'], 'accounts to import');
    same(nimvor_GetUserCount(params($u)), ['success' => true, 'totalAccounts' => 1, 'ownedAccounts' => 1], 'user count');

    // ---- client area ----
    $c = new FakePanel(); nimvor_CreateAccount(params($c)); $c->mail[] = ['id' => 5, 'domain' => 'bluebird-cafe.example', 'owner_id' => 10, 'mailboxes' => 3];
    nimvor_CreateAccount(params($c, ['clientsdetails' => ['email' => 'b@example.com'], 'username' => 'bob', 'domain' => 'bobs.example']));
    $ca = nimvor_ClientArea(params($c));
    same($ca['templatefile'], 'templates/overview', 'the template');
    $v = $ca['vars']['nimvor'];
    same([$v['ok'], $v['username'], $v['plan'], count($v['websites']), array_column($v['meters'], 'used', 'label')['Email accounts'], $ca['vars']['serviceid']], [true, 'bluebird', 'Starter', 1, 3, 77], 'only this account\'s data');
    same(array_column($v['meters'], 'used', 'label')['Disk space (MB)'], 52, 'the client area shows the disk usage the panel reports');
    $d = params($c); $d['_transport'] = static fn () => ['status' => 0, 'headers' => [], 'body' => ''];
    $v = nimvor_ClientArea($d)['vars']['nimvor'];
    ok($v['ok'] === false && $v['error'] !== '', 'a panel that is down gives a notice');
    ok(is_file(__DIR__ . '/../modules/servers/nimvor/' . $ca['templatefile'] . '.tpl'), 'the template file exists');

    // ---- the guard ----
    $g = new FakePanel(); nimvor_CreateAccount(params($g));
    nimvor_CreateAccount(params($g, ['clientsdetails' => ['email' => 'b@example.com'], 'username' => 'bob', 'domain' => 'bobs.example'])); $g->calls = [];
    foreach (['CreateDatabase' => ['db_name' => 'steal'], 'AddSubdomain' => ['subdomain' => 'x'], 'IssueSsl' => [], 'StartBackup' => [], 'CreateFtpAccount' => ['ftp_name' => 'x']] as $fn => $fields) {
        $r = ('nimvor_' . $fn)(params($g, ['_request' => $fields + ['website_id' => '101']]));
        ok($r['jsonResponse']['success'] === false && str_contains($r['jsonResponse']['errorMsg'], 'does not belong'), "$fn refuses another customer's website");
    }
    ok(array_filter($g->paths(), static fn ($x) => str_starts_with($x, 'POST /websites/101') || $x === 'POST /databases') === [], 'nothing was sent for it');
    $r = nimvor_CreateEmailAccount(params($g, ['_request' => ['mail_domain_id' => '77', 'email_prefix' => 'x']]));
    ok(str_contains($r['jsonResponse']['errorMsg'], 'does not belong'), 'another customer\'s mail domain is refused');

    // ---- the actions, for the owner ----
    $a = new FakePanel(); nimvor_CreateAccount(params($a)); $a->mail[] = ['id' => 5, 'domain' => 'bluebird-cafe.example', 'owner_id' => 10, 'mailboxes' => 0];
    $R = static fn (array $f) => ['_request' => $f + ['website_id' => '100']];
    $r = nimvor_CreateDatabase(params($a, $R(['db_name' => 'shop_db']))); same($r['jsonResponse']['success'], true, 'create database'); ok(str_contains($r['jsonResponse']['message'], 'Db-Pass-1234'), 'the password is shown once');
    same(nimvor_CreateDatabase(params($a, $R(['db_name' => 'bad name;'])))['jsonResponse']['success'], false, 'a bad database name is refused locally');
    same(nimvor_AddSubdomain(params($a, $R(['subdomain' => 'blog'])))['jsonResponse']['success'], true, 'subdomain');
    same(nimvor_AddSubdomain(params($a, $R(['subdomain' => '../x'])))['jsonResponse']['success'], false, 'a bad subdomain is refused locally');
    same(nimvor_IssueSsl(params($a, $R([])))['jsonResponse']['success'], true, 'ssl');
    same(nimvor_StartBackup(params($a, $R([])))['jsonResponse']['success'], true, 'backup');
    same(nimvor_CreateFtpAccount(params($a, $R(['ftp_name' => 'designer'])))['jsonResponse']['success'], true, 'ftp');
    $r = nimvor_CreateEmailAccount(params($a, ['_request' => ['mail_domain_id' => '5', 'email_prefix' => 'info', 'email_pw' => '', 'email_quota' => '50000']]));
    same($r['jsonResponse']['success'], true, 'mailbox');
    $box = array_values(array_filter($a->calls, static fn ($c) => str_contains($c[1], '/mailboxes')))[0][2];
    same([$box['quota_mb'], $box['generate_password'] ?? null], [10240, true], 'quota capped, empty password generated');
    $tab = nimvor_AdminServicesTabFields(params($a));
    ok(str_contains($tab['NimVor account'], 'bluebird') && str_contains($tab['NimVor websites'], 'bluebird-cafe.example'), 'the admin tab shows the account and its websites');
    $x = nimvor_AdminServicesTabFields(params($a, ['username' => '<script>']));
    ok(!str_contains(json_encode($x), '<script>') || str_contains(json_encode($x), '&lt;script&gt;'), 'the admin tab escapes what it prints');
    same(nimvor_reapplySites(params($a)), 'success', 'admin: re-apply');
    same(nimvor_syncLimits(params($a)), 'success', 'admin: update limits');
    same(array_keys(nimvor_AdminCustomButtonArray()), ['Update plan limits', 'Re-apply website settings'], 'admin buttons');
    nimvor_SuspendAccount(params($a));
    ok(str_contains(nimvor_CreateDatabase(params($a, $R(['db_name' => 'late'])))['jsonResponse']['errorMsg'], 'suspended'), 'a suspended account cannot use the actions');

    // ---- sign in and secrets ----
    $s = nimvor_ServiceSingleSignOn(params($a));
    ok($s['success'] === true && str_starts_with($s['redirectTo'], 'http://panel.internal:8443/sso/nvl_'), 'single sign-on gives the panel\'s one-time address');
    $s = nimvor_ServiceSingleSignOn(params($a, ['_request' => ['app' => 'Email_Accounts']]));
    ok(str_contains($s['redirectTo'], 'r=%2Fmail'), 'an app name opens the matching page');
    $s = nimvor_ServiceSingleSignOn(params($a, ['configoption6' => 'https://panel.example.com:8443/']));
    ok(str_starts_with($s['redirectTo'], 'https://panel.example.com:8443/sso/nvl_'), 'the customer-facing address is used');
    $a->oldPanel = true;
    same(nimvor_ServiceSingleSignOn(params($a))['redirectTo'], 'https://203.0.113.9:8443', 'a panel without the endpoint gets the sign-in page');
    $a->oldPanel = false;
    $s = nimvor_ServiceSingleSignOn(params($a, ['username' => 'ghost']));
    ok($s['success'] === false && $s['errorMsg'] !== '', 'a missing account gives an error message');
    same(nimvor_AdminSingleSignOn(params($a))['redirectTo'], 'https://203.0.113.9:8443', 'the administrator goes to the sign-in page');
    nimvor_CreateAccount(params(new FakePanel(), ['configoption1' => 'Nope']));
    $all = implode("\n", $GLOBALS['logs']);
    ok($all !== '' && !str_contains($all, 'nimvor_0123456789abcdef') && !str_contains($all, 'Str0ng-Pass-9'), 'the module log has neither the token nor a password');

    // ---- the two modules share one API client ----
    same(sha1_file(__DIR__ . '/../modules/servers/nimvor/nimvor_api.php'), sha1_file(__DIR__ . '/../../whasols/modules/servers/nimvor/nimvor_api.php'), 'the API client is the same file in both modules');

    echo $fails === 0 ? "OK: $n expectations\n" : "FAILED: $fails of $n\n";
    exit($fails === 0 ? 0 : 1);
}
