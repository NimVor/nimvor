<?php

/**
 * Tests of the NimVor server module against a fake NimVor API that keeps state (no network, no panel needed):
 *   php integrations/whasols/tests/run.php
 * Exits 1 on the first failed expectation.
 */

declare(strict_types=1);

$logs = [];
$updates = [];
function logModule($module, $function, $arg, $message, $trace = ''): void { $GLOBALS['logs'][] = json_encode([$module, $function, $arg, $message, $trace]); }
function update_query($table, $values, $where) { $GLOBALS['updates'][] = [$table, $values, $where]; return true; }

require __DIR__ . '/../modules/servers/nimvor/nimvor.php';

$fails = 0;
$n = 0;
function ok($cond, string $what): void { global $fails, $n; $n++; if (!$cond) { $fails++; fwrite(STDERR, "FAIL: $what\n"); } }
function same($a, $b, string $what): void { ok($a === $b, $what . ' (got ' . json_encode($a) . ', wanted ' . json_encode($b) . ')'); }

require __DIR__ . '/../../common/FakePanel.php';

function args(FakePanel $p, array $extra = []): array
{
    return array_replace_recursive([
        'server' => ['id' => 4, 'ipaddress' => '203.0.113.9', 'port' => '8443', 'is_secure' => 'https://', 'accesshash' => $p->token, 'username' => 'ignored'],
        'client' => ['email' => 'owner@example.com', 'firstname' => 'Ada', 'lastname' => 'Lovelace'],
        'product' => ['domain' => 'Bluebird-Cafe.example', 'package' => 'Starter', 'username' => 'bluebird', 'password' => 'Str0ng-Pass-9'],
        '_transport' => $p,
    ], $extra);
}

// ---- connection ----
$p = new FakePanel();
$r = nimvor_TestConnection(args($p));
same($r['status'], 'success', 'test connection');
ok(str_contains($r['message'], 'admin') && str_contains($r['message'], '2 plan'), 'test connection names the user and the plans');
$p->role = 'customer'; same(nimvor_TestConnection(args($p))['status'], 'error', 'a customer token is refused'); $p->role = 'admin';
$p->ability = 'read'; ok(str_contains(nimvor_TestConnection(args($p))['message'], 'read-only'), 'a read-only token is refused'); $p->ability = 'write';
$bad = args($p); $bad['server']['accesshash'] = 'nimvor_wrongwrongwrongwrongwrong0000';
ok(str_contains(nimvor_TestConnection($bad)['message'], 'bad token'), 'a wrong token gives the panel\'s message');
$short = args($p); $short['server']['accesshash'] = 'abc';
same(nimvor_TestConnection($short)['status'], 'error', 'a token that is not a token is refused before any request');
$dead = args($p); $dead['_transport'] = static fn () => ['status' => 0, 'headers' => [], 'body' => ''];
ok(str_contains(nimvor_TestConnection($dead)['message'], 'could not be reached'), 'an unreachable panel is explained');
same(nimvor_PackagesLoader(args($p)), ['2' => 'Starter (5 websites)', '3' => 'Business'], 'packages are the panel\'s plans');

