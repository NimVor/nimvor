<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Services\ServerSetupService;
use NimVor\Services\SettingsService;
use NimVor\Tests\Support\HttpTestCase;

/** The server setup (installer profiles): every step through the agent, idempotent. */
final class ServerSetupTest extends HttpTestCase
{
    private const JOB = 'abcdef0123456789';

    /** @param list<array{0: string, 1: string, 2?: list<string>}> $steps */
    private static function component(string $id, bool $installed, array $steps): array
    {
        return ['id' => $id, 'name' => ucfirst($id), 'installed' => $installed, 'steps' => array_map(static fn (array $s): array => ['id' => $s[0], 'status' => $s[1], 'items' => $s[2] ?? []], $steps)];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->agent->succeed('components.status', [
            self::component('web', true, [['installed', 'ok'], ['ports', 'todo', ['80/tcp', '443/tcp']]]),
            self::component('php', true, [['installed', 'ok']]),
            self::component('mail', true, [['installed', 'todo', ['rspamd']], ['setup', 'todo'], ['running', 'todo', ['postfix.service']], ['boot', 'ok']]),
            self::component('dns', true, [['installed', 'ok'], ['setup', 'todo']]),
            self::component('ftp', true, [['installed', 'ok'], ['setup', 'todo']]),
            self::component('redis', true, [['installed', 'ok'], ['boot', 'todo', ['redis-server.service']]]),
            self::component('clamav', false, [['installed', 'todo', ['clamav', 'clamav-freshclam']]]),
            // Not in the minimal profile:
            self::component('memcached', false, [['installed', 'todo', ['memcached']]]),
        ]);
        $this->agent->succeed('packages.install', ['job_id' => self::JOB]);
        $this->agent->succeed('jobs.log', ['log' => "working\n", 'offset' => 8, 'done' => true, 'job' => ['id' => self::JOB, 'status' => 'succeeded']]);
        $this->agent->succeed('php.available', ['8.1', '8.3', '8.4']);
        $this->agent->succeed('php.repository', ['kind' => 'ondrej-ppa', 'name' => 'PPA', 'supported' => true, 'enabled' => false]);
        $this->agent->succeed('php.repository.enable', ['job_id' => self::JOB]);
        $this->agent->succeed('php.catalog', ['extensions' => [], 'defaults' => ['curl', 'mbstring']]);
        $this->agent->succeed('php.extensions', [['name' => 'intl', 'installed' => true, 'enabled' => true], ['name' => 'gd', 'installed' => true, 'enabled' => false]]);
        $this->agent->succeed('php.profile_plan', ['changes' => true, 'removals' => false, 'items' => []]);
        $this->agent->succeed('php.profile_apply', ['job_id' => self::JOB]);
        $this->agent->succeed('dbtools.status', ['tools' => [['id' => 'phpmyadmin', 'name' => 'phpMyAdmin', 'installed' => false], ['id' => 'adminer', 'name' => 'Adminer', 'installed' => false]], 'php' => '', 'panel_https' => true]);
        $this->agent->succeed('dbtools.install', ['job_id' => self::JOB]);
        $this->agent->succeed('mail.configure', ['ok' => true]);
        $this->agent->succeed('dns.configure', ['ok' => true]);
        $this->agent->succeed('ftp.configure', ['ok' => true]);
        $this->agent->succeed('redis.info', ['maxmemory' => '0']);
        $this->agent->succeed('redis.configure', ['ok' => true]);
        $this->agent->succeed('services.control', ['active' => true]);
        $this->agent->succeed('firewall.status', ['installed' => true, 'active' => true, 'required' => [['port' => '22', 'proto' => 'tcp', 'service' => 'SSH', 'critical' => true, 'open' => true]]]);
        $this->agent->succeed('firewall.allow_ports', ['changed' => true, 'pending' => ['id' => 'aaaabbbbcccc']]);
        $this->agent->succeed('firewall.protection', ['config' => ['enabled' => false]]);
        $this->agent->succeed('firewall.protection_set', ['changed' => true, 'pending' => ['id' => 'ddddeeeeffff']]);
        $this->agent->succeed('security.confirm', ['confirmed' => 'x']);
        $this->agent->succeed('security.undo', ['rolled_back' => 'x']);
        $this->agent->succeed('fail2ban.status', ['installed' => true, 'running' => true, 'jails' => []]);
        $this->agent->succeed('fail2ban.configure', ['ok' => true]);
        $this->agent->succeed('security.fix_kernel', ['changed' => ['net.ipv4.tcp_syncookies']]);
        $this->agent->succeed('hardening.status', [
            'smtp' => ['enabled' => false, 'available' => true], 'compilers' => ['restricted' => false], 'egress' => ['metadata_blocked' => false, 'available' => true, 'tcp_ports' => [], 'udp_ports' => []],
            'forkbomb' => ['enabled' => false], 'traceroute' => ['enabled' => true, 'programs' => [['path' => '/usr/bin/traceroute']]],
        ]);
        $this->agent->succeed('hardening.smtp', ['enabled' => true]);
        $this->agent->succeed('hardening.compilers', ['restricted' => true]);
        $this->agent->succeed('hardening.egress', ['metadata_blocked' => true]);
        $this->agent->succeed('hardening.forkbomb', ['enabled' => true]);
        $this->agent->succeed('hardening.traceroute', ['enabled' => false]);
        $this->agent->succeed('hulk.sync', ['ok' => true]);
        $this->agent->succeed('modsec.status', ['module_loaded' => false, 'active' => false]);
        $this->agent->succeed('security.auto_updates', ['job_id' => self::JOB]);
        // Helper tools, host name, webmail and the mail extras, Anti-intrusion.
        $this->agent->succeed('packages.list', [
            ['name' => 'acl', 'package' => 'acl', 'installed' => false], ['name' => 'auditd', 'package' => 'auditd', 'installed' => false],
            ['name' => 'awstats', 'package' => 'awstats', 'installed' => false], ['name' => 'unzip', 'package' => 'unzip', 'installed' => true], ['name' => 'zip', 'package' => 'zip', 'installed' => true],
        ]);
        $this->agent->succeed('system.info', ['system' => ['hostname' => 'old.local']]);
        $this->agent->succeed('server.set_hostname', ['hostname' => 'server.example.com']);
        $this->agent->succeed('mail.status', ['configured' => true, 'smtps' => false, 'spam_installed' => true, 'spam' => ['enabled' => false, 'add_header' => 6, 'reject' => 15], 'webmail' => ['installed' => false, 'enabled' => false]]);
        $this->agent->succeed('mail.webmail_install', ['job_id' => self::JOB]);
        $this->agent->succeed('mail.webmail_configure', ['url' => 'https://server.example.com/']);
        $this->agent->succeed('mail.spam_configure', ['ok' => true]);
        $this->agent->succeed('mail.smtps_set', ['ok' => true]);
        $this->agent->succeed('mail.greylist_get', ['config' => ['enabled' => false, 'deferral' => 5, 'resend' => 240, 'expire' => 4320, 'spf_bypass' => true, 'trusted' => [], 'providers' => []]]);
        $this->agent->succeed('mail.greylist_set', ['ok' => true]);
        $this->agent->succeed('intrusion.status', [
            'enabled' => false, 'auditd' => ['installed' => true], 'acl' => ['installed' => true], 'suggested' => ['/usr/bin/nmap'], 'blacklist' => [],
            'accounts' => [['name' => 'nv100', 'kind' => 'website'], ['name' => 'daemon', 'kind' => 'system']],
        ]);
        $this->agent->succeed('intrusion.blacklist', ['ok' => true]);
        $this->agent->succeed('intrusion.configure', ['ok' => true]);
    }

