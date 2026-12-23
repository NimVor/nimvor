<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Tests\Support\HttpTestCase;

final class LocalCaTest extends HttpTestCase
{
    private const KEY = "-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg\n-----END PRIVATE KEY-----";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('res', 'reseller');
        $this->seedUser('cust', 'customer');
    }

    /** @return array<string, mixed> */
    private function caStatus(bool $exists, string $trust = 'not_installed'): array
    {
        $s = [
            'exists' => $exists,
            'os' => ['id' => 'rocky', 'family' => 'rhel', 'arch' => 'aarch64'],
            'trust' => ['state' => $trust, 'trusted' => $trust === 'trusted', 'managed' => $trust === 'trusted', 'mechanism' => 'p11-kit (update-ca-trust)', 'anchor_file' => '/etc/pki/ca-trust/source/anchors/nimvor-local-ca.crt', 'command' => 'update-ca-trust', 'message' => 'Trust message.'],
            'manual' => [['target' => 'Firefox', 'steps' => ['Import it under Authorities.']], ['target' => 'Windows', 'steps' => ['Install it.']]],
            'leaf_key_types' => ['ecdsa256', 'rsa2048'], 'ca_key_types' => ['ecdsa256', 'ecdsa384', 'rsa3072'], 'default_domains' => ['localhost', 'test'],
            'certificates' => [],
        ];
        if ($exists) {
            $s['ca'] = ['subject' => 'NimVor Local CA AB12CD', 'fingerprint' => 'AA:BB:CC', 'not_before' => '2026-09-01T00:00:00Z', 'not_after' => '2036-09-01T00:00:00Z', 'days_left' => 3500, 'status' => 'valid', 'key_type' => 'ecdsa256', 'unrestricted' => false, 'permitted_domains' => ['localhost', 'test'], 'imported' => false];
            $s['certificates'] = [
                ['id' => 'project.test-20260901120000', 'names' => ['project.test', '127.0.0.1'], 'status' => 'valid', 'days_left' => 300, 'not_after' => '2027-09-01T12:00:00Z'],
                ['id' => 'old.test-20260801120000', 'names' => ['old.test'], 'status' => 'revoked', 'days_left' => 100, 'not_after' => '2027-01-01T12:00:00Z'],
            ];
        }
        return $s;
    }

    public function testPageWithoutCaOffersCreateAndImport(): void
    {
        $this->login('admin');
        $this->agent->succeed('localca.status', $this->caStatus(false));
        $page = $this->request('GET', '/ssl/local')->body();
        foreach (['Create a local CA', 'Import an existing CA', 'Local CA', 'never presented as trusted', 'No name limits'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringNotContainsString('Download CA certificate', $page);
    }

    public function testPageWithCaShowsTrustStateCertificatesAndManualSteps(): void
    {
        $this->login('admin');
        $this->agent->succeed('localca.status', $this->caStatus(true));
        $page = $this->request('GET', '/ssl/local')->body();
        foreach (['NimVor Local CA AB12CD', 'AA:BB:CC', 'Not trusted yet', 'rocky (rhel, aarch64)', '/etc/pki/ca-trust/source/anchors/nimvor-local-ca.crt', 'Firefox', 'Windows', 'project.test, 127.0.0.1', 'Revoked', 'Trust on this server'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringNotContainsString('BEGIN PRIVATE KEY', $page);

        $this->agent->succeed('localca.status', $this->caStatus(true, 'trusted'));
        $page = $this->request('GET', '/ssl/local')->body();
        self::assertStringContainsString('Trusted by this server', $page);
        self::assertStringContainsString('Remove from this server', $page);
    }

    public function testNeverTrustedWithoutVerification(): void
    {
        $this->login('admin');
        $this->agent->succeed('localca.status', $this->caStatus(true, 'installed_unverified'));
        $page = $this->request('GET', '/ssl/local')->body();
        self::assertStringContainsString('Added, not verified', $page);
        self::assertStringNotContainsString('Trusted by this server', $page);
    }

    public function testOnlyAdministratorsUseIt(): void
    {
        $this->agent->succeed('localca.status', $this->caStatus(true));
        foreach (['res', 'cust'] as $who) {
            $this->login($who);
            self::assertContains($this->request('GET', '/ssl/local')->status(), [302, 403], $who);
            $res = $this->post('/ssl/local/create', []);
            self::assertContains($res->status(), [302, 403], $who);
        }
        self::assertNull($this->lastCallOrNull('localca.create'));
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    public function testCreateSendsChoicesAndAudits(): void
    {
        $this->login('admin');
        $this->agent->succeed('localca.create', $this->caStatus(true));
        $this->post('/ssl/local/create', ['key_type' => 'ecdsa384', 'days' => '365', 'permitted' => 'Test, Lan  home.arpa']);
        $call = $this->lastCall('localca.create');
        self::assertSame(['ecdsa384', 365, false, ['test', 'lan', 'home.arpa']], [$call['key_type'], $call['days'], $call['unrestricted'], $call['permitted_domains']]);
        self::assertNotEmpty($this->flash('success'));
        $db = $this->app->container->get(Connection::class);
        self::assertSame('success', $db->scalar("SELECT result FROM audit_logs WHERE action = 'localca.create'"));
    }

    public function testTrustNeedsConfirmationThenSendsIt(): void
    {
        $this->login('admin');
        $this->post('/ssl/local/trust', []);
        self::assertNotEmpty($this->flash('error'));
        self::assertNull($this->lastCallOrNull('localca.trust_install'));
        $this->agent->succeed('localca.trust_install', ['trust' => ['state' => 'trusted']]);
        $this->post('/ssl/local/trust', ['confirm' => '1']);
        self::assertTrue($this->lastCall('localca.trust_install')['confirm']);
        self::assertStringContainsString('verified', (string) $this->flash('success'));
    }

    public function testTrustFailureIsShownNotHidden(): void
    {
        $this->login('admin');
        $this->agent->fail('localca.trust_install', 409, 'failed', 'The CA was added, but the system bundle does not contain it, so it is not trusted. Nothing was changed.');
        $this->post('/ssl/local/trust', ['confirm' => '1']);
        self::assertStringContainsString('not trusted', (string) $this->flash('error'));
        self::assertEmpty($this->flash('success'));
        $db = $this->app->container->get(Connection::class);
        self::assertSame('failure', $db->scalar("SELECT result FROM audit_logs WHERE action = 'localca.trust_install'"));
    }

    public function testRotateAndDestroyNeedTypedConfirmation(): void
    {
        $this->login('admin');
        $this->post('/ssl/local/rotate', ['confirm' => 'yes']);
        $this->post('/ssl/local/destroy', ['confirm' => 'yes']);
        self::assertNull($this->lastCallOrNull('localca.rotate'));
        self::assertNull($this->lastCallOrNull('localca.destroy'));
        $this->agent->succeed('localca.rotate', ['reissued' => ['a'], 'skipped' => ['b']]);
        $this->post('/ssl/local/rotate', ['confirm' => 'rotate']);
        self::assertStringContainsString('Not reissued', (string) $this->flash('success'));
        $this->agent->succeed('localca.destroy', ['deleted' => true]);
        $this->post('/ssl/local/destroy', ['confirm' => 'delete']);
        self::assertSame('delete', $this->lastCall('localca.destroy')['confirm']);
    }

    public function testImportedKeyIsNeverLoggedOrFlashed(): void
    {
        $this->login('admin');
        $this->agent->fail('localca.import', 422, 'invalid_params', 'The private key does not belong to that certificate.');
        $this->post('/ssl/local/import', ['certificate' => "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----", 'key' => self::KEY, 'replace' => '1']);
        self::assertSame(self::KEY, $this->lastCall('localca.import')['key']);
        self::assertStringNotContainsString('MIGHAgEAMBMG', (string) json_encode($this->flash('error')));
        $db = $this->app->container->get(Connection::class);
        $rows = $db->fetchAll('SELECT * FROM audit_logs');
        self::assertNotSame([], $rows);
        self::assertStringNotContainsString('MIGHAgEAMBMG', (string) json_encode($rows));
        self::assertStringNotContainsString('PRIVATE KEY', (string) json_encode($rows));
    }

    public function testIssueSplitsNamesAndOfferedDownloads(): void
    {
        $this->login('admin');
        $this->agent->succeed('localca.issue', ['id' => 'project.test-20260901120000']);
        $this->post('/ssl/local/issue', ['names' => "Project.test, api.project.test\n*.shop.test 127.0.0.1", 'days' => '90', 'key_type' => 'rsa2048', 'label' => 'dev']);
        $call = $this->lastCall('localca.issue');
        self::assertSame(['project.test', 'api.project.test', '*.shop.test', '127.0.0.1'], $call['names']);
        self::assertSame([90, 'rsa2048'], [$call['days'], $call['key_type']]);

        $this->agent->succeed('localca.export', ['certificate' => "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n", 'fingerprint' => 'AA']);
        $dl = $this->request('GET', '/ssl/local/download', query: ['what' => 'ca']);
        self::assertStringContainsString('nimvor-local-ca.crt', (string) $dl->header('Content-Disposition'));
        self::assertStringContainsString('BEGIN CERTIFICATE', $dl->body());
        self::assertStringNotContainsString('PRIVATE KEY', $dl->body());

        $this->agent->succeed('localca.cert', ['certificate' => 'CERT', 'chain' => 'CERT+CA']);
        $dl = $this->request('GET', '/ssl/local/download', query: ['what' => 'chain', 'id' => '../etc/passwd']);
        self::assertStringContainsString('.._etc_passwd.fullchain.pem', (string) $dl->header('Content-Disposition'));
        self::assertStringContainsString('CERT+CA', $dl->body());
    }

    public function testRenewRevokeDeletePassTheId(): void
    {
        $this->login('admin');
        foreach (['renew' => 'localca.renew', 'revoke' => 'localca.revoke', 'delete' => 'localca.cert_delete'] as $route => $action) {
            $this->agent->succeed($action, ['ok' => true]);
            $this->post('/ssl/local/' . $route, ['id' => 'x.test-20260901120000']);
            self::assertSame('x.test-20260901120000', $this->lastCall($action)['id'], $route);
        }
    }
}
