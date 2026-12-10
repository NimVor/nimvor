<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Services\MonitoringService;
use NimVor\Tests\Support\HttpTestCase;

final class SecurityAndSystemTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
    }

    public function testOverviewListsTheSecuritySwitchesAndTogglesThem(): void
    {
        $this->agent->succeed('security.audit', []);
        $this->agent->succeed('ssh.logins', ['available' => false]);
        $this->agent->succeed('fail2ban.status', ['installed' => true, 'running' => true, 'jails' => [['name' => 'sshd']]]);
        $this->agent->succeed('hardening.status', ['smtp' => ['enabled' => true, 'available' => true], 'compilers' => ['restricted' => false], 'egress' => ['metadata_blocked' => true, 'available' => true], 'forkbomb' => ['enabled' => false], 'traceroute' => ['enabled' => true, 'programs' => [['path' => '/usr/bin/traceroute']]]]);
        $this->agent->succeed('modsec.status', ['module_loaded' => false, 'active' => false]);
        $page = $this->request('GET', '/security')->body();
        foreach (['Malware scans', 'Brute-force protection (fail2ban)', 'Compiler access', 'SMTP restrictions', 'Outgoing connections', 'Brute Force Protection', 'Shell Fork Bomb Protection', 'Traceroute', 'ModSecurity', 'The Nginx connector is not installed yet.'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringContainsString('name="item" value="forkbomb"', $page);

        $this->agent->succeed('hardening.forkbomb', ['enabled' => true]);
        $this->post('/security/defaults', ['item' => 'forkbomb', 'op' => 'enable']);
        self::assertSame(['enabled' => true], $this->lastCall('hardening.forkbomb'));
        // "Traceroute on" means disabled for users.
        $this->agent->succeed('hardening.traceroute', ['enabled' => false]);
        $this->post('/security/defaults', ['item' => 'traceroute', 'op' => 'enable']);
        self::assertSame(['enabled' => false], $this->lastCall('hardening.traceroute'));
        // ModSecurity cannot be switched on before its connector exists.
        $this->post('/security/defaults', ['item' => 'modsec', 'op' => 'enable']);
        self::assertSame(0, $this->calls('modsec.configure'));
        self::assertStringContainsString('not installed', (string) $this->flash('error'));
    }

    public function testPanelPortRuleHasNoDeleteButton(): void
    {
        $this->agent->succeed('security.pending', ['pending' => null]);
        $this->agent->succeed('firewall.status', ['installed' => true, 'active' => true, 'default_incoming' => 'deny', 'default_outgoing' => 'allow', 'rules' => [
            ['spec' => 'allow 8443/tcp', 'action' => 'allow', 'port' => '8443', 'proto' => 'tcp', 'protected' => 'NimVor panel (port 8443)'],
            ['spec' => 'allow 80/tcp', 'action' => 'allow', 'port' => '80', 'proto' => 'tcp'],
        ], 'ssh_port' => 22, 'ssh_allowed' => true]);
        $page = $this->request('GET', '/security/firewall')->body();
        self::assertStringContainsString('Delete the rule allow 80/tcp', $page);
        self::assertStringNotContainsString('Delete the rule allow 8443/tcp', $page);
        self::assertStringContainsString('Protected', $page);
        self::assertStringContainsString('>Panel<', $page);
    }

    public function testFirewallChangeMustBeConfirmed(): void
    {
        $pending = ['id' => 'abc123abc123', 'kind' => 'firewall', 'summary' => 'firewall: allow proto tcp port 8080', 'deadline' => gmdate('c', time() + 120)];
        $this->agent->succeed('firewall.status', ['installed' => true, 'active' => true, 'default_incoming' => 'deny', 'default_outgoing' => 'allow', 'rules' => [['spec' => 'allow 22/tcp', 'action' => 'allow', 'ssh' => true]], 'ssh_port' => 22, 'ssh_allowed' => true]);
        $this->agent->succeed('security.pending', ['pending' => null]);
        $this->agent->succeed('firewall.rule_add', ['changed' => true, 'pending' => $pending]);
        $page = $this->request('GET', '/security/firewall')->body();
        self::assertStringContainsString('allow 22/tcp', $page);
        self::assertStringNotContainsString('Unconfirmed change', $page);

        $this->post('/security/firewall/rules', ['action' => 'allow', 'port' => '8080', 'proto' => 'tcp', 'comment' => 'app']);
        self::assertSame(['action' => 'allow', 'port' => '8080', 'proto' => 'tcp', 'from' => '', 'comment' => 'app'], $this->lastCall('firewall.rule_add'));
        self::assertStringContainsString('confirm within 2 minutes', (string) $this->flash('success'));

        $this->agent->succeed('security.pending', ['pending' => $pending]);
        $page = $this->request('GET', '/security/firewall')->body();
        self::assertStringContainsString('Unconfirmed change', $page);
        self::assertStringContainsString('data-nim-countdown', $page);

        $this->agent->succeed('security.confirm', ['confirmed' => 'abc123abc123']);
        $res = $this->post('/security/confirm', ['id' => 'abc123abc123', 'return_to' => '/security/firewall']);
        self::assertSame('/security/firewall', $res->header('Location'));
        self::assertSame('abc123abc123', $this->lastCall('security.confirm')['id']);
        $res = $this->post('/security/confirm', ['id' => 'abc123abc123', 'return_to' => 'https://evil.example']);
        self::assertSame('/security', $res->header('Location'), 'open redirects are not followed');

        // Agent refusals (e.g. lockout protection) surface as friendly errors.
        $this->agent->fail('firewall.set_enabled', 409, 'conflict', 'No rule allows SSH (port 22). Add one first, or you would be locked out.');
        $this->post('/security/firewall/toggle', ['enabled' => '1']);
        self::assertStringContainsString('locked out', (string) $this->flash('error'));
    }

    // Rocky Linux 9: firewalld was already on, so the website ports were never
    // opened. Each listening service not allowed gets an Allow button.
    public function testAllowListedPortInOneClick(): void
    {
        $this->agent->succeed('security.pending', ['pending' => null]);
        $this->agent->succeed('firewall.status', ['installed' => true, 'active' => true, 'backend' => 'firewalld', 'rules' => [['spec' => 'service ssh', 'action' => 'allow', 'port' => 'ssh', 'ssh' => true]], 'ssh_port' => 22, 'ssh_allowed' => true, 'required' => [
            ['port' => '22', 'proto' => 'tcp', 'service' => 'SSH', 'critical' => true, 'open' => true],
            ['port' => '443', 'proto' => 'tcp', 'service' => 'Websites and webmail (HTTPS)', 'critical' => false, 'open' => false],
        ]]);
        $this->agent->succeed('firewall.rule_add', ['changed' => true, 'pending' => ['id' => 'aaaabbbbcccc', 'kind' => 'firewall', 'summary' => 'firewall: allow 443/tcp', 'deadline' => gmdate('c', time() + 120)]]);
        $page = $this->request('GET', '/security/firewall')->body();
        self::assertStringContainsString('aria-label="Allow 443/tcp"', $page);
        self::assertStringNotContainsString('aria-label="Allow 22/tcp"', $page, 'already allowed');
        self::assertStringContainsString('name="comment" value="Websites and webmail HTTPS"', $page);
        $this->post('/security/firewall/rules', ['action' => 'allow', 'port' => '443', 'proto' => 'tcp', 'from' => '', 'comment' => 'Websites and webmail HTTPS']);
        self::assertSame(['action' => 'allow', 'port' => '443', 'proto' => 'tcp', 'from' => '', 'comment' => 'Websites and webmail HTTPS'], $this->lastCall('firewall.rule_add'));
    }

    public function testFirewallProtection(): void
    {
        $this->agent->succeed('security.pending', ['pending' => null]);
        $this->agent->succeed('firewall.status', ['installed' => true, 'active' => true, 'rules' => [], 'ssh_port' => 22, 'ssh_allowed' => true]);
        $this->agent->succeed('firewall.protection', ['available' => true, 'active' => true,
            'config' => ['enabled' => true, 'invalid' => true, 'syn_rate' => 80, 'icmp_rate' => 0, 'conn_limits' => [['port' => 22, 'proto' => 'tcp', 'max' => 10]], 'port_flood' => [['port' => 53, 'proto' => 'udp', 'max' => 600]], 'exempt' => ['203.0.113.4']],
            'dropped' => ['syn' => 1234, 'conn:22' => 5]]);
        $page = $this->request('GET', '/security/firewall')->body();
        foreach (['id="fw-protect"', 'value="80"', 'value="22:10"', 'value="udp/53:600"', '203.0.113.4', 'SYN flood: 1,234', 'connections to port 22: 5'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }

        $pending = ['id' => 'feedfeedfeed', 'kind' => 'firewall', 'summary' => 'firewall protections: SYN flood 100/s', 'deadline' => gmdate('c', time() + 120)];
        $this->agent->succeed('firewall.protection_set', ['changed' => true, 'pending' => $pending]);
        $this->post('/security/firewall/protection', ['enabled' => '1', 'invalid' => '1', 'syn_rate' => '100', 'icmp_rate' => '', 'conn_limits' => '22:10, 443:150', 'port_flood' => 'tcp/22:20 udp/53:600', 'exempt' => '10.0.0.0/8', 'exempt_me' => '1']);
        $sent = $this->lastCall('firewall.protection_set');
        self::assertSame(['enabled' => true, 'invalid' => true, 'syn_rate' => 100, 'icmp_rate' => 0,
            'conn_limits' => [['port' => 22, 'proto' => 'tcp', 'max' => 10], ['port' => 443, 'proto' => 'tcp', 'max' => 150]],
            'port_flood' => [['port' => 22, 'proto' => 'tcp', 'max' => 20], ['port' => 53, 'proto' => 'udp', 'max' => 600]],
            'exempt' => ['10.0.0.0/8', $this->remoteIp]], $sent);
        self::assertStringContainsString('confirm within 2 minutes', (string) $this->flash('success'));

        // Bad input never reaches the agent.
        foreach ([['conn_limits' => '22'], ['conn_limits' => 'udp/53:5'], ['port_flood' => 'icmp/1:5'], ['port_flood' => 'tcp/70000:5'], ['syn_rate' => 'lots'], ['exempt' => '1.2.3.4; flush ruleset']] as $bad) {
            $this->post('/security/firewall/protection', $bad + ['enabled' => '1']);
            self::assertNotNull($this->flash('error'), json_encode($bad));
        }
        self::assertSame(1, $this->calls('firewall.protection_set'));
    }

    public function testTurningTheFirewallOnKeepsAccess(): void
    {
        $this->agent->succeed('security.pending', ['pending' => null]);
        $this->agent->succeed('firewall.status', ['installed' => true, 'active' => false, 'rules' => [], 'ssh_port' => 22, 'ssh_allowed' => false, 'required' => [
            ['port' => '22', 'proto' => 'tcp', 'service' => 'SSH', 'critical' => true, 'open' => false],
            ['port' => '8443', 'proto' => 'tcp', 'service' => 'NimVor panel (HTTPS)', 'critical' => true, 'open' => false],
            ['port' => '443', 'proto' => 'tcp', 'service' => 'Websites and webmail (HTTPS)', 'critical' => false, 'open' => false],
        ]]);
        $page = $this->request('GET', '/security/firewall')->body();
        foreach (['Ports NimVor keeps open', 'NimVor panel (HTTPS)', '8443', 'Opened when turned on', 'Turn on firewall', 'Always allow my address <code>192.0.2.10</code>', 'you have 2 minutes'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        $this->agent->succeed('firewall.set_enabled', ['changed' => true, 'pending' => ['id' => 'p1', 'summary' => 'firewall: enable', 'deadline' => gmdate('c', time() + 120)]]);
        $this->agent->succeed('hulk.sync', ['changed' => true]);
        $this->post('/security/firewall/toggle', ['enabled' => '1', 'allow_services' => '1', 'allow_me' => '1']);
        self::assertSame(['enabled' => true, 'allow_services' => true, 'allow_from' => '192.0.2.10'], $this->lastCall('firewall.set_enabled'));
        self::assertStringContainsString('192.0.2.10', $this->app->container->get(\NimVor\Services\SettingsService::class)->string('hulk_whitelist'), 'also whitelisted in brute force protection');
        // Without the options: only SSH and the panel (the agent always opens those).
        $this->post('/security/firewall/toggle', ['enabled' => '1', 'allow_services' => '0']);
        self::assertSame(['enabled' => true, 'allow_services' => false, 'allow_from' => ''], $this->lastCall('firewall.set_enabled'));
        // A loopback address (SSH tunnel) is never sent.
        $this->remoteIp = '127.0.0.1';
        $this->post('/security/firewall/toggle', ['enabled' => '1', 'allow_services' => '1', 'allow_me' => '1']);
        self::assertSame('', $this->lastCall('firewall.set_enabled')['allow_from']);
    }

    public function testOnlyAdministratorsManageSshKeys(): void
    {
        $this->seedUser('op', 'operator');
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('op');
        $this->agent->succeed('ssh.key_add', ['user' => 'root', 'key' => ['fingerprint' => 'x']]);
        $this->post('/security/ssh/keys/generate', ['user' => 'root', 'passphrase' => '', 'passphrase_confirmation' => '']);
        $this->post('/security/ssh/keys', ['user' => 'root', 'key' => 'ssh-ed25519 AAAA']);
        self::assertSame(0, $this->calls('ssh.key_add'));
    }

    /** The dashboard's service widget controls services over JSON. */
    public function testServiceControlAsJson(): void
    {
        $json = ['accept' => 'application/json', 'content-type' => 'application/json', 'x-csrf-token' => $this->app->container->get(\NimVor\Security\Csrf::class)->token()];
        $this->agent->succeed('services.control', ['ok' => true]);
        $res = $this->request('POST', '/services/control', [], $json, '{"unit":"nginx.service","op":"restart"}');
        self::assertSame(200, $res->status());
        self::assertSame(['success' => true, 'message' => 'Restart of nginx.service completed.'], json_decode($res->body(), true));
        self::assertSame(['unit' => 'nginx.service', 'op' => 'restart'], $this->lastCall('services.control'));
        $res = $this->request('POST', '/services/control', [], $json, '{"unit":"nginx.service; reboot","op":"restart"}');
        self::assertSame(422, $res->status());
        self::assertSame(1, $this->calls('services.control'));
        $this->agent->fail('services.control', 409, 'conflict', 'Unit not allowed');
        $res = $this->request('POST', '/services/control', [], $json, '{"unit":"nimvor-agent.service","op":"stop"}');
        self::assertSame(502, $res->status());
        self::assertStringContainsString('Unit not allowed', $res->body());
        // The widget has the controls only for users who may manage services.
        $this->agent->succeed('components.status', [['id' => 'web', 'name' => 'Web server', 'installed' => true, 'units' => ['nginx.service'], 'steps' => [['id' => 'running', 'status' => 'ok']]]]);
        self::assertStringContainsString('data-services-control="/services/control"', (string) json_decode($this->request('GET', '/dashboard/widgets/software')->body(), true)['html']);
    }

    public function testNginxRestartIsAnnouncedBecauseItCarriesThePanel(): void
    {
        $json = ['accept' => 'application/json', 'content-type' => 'application/json', 'x-csrf-token' => $this->app->container->get(\NimVor\Security\Csrf::class)->token()];
        $this->agent->succeed('services.control', ['unit' => 'nginx.service', 'op' => 'restart', 'scheduled' => true]);
        $res = $this->request('POST', '/services/control', [], $json, '{"unit":"nginx.service","op":"restart"}');
        self::assertSame(200, $res->status());
        $body = json_decode($res->body(), true);
        self::assertTrue($body['success']);
        self::assertStringContainsString('restarts in a few seconds', $body['message']);
    }

    public function testSshAndFail2ban(): void
    {
        $this->agent->succeed('security.pending', ['pending' => null]);
        $this->agent->succeed('ssh.status', ['effective' => ['port' => '22', 'permitrootlogin' => 'without-password', 'passwordauthentication' => 'yes', 'maxauthtries' => '6'], 'root_has_keys' => false, 'admins_with_keys' => [], 'managed_file' => '/etc/ssh/sshd_config.d/00-nimvor.conf']);
        self::assertStringContainsString('add a key before turning off passwords', $this->request('GET', '/security/ssh')->body());
        $this->agent->succeed('ssh.configure', ['changed' => true, 'pending' => ['id' => 'x', 'verified' => ['127.0.0.1:2222', '[::1]:2222'], 'cleanup' => ['the firewall rule for port 22']]]);
        $this->post('/security/ssh', ['port' => '2222', 'permit_root_login' => 'no', 'password_authentication' => '0', 'max_auth_tries' => '3']);
        $call = $this->lastCall('ssh.configure');
        self::assertSame(2222, $call['port']);
        self::assertFalse($call['password_authentication']);
        // The administrator is told what the server proved and what only a connection from outside can prove.
        $note = (string) $this->flash('success');
        self::assertStringContainsString('SSH answered on 127.0.0.1:2222, [::1]:2222', $note);
        self::assertStringContainsString('NEW SSH connection to this server on port 2222', $note);
        self::assertStringContainsString('When you confirm, the firewall rule for port 22 will be removed.', $note);

        // Administrator SSH keys: listed, added and removed (administrators
        // only, with a recently confirmed password), audited.
        $this->agent->succeed('ssh.keys', ['admins' => [
            ['user' => 'root', 'home' => '/root', 'keys' => []],
            ['user' => 'ops', 'home' => '/home/ops', 'keys' => [['type' => 'ssh-ed25519', 'bits' => 256, 'comment' => 'ops@<laptop>', 'fingerprint' => 'SHA256:abc']], 'other_lines' => 1],
        ]]);
        $page = $this->request('GET', '/security/ssh')->body();
        foreach (['Administrator SSH keys', 'ops@&lt;laptop&gt;', 'SHA256:abc', 'name="key"', '<option value="root">'] as $want) {
            self::assertStringContainsString($want, $page);
        }
        $this->agent->succeed('ssh.key_add', ['user' => 'root', 'key' => ['type' => 'ssh-ed25519', 'fingerprint' => 'SHA256:new', 'comment' => 'me']]);
        $this->post('/security/ssh/keys', ['user' => 'root', 'key' => "  ssh-ed25519 AAAA me\n"]);
        self::assertSame(['user' => 'root', 'key' => 'ssh-ed25519 AAAA me'], $this->lastCall('ssh.key_add'));
        self::assertStringContainsString('SHA256:new', (string) $this->flash('success'));
        $this->agent->succeed('ssh.key_remove', ['removed' => 'SHA256:abc']);
        $this->post('/security/ssh/keys/remove', ['user' => 'ops', 'fingerprint' => 'SHA256:abc']);
        self::assertSame(['user' => 'ops', 'fingerprint' => 'SHA256:abc'], $this->lastCall('ssh.key_remove'));
        $db = $this->app->container->get(\NimVor\Database\Connection::class);
        foreach (['ssh.key_add', 'ssh.key_remove'] as $a) {
            self::assertNotNull($db->scalar('SELECT id FROM audit_logs WHERE action = ?', [$a]), $a . ' audited');
        }
        // Generated in the panel: the public key is allowed, the private
        // key is shown once (not stored, logged or cached).
        $this->agent->succeed('ssh.key_add', ['user' => 'root', 'key' => ['type' => 'ssh-rsa', 'fingerprint' => 'SHA256:gen']]);
        $res = $this->post('/security/ssh/keys/generate', ['user' => 'root', 'comment' => 'office laptop;rm', 'passphrase' => 'correct horse 1', 'passphrase_confirmation' => 'correct horse 1']);
        self::assertSame(200, $res->status());
        self::assertStringContainsString('no-store', (string) $res->header('Cache-Control'));
        $body = $res->body();
        self::assertStringContainsString('-----BEGIN ENCRYPTED PRIVATE KEY-----', $body);
        self::assertStringContainsString('SHA256:gen', $body);
        $sent = $this->lastCall('ssh.key_add');
        self::assertSame('root', $sent['user']);
        self::assertMatchesRegularExpression('/^ssh-rsa AAAAB3NzaC1yc2E[A-Za-z0-9+\/=]+ office-laptop-rm$/', $sent['key']);
        self::assertStringNotContainsString('PRIVATE', (string) json_encode($this->agent->requests));
        preg_match('/-----BEGIN ENCRYPTED PRIVATE KEY-----.*?-----END ENCRYPTED PRIVATE KEY-----/s', html_entity_decode($body), $m);
        $logged = (string) json_encode($db->fetchAll("SELECT * FROM audit_logs WHERE action = 'ssh.key_generate'"));
        self::assertStringContainsString('SHA256:gen', $logged);
        self::assertStringNotContainsString('PRIVATE', $logged);
        self::assertStringNotContainsString('correct horse', $logged);
        self::assertNull($this->flash('success'));
        if (is_executable('/usr/bin/ssh-keygen')) {
            $f = tempnam(sys_get_temp_dir(), 'k');
            file_put_contents($f, $m[0] . "\n");
            chmod($f, 0600);
            exec('/usr/bin/ssh-keygen -y -P ' . escapeshellarg('correct horse 1') . ' -f ' . escapeshellarg($f) . ' 2>&1', $out, $rc);
            self::assertSame(0, $rc, implode("\n", $out));
            self::assertSame(implode(' ', array_slice(explode(' ', $sent['key']), 0, 2)), trim($out[0]));
            exec('/usr/bin/ssh-keygen -y -P wrong -f ' . escapeshellarg($f) . ' 2>&1', $out2, $rc2);
            self::assertNotSame(0, $rc2, 'the private key must need its passphrase');
            unlink($f);
        }
        $calls = $this->calls('ssh.key_add');
        $this->post('/security/ssh/keys/generate', ['user' => 'root', 'passphrase' => 'abcdefgh1', 'passphrase_confirmation' => 'different1']);
        $this->post('/security/ssh/keys/generate', ['user' => 'root', 'passphrase' => 'short', 'passphrase_confirmation' => 'short']);
        self::assertSame($calls, $this->calls('ssh.key_add'), 'mismatching or short passphrases are refused');

        // An expired password confirmation: asked again, nothing sent.
        $before = $this->calls('ssh.key_add');
        $this->session->set('_auth_confirmed_at', time() - 3600);
        $res = $this->post('/security/ssh/keys', ['user' => 'root', 'key' => 'ssh-ed25519 AAAA me']);
        self::assertStringStartsWith('/confirm-password', (string) $res->header('Location'));
        self::assertSame($before, $this->calls('ssh.key_add'));

        $this->agent->succeed('fail2ban.status', ['installed' => true, 'running' => true, 'jails' => [['name' => 'sshd', 'currently_banned' => 1, 'total_banned' => 3, 'currently_failed' => 0, 'banned_ips' => ['203.0.113.9']]], 'managed_config' => '']);
        self::assertStringContainsString('203.0.113.9', $this->request('GET', '/security/fail2ban')->body());
        $this->agent->succeed('fail2ban.configure', ['ok' => true]);
        $this->post('/security/fail2ban', ['jails' => ['sshd', 'recidive'], 'ban_minutes' => '60', 'find_minutes' => '10', 'max_retry' => '5', 'ignore' => "198.51.100.1, 10.0.0.0/8"]);
        self::assertSame(['198.51.100.1', '10.0.0.0/8'], $this->lastCall('fail2ban.configure')['ignore']);
        $this->agent->succeed('fail2ban.unban', ['unbanned' => 'x']);
        $before = $this->calls('fail2ban.unban');
        $this->post('/security/fail2ban/unban', ['jail' => 'sshd', 'ip' => 'nope']);
        self::assertSame($before, $this->calls('fail2ban.unban'));
    }

    public function testPackagesAndServerSettings(): void
    {
        $this->agent->succeed('packages.list', [
            ['name' => 'fail2ban', 'description' => 'Brute-force protection', 'installed' => false],
            // Detected by what it does, not only by the package.
            ['name' => 'libnginx-mod-brotli', 'description' => 'Brotli', 'installed' => true, 'version' => '', 'state' => 'functional', 'source' => 'other'],
            ['name' => 'libnginx-mod-http-modsecurity', 'description' => 'ModSecurity', 'installed' => true, 'version' => '1.0.3', 'state' => 'installed', 'source' => 'package', 'reason' => 'Nginx does not load it.'],
        ]);
        $this->agent->succeed('packages.updates', ['updates' => [['name' => 'openssl', 'current' => '1', 'new' => '2', 'security' => true]], 'count' => 1, 'security' => 1]);
        $page = $this->request('GET', '/packages')->body();
        self::assertStringContainsString('without the package (built or installed by hand)', $page);
        self::assertStringContainsString('Installed, not usable', $page);
        self::assertStringContainsString('Nginx does not load it.', $page);
        self::assertStringContainsString('openssl', $page);
        self::assertStringContainsString('Install all updates', $page);
        self::assertStringNotContainsString('Package problems', $page);

        // Broken package state: repair (nothing removed), duplicates only
        // on their own confirmation.
        $this->agent->succeed('packages.health', ['checked' => true, 'repairable' => true, 'duplicates' => true, 'problems' => [
            ['kind' => 'failed_script', 'package' => 'php82-php-fpm', 'detail' => 'its POSTIN script failed', 'automatic' => true],
            ['kind' => 'duplicate', 'package' => 'kernel-tools-5.14.0-570', 'detail' => 'is a duplicate with <b>x</b>', 'automatic' => false],
        ]]);
        $page = $this->request('GET', '/packages')->body();
        self::assertStringContainsString('Package problems', $page);
        self::assertStringContainsString('install script failed', $page);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $page);
        self::assertStringContainsString('Remove duplicates', $page);
        $this->agent->succeed('packages.repair', ['job_id' => '3333333333333333']);
        $this->post('/packages/repair');
        self::assertSame(['remove_duplicates' => false], $this->lastCall('packages.repair'));
        self::assertStringContainsString('added to the installation queue', (string) $this->flash('success'));
        // The first repair has finished; the next task starts, and later ones wait for it.
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->post('/packages/repair', ['remove_duplicates' => '1']);
        $this->agent->fail('jobs.get', 500, 'internal', 'still running');
        self::assertSame(['remove_duplicates' => true], $this->lastCall('packages.repair'));

        $this->agent->succeed('packages.install', ['job_id' => '1111111111111111']);
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->post('/packages/install', ['name' => 'fail2ban']);
        $this->agent->fail('jobs.get', 500, 'internal', 'still running');
        self::assertStringContainsString('added to the installation queue', (string) $this->flash('success'));
        self::assertSame(['name' => 'fail2ban'], $this->lastCall('packages.install'));

        // The installation queue: JSON, no redirect; the task waits behind the one running, and a refused name shows as a failed task.
        $json = ['accept' => 'application/json', 'content-type' => 'application/json', 'x-csrf-token' => $this->app->container->get(\NimVor\Security\Csrf::class)->token()];
        $res = $this->request('POST', '/packages/install', [], $json, '{"name":"nginx"}');
        self::assertSame(200, $res->status());
        $body = json_decode($res->body(), true);
        self::assertTrue($body['success']);
        self::assertTrue($body['queued']);
        self::assertSame('nginx', $body['name']);
        self::assertSame(1, $this->calls('packages.install'), 'the second install waits for the first');
        $res = $this->request('GET', '/packages', [], ['accept' => 'application/json']);
        self::assertSame('fail2ban', json_decode($res->body(), true)['packages'][0]['name']);
        self::assertSame(419, $this->request('POST', '/packages/install', [], ['accept' => 'application/json', 'content-type' => 'application/json'], '{"name":"fail2ban"}')->status(), 'no CSRF token');

        $this->agent->succeed('server.reboot', ['in_minutes' => 5]);
        $this->post('/server/reboot', ['confirm' => 'web1', 'minutes' => '5']);
        self::assertSame(['confirm' => 'web1', 'minutes' => 5], $this->lastCall('server.reboot'));

        // Customers cannot reach server administration.
        $this->seedUser('cust', 'customer');
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('cust');
        foreach (['/packages', '/security', '/monitoring'] as $p) {
            self::assertSame(403, $this->request('GET', $p)->status(), $p);
        }
        $before = $this->calls('packages.install');
        self::assertSame(403, $this->request('POST', '/packages/install', [], ['accept' => 'application/json', 'content-type' => 'application/json', 'x-csrf-token' => $this->app->container->get(\NimVor\Security\Csrf::class)->token()], '{"name":"fail2ban"}')->status());
        self::assertSame($before, $this->calls('packages.install'));
        self::assertSame(403, $this->post('/server/reboot', ['confirm' => 'web1'])->status());
    }

    public function testMonitoringAlertsOpenNotifyAndResolve(): void
    {
        $metrics = static fn (float $disk): array => ['cpu_percent' => 12.5, 'memory' => ['used_percent' => 40], 'load' => ['load1' => 0.3], 'disks' => [['mount_point' => '/', 'used_percent' => $disk]], 'network' => [['rx_bytes_per_sec' => 100, 'tx_bytes_per_sec' => 50]]];
        $this->agent->succeed('system.info', ['system' => ['cpu' => ['cores' => 2]]]);
        $this->agent->succeed('system.metrics', $metrics(95));
        $this->agent->succeed('services.status', [['unit' => 'nginx.service', 'active_state' => 'failed', 'unit_file_state' => 'enabled'], ['unit' => 'redis-server.service', 'active_state' => 'inactive', 'unit_file_state' => 'disabled']]);
        $this->agent->succeed('discovery.certificates', [['name' => 'shop.test', 'certificate' => ['days_remaining' => 5]]]);
        $this->post('/settings', ['alert_webhook_url' => 'https://hooks.example.com/abc']);
        $mailer = new \NimVor\Tests\Support\ArrayMailer();
        $this->app->container->instance(\NimVor\Mail\Mailer::class, $mailer);
        $this->post('/settings/mail', ['host' => 'smtp.example.com', 'port' => '465', 'encryption' => 'tls', 'from' => 'panel@example.com', 'alert_to' => 'ops@example.com']);
        self::assertStringContainsString('saved', (string) $this->flash('success'));
        $mon = $this->app->container->get(MonitoringService::class);
        $sent = [];
        $mon->sender = function (string $url, string $body) use (&$sent): bool {
            $sent[] = [$url, json_decode($body, true)['text']];
            return true;
        };
        $now = time();
        $mon->run($now);
        $db = $this->app->container->get(Connection::class);
        $open = array_column($db->fetchAll('SELECT rule FROM alerts WHERE resolved_at IS NULL'), 'rule');
        sort($open);
        self::assertSame(['certificate', 'disk', 'service'], $open, 'disabled services do not alert');
        self::assertCount(3, $sent);
        self::assertSame('https://hooks.example.com/abc', $sent[0][0]);
        self::assertCount(3, $mailer->sent, 'alerts are emailed too');
        self::assertSame(['ops@example.com'], $mailer->sent[0]['to']);

        $mon->run($now + 300);
        self::assertCount(3, $sent, "no repeat notifications while firing: " . json_encode($sent));

        $this->agent->succeed('system.metrics', $metrics(50));
        $mon->run($now + 600);
        self::assertStringContainsString('Resolved', $sent[3][1]);
        self::assertSame(1, (int) $db->scalar("SELECT COUNT(*) FROM alerts WHERE rule = 'disk' AND resolved_at IS NOT NULL"));

        self::assertCount(3, $mon->series(3600, 120, $now + 700));
        self::assertStringContainsString('Not enough data', $this->request('GET', '/monitoring')->body());
        foreach ([1, 2, 3] as $h) {
            $db->run('INSERT INTO metric_samples (taken_at, cpu, mem, disk, load1) VALUES (?, 10, 20, 30, 0.5)', [time() - $h * 3600]);
        }
        $page = $this->request('GET', '/monitoring')->body();
        self::assertStringContainsString('<svg', $page);
        self::assertStringContainsString('nginx.service is failed', $page);
        self::assertStringContainsString('active alert', $this->request('GET', '/')->body());

        $this->agent->down = true;
        $mon->run($now + 900);
        self::assertStringContainsString('agent is not reachable', end($sent)[1]);
        self::assertSame(1, (int) $db->scalar("SELECT COUNT(*) FROM alerts WHERE rule = 'service' AND resolved_at IS NULL"), 'unmeasured alerts stay open');
    }

    public function testUrlSettings(): void
    {
        foreach (['javascript:alert(1)', 'http://example.com/x', 'ftp://x', 'https://a b'] as $bad) {
            $this->post('/settings', ['panel_url' => $bad]);
            self::assertArrayHasKey('panel_url', (array) $this->flash('errors'), $bad);
        }
        $this->post('/settings', ['panel_url' => 'https://panel.example.com/']);
        $this->post('/settings', ['alert_webhook_url' => '']);
        self::assertSame('https://panel.example.com', $this->app->container->get(\NimVor\Services\SettingsService::class)->string('panel_url'));
    }
}