// ---- creating ----
$p = new FakePanel();
$r = nimvor_CreateAccount(args($p));
same($r['status'], 'success', 'create');
$post = array_values(array_filter($p->calls, static fn ($c) => $c[1] === '/accounts'))[0][2];
same([$post['username'], $post['domain'], $post['plan_id'], $post['password'], $post['dns_dkim'], $post['display_name']], ['bluebird', 'bluebird-cafe.example', 2, 'Str0ng-Pass-9', true, 'Ada Lovelace'], 'the account is created with the plan, domain, mail DNS and the customer\'s name');
same($r['website_id'] > 0, true, 'the website id is returned');
$before = count($p->calls);
$r2 = nimvor_CreateAccount(args($p));
same($r2['status'], 'success', 'creating twice is safe');
ok(!in_array('POST /accounts', array_slice($p->paths(), $before), true), 'the second create makes no second account');
$other = nimvor_CreateAccount(args($p, ['client' => ['email' => 'someone@else.example']]));
ok($other['status'] === 'error' && str_contains($other['message'], 'another customer'), 'a username used by someone else is refused');
$gen = nimvor_CreateAccount(args(new FakePanel(), ['product' => ['password' => '', 'username' => 'Odd Name!!', 'domain' => 'shop.example']]));
same([$gen['status'], $gen['username'], $gen['password']], ['success', 'oddname', 'Gen-Pass-123456'], 'no password: one is generated and returned; the username is made valid');
same(nimvor_CreateAccount(args(new FakePanel(), ['product' => ['domain' => 'not a domain']]))['status'], 'error', 'a bad domain is refused before the panel is asked');
same(nimvor_CreateAccount(args(new FakePanel(), ['client' => ['email' => 'nope']]))['status'], 'error', 'a bad email is refused');
$np = new FakePanel();
$e = nimvor_CreateAccount(args($np, ['product' => ['package' => 'Nonexistent']]));
ok($e['status'] === 'error' && !in_array('POST /accounts', $np->paths(), true), 'an unknown plan stops before anything is created');
$np = new FakePanel(); $byId = nimvor_CreateAccount(args($np, ['product' => ['package' => '3']]));
same(array_values(array_filter($np->calls, static fn ($c) => $c[1] === '/accounts'))[0][2]['plan_id'], 3, 'a plan can be named by its id');
$weak = nimvor_CreateAccount(args(new FakePanel(), ['product' => ['password' => 'short']]));
ok($weak['status'] === 'error' && str_contains($weak['message'], 'password: at least 8'), 'the panel\'s password-policy answer reaches the administrator');
$rl = new FakePanel(); $rl->rate = 1;
same(nimvor_TestConnection(args($rl))['status'], 'success', 'one 429 is waited out and retried');

// ---- the life of the account ----
$p = new FakePanel(); nimvor_CreateAccount(args($p)); $uid = array_key_first($p->users);
same(nimvor_SuspendAccount(args($p, ['reason' => 'Unpaid invoice']))['status'], 'success', 'suspend');
same([$p->users[$uid]['suspended'], $p->users[$uid]['suspend_reason']], [true, 'Unpaid invoice'], 'the reason is kept with the account');
ok(str_contains(nimvor_SuspendAccount(args($p))['message'], 'already'), 'suspending twice is harmless');
nimvor_UnsuspendAccount(args($p)); same($p->users[$uid]['suspended'], false, 'unsuspend');
nimvor_ChangePassword(args($p, ['product' => ['password' => 'New-Pass-12345']]));
same(array_values(array_filter($p->calls, static fn ($c) => $c[0] === 'PATCH'))[0][2], ['password' => 'New-Pass-12345'], 'the password goes to the panel');
$cp = nimvor_ChangePackage(args($p, ['product' => ['package' => 'Business']]));
same([$cp['status'], $p->users[$uid]['plan_id']], ['success', 3], 'change package');
same(nimvor_ChangePackage(args($p, ['product' => ['package' => 'Nope']]))['status'], 'error', 'an unknown package is refused');
same(nimvor_SuspendAccount(args($p, ['product' => ['username' => 'ghost']]))['status'], 'error', 'a missing account is an error, not a crash');

$t = new FakePanel(); nimvor_CreateAccount(args($t)); $t->calls = [];
$r = nimvor_TerminateAccount(args($t, ['configs' => ['BackupBeforeTerminate' => 'on']]));
same($r['status'], 'success', 'terminate');
$paths = $t->paths();
ok(array_search('POST /websites/100/backups', $paths, true) < array_search('POST /users/10/terminate', $paths, true), 'the backup is made before the termination');
$t = new FakePanel(); nimvor_CreateAccount(args($t)); $t->backupFails = true; $t->calls = [];
$r = nimvor_TerminateAccount(args($t));
ok($r['status'] === 'error' && !in_array('POST /users/10/terminate', $t->paths(), true) && isset($t->users[10]), 'a failed backup stops the termination: nothing is deleted');
$t = new FakePanel(); nimvor_CreateAccount(args($t)); $t->calls = [];
nimvor_TerminateAccount(args($t, ['configs' => ['BackupBeforeTerminate' => 'off']]));
ok(!in_array('POST /websites/100/backups', $t->paths(), true), 'with the option off no backup is made');
same(nimvor_TerminateAccount(args(new FakePanel()))['status'], 'success', 'terminating what is already gone succeeds');