    private function service(): ServerSetupService
    {
        $s = $this->app->container->get(ServerSetupService::class);
        $s->pollMicroseconds = 0;
        return $s;
    }

    /** @param list<array<string, string>> $results */
    private static function byStep(array $results): array
    {
        return array_column($results, 'status', 'id');
    }

    /** @param list<array<string, string>> $results */
    private static function byStepDetail(array $results, string $id): string
    {
        return (string) array_column($results, 'detail', 'id')[$id];
    }

    private function bodies(string $action): array
    {
        $out = [];
        foreach ($this->agent->requests as $r) {
            if ($r['path'] === '/v1/actions/' . $action) {
                $out[] = json_decode((string) $r['body'], true);
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $status */
    private function dbtoolsStep(array $status, array $options = []): array
    {
        $this->agent->succeed('dbtools.status', $status);
        $res = $this->service()->run('full', ['hostname' => 'server.example.com'] + $options + ['only' => ['dbtools']]);
        return array_column($res, null, 'id')['dbtools'];
    }

    public function testPhpMyAdminIsInstalledOnTheWebAndFullProfilesButNotMinimal(): void
    {
        self::assertContains('dbtools', ServerSetupService::steps('full'));
        self::assertContains('dbtools', ServerSetupService::steps('web'));
        self::assertNotContains('dbtools', ServerSetupService::steps('minimal'));

        $step = $this->dbtoolsStep(['tools' => [['id' => 'phpmyadmin', 'installed' => false]], 'panel_https' => true]);
        self::assertSame('ok', $step['status']);
        self::assertStringContainsString('/dbtools/phpmyadmin/', $step['detail']);
        self::assertSame(['phpmyadmin'], array_column($this->bodies('dbtools.install'), 'tool'));
    }

    public function testPhpMyAdminIsLeftAloneWhenItIsThereWhenTurnedOffOrWithoutAnHttpsAddress(): void
    {
        $before = count($this->bodies('dbtools.install'));
        $there = $this->dbtoolsStep(['tools' => [['id' => 'phpmyadmin', 'installed' => true]], 'panel_https' => true]);
        self::assertSame('skip', $there['status']);
        self::assertStringContainsString('already', $there['detail']);

        $off = $this->dbtoolsStep(['tools' => [['id' => 'phpmyadmin', 'installed' => false]], 'panel_https' => true], ['phpmyadmin' => false]);
        self::assertSame('skip', $off['status']);
        self::assertStringContainsString('--no-phpmyadmin', $off['detail']);

        $none = $this->dbtoolsStep(['tools' => [['id' => 'phpmyadmin', 'installed' => false]], 'panel_https' => false]);
        self::assertSame('skip', $none['status']);
        self::assertStringContainsString('--public-https', $none['detail']);
        self::assertSame($before, count($this->bodies('dbtools.install')), 'nothing was installed in any of the three cases');
    }

    public function testAFailedPhpMyAdminInstallNeverFailsTheSetup(): void
    {
        $this->agent->fail('dbtools.install', 409, 'conflict', 'phpMyAdmin and Adminer need PHP with mysqli: PHP 8.3 lacks mysqli.');
        $step = $this->dbtoolsStep(['tools' => [['id' => 'phpmyadmin', 'installed' => false]], 'panel_https' => true]);
        self::assertSame('skip', $step['status'], 'an extra must not make the whole setup fail');
        self::assertStringContainsString('was not installed', $step['detail']);
        self::assertStringContainsString('Databases → Database tools', $step['detail']);
    }

    /** The wizard never removes anything, so it must not fail because a PHP plan wants to: it keeps whatever the plan would remove. */
    public function testPhpStepNeverFailsOnRemovals(): void
    {
        $this->agent->succeed('php.profile_plan', ['changes' => true, 'removals' => true, 'items' => [
            ['action' => 'remove', 'version' => '8.2', 'detail' => 'not in the profile'],
            ['action' => 'remove', 'version' => '8.3', 'extension' => 'xdebug'],
            ['action' => 'install', 'version' => '8.4'],
        ]]);
        $res = $this->service()->run('full', ['hostname' => 'server.example.com'], static function (string $l): void {
        });
        $st = self::byStep($res);
        self::assertNotSame('fail', $st['php'], json_encode($res));
        self::assertSame('skip', $st['php']);
        self::assertStringContainsString('left as it is', self::byStepDetail($res, 'php'));
        // What the plan wanted to remove was added to the profile, so it would stay.
        $last = $this->lastCall('php.profile_plan');
        self::assertContains('8.2', $last['versions']);
        self::assertContains('xdebug', $last['extensions']);
    }

    public function testFullProfileSetsUpEveryPart(): void
    {
        $lines = [];
        $res = $this->service()->run('full', ['hostname' => 'server.example.com'], static function (string $l) use (&$lines): void {
            $lines[] = $l;
        });
        $st = self::byStep($res);
        self::assertSame(array_keys(ServerSetupService::STEPS), array_keys($st), 'every step of the full profile');
        self::assertNotContains('fail', $st, json_encode($res));
        // Missing packages of the profile's components only.
        self::assertSame(['names' => ['rspamd', 'clamav', 'clamav-freshclam', 'memcached']], $this->bodies('packages.install')[0]);
        self::assertContains('   | working', $lines, 'job logs are shown');
        // 8.4 is offered: no third-party repository.
        self::assertSame(0, $this->calls('php.repository.enable'));
        // Nothing removed: the installed 8.3 and its extensions stay.
        $php = $this->lastCall('php.profile_apply');
        self::assertSame(['8.3', '8.4'], $php['versions']);
        self::assertSame(['curl', 'mbstring', 'intl'], $php['extensions']);
        self::assertFalse($php['confirm_removals']);
        self::assertSame(['hostname' => 'server.example.com', 'confirm_edit_package_config' => true], $this->lastCall('mail.configure'));
        // The helper tools that are missing (not zip and unzip), installed in one job.
        self::assertSame(['names' => ['acl', 'auditd', 'awstats']], $this->bodies('packages.install')[1]);
        // The host name given to the installer becomes the server's host name.
        self::assertSame(['hostname' => 'server.example.com'], $this->lastCall('server.set_hostname'));
        // Webmail, the spam filter, port 465 and greylisting are part of a full server.
        self::assertSame(['enabled' => true, 'hostname' => 'server.example.com'], $this->lastCall('mail.webmail_configure'));
        self::assertSame(1, $this->calls('mail.webmail_install'));
        self::assertTrue($this->lastCall('mail.spam_configure')['enabled']);
        self::assertSame(['enabled' => true], $this->lastCall('mail.smtps_set'));
        self::assertTrue($this->lastCall('mail.greylist_set')['enabled']);
        // Anti-intrusion: website accounts only, with the recommended programs.
        self::assertSame(['programs' => ['/usr/bin/nmap']], $this->lastCall('intrusion.blacklist'));
        $ai = $this->lastCall('intrusion.configure');
        self::assertTrue($ai['enabled']);
        self::assertSame(['nv100' => ['log' => true, 'protect' => true]], $ai['accounts']);
        // The package's own pure-ftpd service, started by the install, may be replaced while it has no accounts.
        self::assertSame(['replace_unused_stock' => true], $this->lastCall('ftp.configure'));
        self::assertSame(['confirm_edit_package_config' => true], $this->lastCall('dns.configure'));
        self::assertSame(['maxmemory_mb' => 256, 'policy' => 'allkeys-lru'], $this->lastCall('redis.configure'));
        self::assertSame([['unit' => 'postfix.service', 'op' => 'start'], ['unit' => 'redis-server.service', 'op' => 'enable']], $this->bodies('services.control'));
        self::assertSame(['ports' => [['port' => '80', 'proto' => 'tcp'], ['port' => '443', 'proto' => 'tcp']], 'comment' => 'Web'], $this->lastCall('firewall.allow_ports'));
        // Guarded changes are kept once the critical ports are open.
        self::assertSame([['id' => 'aaaabbbbcccc'], ['id' => 'ddddeeeeffff']], $this->bodies('security.confirm'));
        self::assertSame(0, $this->calls('security.undo'));
        self::assertTrue($this->lastCall('firewall.protection_set')['invalid']);
        self::assertSame(['enabled' => true], $this->lastCall('hardening.smtp'));
        self::assertSame(['enabled' => true], $this->lastCall('security.auto_updates'));
        self::assertSame(['sshd', 'recidive', 'nginx-http-auth', 'nginx-botsearch', 'nginx-limit-req'], $this->lastCall('fail2ban.configure')['jails']);

        // The recommended security settings are on, once.
        self::assertSame(['restricted' => true, 'users' => []], $this->lastCall('hardening.compilers'));
        self::assertTrue($this->lastCall('hardening.egress')['metadata_blocked']);
        self::assertSame(['enabled' => true], $this->lastCall('hardening.forkbomb'));
        self::assertSame(['enabled' => false], $this->lastCall('hardening.traceroute'), 'traceroute is disabled for users');
        self::assertSame(['60', '10', '5'], array_map('strval', [$this->lastCall('fail2ban.configure')['ban_minutes'], $this->lastCall('fail2ban.configure')['find_minutes'], $this->lastCall('fail2ban.configure')['max_retry']]));
        $conf = $this->app->container->get(SettingsService::class);
        self::assertSame(7, $conf->int('av_scan_days'));
        self::assertTrue($conf->bool('av_quarantine'));
        self::assertTrue($conf->bool('hulk_enabled'));
        self::assertSame(5, $conf->int('hulk_user_max'));
        self::assertTrue($conf->bool('security_defaults_applied'));
        self::assertStringContainsString('ModSecurity (The Nginx connector is not installed yet)', self::byStepDetail($res, 'security_defaults'));

        $db = $this->app->container->get(Connection::class);
        self::assertSame(['Starter', 'Business', 'Pro', 'Email only'], array_column($db->fetchAll('SELECT name FROM plans ORDER BY id'), 'name'));
        self::assertSame('Email only', $db->scalar('SELECT l.name FROM plans p JOIN feature_lists l ON l.id = p.feature_list_id WHERE p.name = ?', ['Email only']));
        self::assertSame(['ssh'], array_column($db->fetchAll("SELECT feature FROM feature_list_disabled d JOIN feature_lists l ON l.id = d.list_id WHERE l.name = 'Hosting'"), 'feature'));
        $sched = $db->fetchAll('SELECT kind, all_sites, frequency, weekday, retention FROM backup_schedules ORDER BY id');
        self::assertSame([['kind' => 'site', 'all_sites' => 1, 'frequency' => 'weekly', 'weekday' => 0, 'retention' => 4], ['kind' => 'server', 'all_sites' => 0, 'frequency' => 'weekly', 'weekday' => 0, 'retention' => 4]], $sched);

        $settings = $this->app->container->get(SettingsService::class);
        self::assertSame(implode(',', ServerSetupService::PROFILES['full']), $settings->string('components_expected'));
        $last = $this->service()->last();
        self::assertSame('full', $last['profile']);
        self::assertNotNull($last['finished_at']);
        self::assertSame('ok', $last['steps']['plans']['status']);
        self::assertSame(['8.3', '8.4'], json_decode($settings->string('php_profile'), true)['versions']);
    }

    public function testADesktopKeepsItsOwnSecurityAndPackageSettings(): void
    {
        $this->agent->succeed('server.graphical', ['desktop' => true, 'display_manager' => 'gdm.service']);
        $res = self::byStep($this->service()->run('full', ['hostname' => 'server.example.com']));
        foreach (['hardening', 'security_defaults', 'auto_updates', 'firewall', 'ports', 'protection', 'intrusion'] as $step) {
            self::assertSame('skip', $res[$step], $step . ' is left alone on a desktop');
        }
        self::assertSame(0, $this->calls('hardening.forkbomb'));
        self::assertSame(0, $this->calls('security.fix_kernel'));
        self::assertSame(0, $this->calls('security.auto_updates'));
        self::assertFalse($this->app->container->get(SettingsService::class)->bool('security_defaults_applied'));
    }

    public function testRunningAgainKeepsWhatExists(): void
    {
        $this->service()->run('full', ['hostname' => 'server.example.com']);
        $db = $this->app->container->get(Connection::class);
        $db->run("UPDATE plans SET max_websites = 9 WHERE name = 'Starter'");
        $res = self::byStep($this->service()->run('full', ['hostname' => 'server.example.com']));
        self::assertSame('skip', $res['plans']);
        self::assertSame('skip', $res['backups']);
        self::assertSame('skip', $res['security_defaults'], 'security settings an administrator changed are not set again');
        self::assertSame(4, (int) $db->scalar('SELECT COUNT(*) FROM plans'));
        self::assertSame(9, (int) $db->scalar("SELECT max_websites FROM plans WHERE name = 'Starter'"), 'an edited plan is left alone');
        self::assertSame(2, (int) $db->scalar('SELECT COUNT(*) FROM backup_schedules'));
    }

    public function testFirewallChangeIsUndoneWhenACriticalPortWouldClose(): void
    {
        $this->agent->succeed('firewall.status', ['installed' => true, 'active' => true, 'required' => [['port' => '22', 'proto' => 'tcp', 'service' => 'SSH', 'critical' => true, 'open' => false]]]);
        $res = self::byStep($this->service()->run('full', ['hostname' => 'server.example.com', 'only' => ['ports', 'protection']]));
        self::assertSame(['ports' => 'fail', 'protection' => 'fail'], $res);
        self::assertSame(0, $this->calls('security.confirm'));
        self::assertSame([['id' => 'aaaabbbbcccc'], ['id' => 'ddddeeeeffff']], $this->bodies('security.undo'));
    }

    public function testFailedStepDoesNotStopTheOthers(): void
    {
        $this->agent->fail('mail.configure', 409, 'conflict', 'The mail packages are not complete.');
        $res = self::byStep($this->service()->run('full', ['hostname' => 'server.example.com']));
        self::assertSame('fail', $res['mail']);
        self::assertSame('ok', $res['dns']);
        self::assertSame('ok', $res['plans']);
        self::assertStringContainsString('not complete', $this->service()->last()['steps']['mail']['detail']);
    }

    /** The agent reports 0 for every score and delay before the spam filter and greylisting were ever set up (found on a real VPS). */
    public function testTheMailExtrasUseTheUsualValuesWhenNothingWasSavedYet(): void
    {
        $this->agent->succeed('mail.status', ['configured' => true, 'smtps' => false, 'spam_installed' => true, 'spam' => ['enabled' => false, 'add_header' => 0, 'reject' => 0], 'webmail' => ['installed' => false, 'enabled' => false]]);
        $this->agent->succeed('mail.greylist_get', ['config' => ['enabled' => false, 'deferral' => 0, 'resend' => 0, 'expire' => 0, 'trusted' => [], 'providers' => []]]);
        $res = $this->service()->run('full', ['hostname' => 'server.example.com'], static function (string $l): void {
        });
        $spam = $this->lastCall('mail.spam_configure');
        self::assertEquals([6.0, 15.0], [$spam['add_header'], $spam['reject']], json_encode($res));
        $grey = $this->lastCall('mail.greylist_set');
        self::assertSame([5, 240, 4320], [$grey['deferral'], $grey['resend'], $grey['expire']]);
        self::assertNotSame('fail', self::byStep($res)['mail_extras'] ?? 'ok', json_encode($res));
    }

    public function testMailNeedsAFullHostName(): void
    {
        $res = $this->service()->run('full', ['hostname' => '', 'only' => ['mail']]);
        if (str_contains((string) gethostname(), '.')) {
            self::assertSame('ok', $res[0]['status']);
        } else {
            self::assertSame('fail', $res[0]['status']);
            self::assertStringContainsString('--hostname', $res[0]['detail']);
            self::assertSame(0, $this->calls('mail.configure'));
        }
    }

    public function testMinimalProfileLeavesMailDnsFtpAndCachesAlone(): void
    {
        $res = self::byStep($this->service()->run('minimal'));
        foreach (['mail', 'dns', 'ftp', 'caches', 'protection'] as $s) {
            self::assertArrayNotHasKey($s, $res);
        }
        self::assertSame(0, $this->calls('packages.install'), 'mail, ClamAV and Memcached are not part of it');
        self::assertSame(['ports' => [['port' => '80', 'proto' => 'tcp'], ['port' => '443', 'proto' => 'tcp']], 'comment' => 'Web'], $this->lastCall('firewall.allow_ports'));
    }

    public function testThirdPartyRepositoryOnlyWhenAllowed(): void
    {
        $this->agent->succeed('php.available', ['8.1', '8.3']);
        $res = $this->service()->run('web', ['third_party_repos' => false, 'only' => ['php_repository', 'php']]);
        self::assertSame('skip', $res[0]['status']);
        self::assertStringContainsString('--no-third-party-repos', $res[0]['detail']);
        self::assertSame(0, $this->calls('php.repository.enable'));
        self::assertSame(['8.3'], $this->lastCall('php.profile_apply')['versions'], 'only the offered versions');

        $res = $this->service()->run('web', ['only' => ['php_repository']]);
        self::assertSame('ok', $res[0]['status']);
        self::assertSame(1, $this->calls('php.repository.enable'));
    }

    public function testInvalidOptionsAreRefused(): void
    {
        foreach ([['huge', []], ['full', ['hostname' => 'not a host']], ['full', ['php' => ['latest']]]] as [$p, $o]) {
            try {
                $this->service()->run($p, $o);
                self::fail('accepted ' . json_encode([$p, $o]));
            } catch (\NimVor\Support\ValidationException) {
                self::assertSame(0, count($this->agent->requests));
            }
        }
    }

    /** @param array<string, mixed> $db */
    private function monitoringStep(array $db = ['available' => true, 'enabled' => false, 'users' => []]): array
    {
        $this->agent->succeed('sites.fpm_status', ['enabled' => false, 'php_sites' => 0, 'with_status' => 0]);
        $this->agent->succeed('sites.fpm_status_set', ['enabled' => true, 'php_sites' => 0, 'with_status' => 0]);
        $this->agent->succeed('sites.timing', ['enabled' => false, 'sites' => 0, 'with_log' => 0]);
        $this->agent->succeed('sites.timing_set', ['enabled' => true, 'sites' => 0, 'with_log' => 0]);
        $this->agent->succeed('db.user_stats', $db);
        $this->agent->succeed('db.server_settings', ['changed' => ['userstat'], 'applied' => ['userstat'], 'restart_needed' => []]);
        $res = $this->service()->run('full', ['hostname' => 'server.example.com', 'only' => ['monitoring']]);
        return array_column($res, null, 'id')['monitoring'];
    }

    public function testResourceMonitoringIsSwitchedOnDuringSetup(): void
    {
        self::assertContains('monitoring', ServerSetupService::steps('full'));
        self::assertContains('monitoring', ServerSetupService::steps('web'));
        self::assertNotContains('monitoring', ServerSetupService::steps('minimal'));
        self::assertGreaterThan(array_search('services', ServerSetupService::steps('full'), true), array_search('monitoring', ServerSetupService::steps('full'), true), 'after the services are running');
        $step = $this->monitoringStep();
        self::assertSame('ok', $step['status'], $step['detail']);
        self::assertTrue($this->bodies('sites.fpm_status_set')[0]['enabled']);
        self::assertTrue($this->bodies('sites.timing_set')[0]['enabled']);
        self::assertEquals(['userstat' => 'ON'], (array) $this->bodies('db.server_settings')[0]['settings']);
        self::assertStringContainsString('PHP-FPM status', $step['detail']);
        self::assertStringContainsString('Database activity', $step['detail']);
    }

    public function testAMonitoringSwitchThatCannotBeTurnedOnIsReportedNotAFailure(): void
    {
        // MySQL: no per-user statistics. The other two are still switched on.
        $step = $this->monitoringStep(['available' => false, 'enabled' => false, 'users' => []]);
        self::assertSame('skip', $step['status']);
        self::assertStringContainsString('Database activity: not available', $step['detail']);
        self::assertStringContainsString('Resource usage → Settings', $step['detail']);
        self::assertCount(1, $this->bodies('sites.fpm_status_set'));
        self::assertSame([], $this->bodies('db.server_settings'), 'nothing is written for a server without the setting');
    }

    public function testASwitchThatIsAlreadyOnIsLeftAlone(): void
    {
        $this->agent->succeed('sites.fpm_status', ['enabled' => true, 'php_sites' => 1, 'with_status' => 1]);
        $this->agent->succeed('sites.timing', ['enabled' => true, 'sites' => 1, 'with_log' => 1]);
        $this->agent->succeed('db.user_stats', ['available' => true, 'enabled' => true, 'users' => []]);
        $step = array_column($this->service()->run('full', ['hostname' => 'server.example.com', 'only' => ['monitoring']]), null, 'id')['monitoring'];
        self::assertSame('ok', $step['status']);
        self::assertSame([], $this->bodies('sites.fpm_status_set') + $this->bodies('sites.timing_set') + $this->bodies('db.server_settings'));
        self::assertStringContainsString('already on', $step['detail']);
    }
}