// ---- usage ----
$u = new FakePanel(); nimvor_CreateAccount(args($u)); $u->dbs[] = ['id' => 1, 'name' => 'd', 'website_id' => 100]; $u->mail[] = ['id' => 5, 'domain' => 'bluebird-cafe.example', 'owner_id' => 10, 'mailboxes' => 3];
$updates = [];
$r = nimvor_UsageUpdate(args($u));
same($r['status'], 'success', 'usage update');
$row = $updates[0][1];
same([$row['disk_usage'], $row['disk_limit'], $row['bandwidth_usage'], $row['domains_usage'], $row['databases_usage'], $row['email_accounts_usage'], $row['domains_limit']], [52, 10240, 300, 1, 1, 3, 5], 'disk and bandwidth usage come from the panel, with the plan\'s limits');
same($updates[0][2], ['server_id' => 4, 'user_name' => 'bluebird'], 'rows are found by server and username');
// A panel before 2.49.0 has no usage answer: the module counts what it can see and leaves disk and bandwidth alone.
$old = new FakePanel(); nimvor_CreateAccount(args($old)); $old->noUsage = true; $old->dbs[] = ['id' => 1, 'name' => 'd', 'website_id' => 100]; $old->mail[] = ['id' => 5, 'domain' => 'x', 'owner_id' => 10, 'mailboxes' => 3];
$updates = [];
same(nimvor_UsageUpdate(args($old))['status'], 'success', 'usage update on an older panel');
$row = $updates[0][1];
same([$row['domains_usage'], $row['databases_usage'], $row['email_accounts_usage'], $row['disk_limit'], array_key_exists('disk_usage', $row)], [1, 1, 3, 10240, false], 'the older way: counts and limits, no invented disk figure');

// ---- the client area ----
$c = new FakePanel(); nimvor_CreateAccount(args($c)); $c->mail[] = ['id' => 5, 'domain' => 'bluebird-cafe.example', 'owner_id' => 10, 'mailboxes' => 3];
nimvor_CreateAccount(args($c, ['client' => ['email' => 'b@example.com'], 'product' => ['username' => 'bob', 'domain' => 'bobs.example']]));
$v = nimvor_ClientArea(args($c))['vars']['nimvor'];
same([$v['ok'], $v['username'], $v['plan'], count($v['websites'])], [true, 'bluebird', 'Starter', 1], 'the client area shows only this account\'s websites');
$byLabel = array_column($v['meters'], null, 'label');
same([$byLabel['Email accounts']['used'], $byLabel['Disk space (MB)']['used'], $byLabel['Bandwidth this month (MB)']['used']], [3, 52, 300], 'the meters include disk and bandwidth from the panel');
same(count($v['mail_domains']), 1, 'only this account\'s mail domains');
$d = args($c); $d['_transport'] = static fn () => ['status' => 0, 'headers' => [], 'body' => ''];
$v = nimvor_ClientArea($d)['vars']['nimvor'];
ok($v['ok'] === false && $v['error'] !== '', 'a panel that is down gives a notice, not an error');

// ---- the guard: another customer's website must never be reachable ----
$g = new FakePanel(); nimvor_CreateAccount(args($g));
nimvor_CreateAccount(args($g, ['client' => ['email' => 'b@example.com'], 'product' => ['username' => 'bob', 'domain' => 'bobs.example']]));
$bobsSite = 101; $g->calls = [];
foreach (['createDatabase' => ['db_name' => 'steal'], 'addSubdomain' => ['subdomain' => 'x'], 'issueSsl' => [], 'startBackup' => [], 'createFtp' => ['ftp_name' => 'x']] as $fn => $fields) {
    $r = ('nimvor_' . $fn)(args($g, ['custom' => $fields + ['website_id' => $bobsSite]]));
    ok($r['status'] === 'error' && str_contains($r['message'], 'does not belong'), "$fn refuses another customer's website");
}
ok(array_filter($g->paths(), static fn ($x) => str_starts_with($x, 'POST /websites/101') || $x === 'POST /databases') === [], 'nothing was sent for it');
$r = nimvor_createEmailAcct(args($g, ['custom' => ['mail_domain_id' => 77, 'email_prefix' => 'x']]));
ok($r['status'] === 'error' && str_contains($r['message'], 'does not belong'), 'another customer\'s mail domain is refused');

// ---- the actions, for the owner ----
$a = new FakePanel(); nimvor_CreateAccount(args($a)); $a->mail[] = ['id' => 5, 'domain' => 'bluebird-cafe.example', 'owner_id' => 10, 'mailboxes' => 0];
$r = nimvor_createDatabase(args($a, ['custom' => ['website_id' => 100, 'db_name' => 'shop_db']])); same($r['status'], 'success', 'create database'); ok(str_contains($r['message'], 'Db-Pass-1234'), 'the generated password is shown once');
same(nimvor_createDatabase(args($a, ['custom' => ['website_id' => 100, 'db_name' => 'bad name;']]))['status'], 'error', 'a bad database name is refused locally');
same(nimvor_addSubdomain(args($a, ['custom' => ['website_id' => 100, 'subdomain' => 'blog']]))['status'], 'success', 'subdomain');
same(nimvor_addSubdomain(args($a, ['custom' => ['website_id' => 100, 'subdomain' => '../x']]))['status'], 'error', 'a bad subdomain is refused locally');
same(nimvor_issueSsl(args($a, ['custom' => ['website_id' => 100]]))['status'], 'success', 'ssl');
same(nimvor_startBackup(args($a, ['custom' => ['website_id' => 100]]))['status'], 'success', 'backup');
same(nimvor_createFtp(args($a, ['custom' => ['website_id' => 100, 'ftp_name' => 'designer']]))['status'], 'success', 'ftp');
$r = nimvor_createEmailAcct(args($a, ['custom' => ['mail_domain_id' => 5, 'email_prefix' => 'info', 'email_pw' => '', 'email_quota' => 50000]]));
same($r['status'], 'success', 'mailbox');
$box = array_values(array_filter($a->calls, static fn ($c) => str_contains($c[1], '/mailboxes')))[0][2];
same([$box['quota_mb'], $box['generate_password'] ?? null], [10240, true], 'the quota is capped and an empty password is generated');
nimvor_SuspendAccount(args($a));
ok(str_contains(nimvor_createDatabase(args($a, ['custom' => ['website_id' => 100, 'db_name' => 'late']]))['message'], 'suspended'), 'a suspended account cannot use the actions');
same(nimvor_reapplySites(args($a))['status'], 'success', 'admin: re-apply');

// ---- sign in and secrets ----
$s = nimvor_ServiceSingleSignOn(args($a));
ok($s['status'] === 'success' && str_starts_with($s['url'], 'http://panel.internal:8443/sso/nvl_'), 'single sign-on gives the panel\'s one-time address');
$last = array_values(array_filter($a->calls, static fn ($c) => str_ends_with($c[1], '/login-link')));
same(end($last)[2], ['redirect' => '/'], 'the dashboard is the default page');
$s = nimvor_ServiceSingleSignOn(args($a, ['app' => 'Email_Accounts']));
ok(str_contains($s['url'], 'r=%2Fmail'), 'an app name opens the matching panel page');
$s = nimvor_ServiceSingleSignOn(args($a, ['configs' => ['PanelUrl' => 'https://panel.example.com:8443/']]));
ok(str_starts_with($s['url'], 'https://panel.example.com:8443/sso/nvl_'), 'the customer-facing address replaces the start of the link');
$a->oldPanel = true;
$s = nimvor_ServiceSingleSignOn(args($a));
same($s['url'], 'https://203.0.113.9:8443', 'a panel without the endpoint gets the plain sign-in page');
$a->oldPanel = false;
$s = nimvor_AdminSingleSignOn(args($a));
same($s['status'], 'success', 'admin sign-in');
nimvor_CreateAccount(args(new FakePanel(), ['product' => ['package' => 'Nope']]));
$all = implode("\n", $GLOBALS['logs']);
ok($all !== '' && !str_contains($all, 'nimvor_0123456789abcdef') && !str_contains($all, 'Str0ng-Pass-9'), 'the log has neither the API token nor a password');
$t = new NimVorApi('https://x.example', 'nimvor_0123456789abcdef0123456789abcdef', ['transport' => static fn () => ['status' => 500, 'headers' => [], 'body' => 'boom']]);
try { $t->me(); } catch (NimVorApiException $e) { ok(!str_contains($e->getMessage() . $e->friendly(), 'nimvor_0123'), 'an exception never carries the token'); }

echo $fails === 0 ? "OK: $n expectations\n" : "FAILED: $fails of $n\n";
exit($fails === 0 ? 0 : 1);
