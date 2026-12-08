<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Core\Request;
use NimVorSite\Core\Response;
use NimVorSite\Tests\Support\SiteTestCase;

/**
 * The registration and confirmation lifecycle of opt-in telemetry: register, get a token, send the first authenticated heartbeat,
 * and only then count as an installation. Also what protects the endpoint from automated registrations, what is kept about senders
 * and for how long, and what the daily maintenance removes.
 */
final class TelemetryLifecycleTest extends SiteTestCase
{
    private const UUID = '3f2b8c1e-5a47-4d0e-9b1c-7a6d2e4f8091';

    private static function id(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** @param array<string, mixed> $body */
    private function send(string $endpoint, array $body, ?string $token = null, ?string $ip = null): Response
    {
        $server = ['REMOTE_ADDR' => $ip ?? $this->ip, 'CONTENT_TYPE' => 'application/json'] + ($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        return $this->app->handle(new Request('POST', '/api/v1/telemetry/' . $endpoint, [], [], [], $server, (string) json_encode($body)));
    }

    /** @return array<string, mixed> */
    private function env(array $more = [], string $uuid = self::UUID): array
    {
        return $more + ['schema' => 1, 'installation_uuid' => $uuid, 'event_id' => self::id()];
    }

    private function register(string $uuid = self::UUID, ?string $ip = null, string $version = '2.15.0'): Response
    {
        return $this->send('register', $this->env(['nimvor_version' => $version, 'agent_version' => $version], $uuid), null, $ip);
    }

    public function testARegistrationWithoutAKnownAgentVersionIsAccepted(): void
    {
        // A panel whose agent did not answer used to send an empty agent version and was refused (422 invalid_report).
        foreach ([['nimvor_version' => '2.29.0'], ['nimvor_version' => '2.29.0', 'agent_version' => '']] as $i => $extra) {
            $uuid = sprintf('%08x-1111-4111-8111-%012x', 0xabc00 + $i, 7 + $i);
            $r = $this->send('register', $this->env($extra, $uuid));
            self::assertSame(201, $r->status, $r->body);
        }
        // A wrong one is still refused.
        $bad = $this->send('register', $this->env(['nimvor_version' => '2.29.0', 'agent_version' => 'x'], 'dddddddd-1111-4111-8111-000000000003'));
        self::assertSame(422, $bad->status);
    }

    private function registerOk(string $uuid = self::UUID): string
    {
        $r = $this->register($uuid);
        self::assertSame(201, $r->status, $r->body);
        return (string) json_decode($r->body, true)['token'];
    }

    private function heartbeat(string $token, string $uuid = self::UUID, array $more = []): Response
    {
        return $this->send('heartbeat', $this->env($more + ['nimvor_version' => '2.15.0', 'agent_version' => '2.15.0', 'uptime_days' => 3], $uuid), $token);
    }

    /** @return array<string, mixed> */
    private function inst(string $uuid = self::UUID): array
    {
        return (array) $this->app->db->one('SELECT * FROM telemetry_installations WHERE installation_uuid = ?', [$uuid]);
    }

    public function testRegistrationAloneDoesNotConfirmAnInstallation(): void
    {
        $this->registerOk();
        $row = $this->inst();
        self::assertSame('0', (string) $row['token_confirmed']);
        self::assertNull($row['confirmed_at']);
        self::assertNull($row['last_heartbeat_at']);
        $t = $this->app->telemetry->totals(30);
        self::assertSame([0, 0, 1], [$t['confirmed'], $t['active'], $t['pending']]);
        $this->app->cache->delete('stats:public:v2');
        self::assertSame(0, $this->app->stats->public()['totals']['total'], 'a registration is not in the public numbers');
    }

    public function testTheFirstValidHeartbeatConfirmsTheInstallation(): void
    {
        $token = $this->registerOk();
        $r = $this->heartbeat($token);
        self::assertSame(200, $r->status, $r->body);
        $row = $this->inst();
        self::assertSame('1', (string) $row['token_confirmed']);
        self::assertNotNull($row['confirmed_at']);
        self::assertNotNull($row['last_heartbeat_at']);
        $t = $this->app->telemetry->totals(30);
        self::assertSame([1, 1, 0], [$t['confirmed'], $t['active'], $t['pending']]);
        $this->app->cache->delete('stats:public:v2');
        self::assertSame(1, $this->app->stats->public()['totals']['total']);
    }

    public function testTheStatisticsShowANewInstallationAtOnceNotAfterTheCacheExpires(): void
    {
        $token = $this->registerOk();
        self::assertSame(0, $this->app->stats->public()['totals']['total'], 'the page is cached with nothing confirmed');
        $this->heartbeat($token);
        self::assertSame(1, $this->app->stats->public()['totals']['total'], 'the first heartbeat clears the cache');
    }

    public function testInvalidTokensCannotConfirmAnInstallation(): void
    {
        $token = $this->registerOk();
        $other = $this->registerOk('4a2b8c1e-5a47-4d0e-9b1c-7a6d2e4f8092');
        foreach ([[$this->heartbeat('0000000000000000000000000000000000000000'), 'a wrong token'], [$this->send('heartbeat', $this->env(['nimvor_version' => '2.15.0'])), 'no token'], [$this->heartbeat($other), "another installation's token"]] as [$r, $why]) {
            self::assertSame(401, $r->status, $why);
            self::assertSame('unauthorized', json_decode($r->body, true)['error'], $why);
        }
        self::assertSame('0', (string) $this->inst()['token_confirmed'], 'still pending after every refused heartbeat');
        self::assertNull($this->inst()['confirmed_at']);
        // an unknown id with a real token is refused the same way
        self::assertSame(401, $this->heartbeat($token, '5b2b8c1e-5a47-4d0e-9b1c-7a6d2e4f8093')->status);
    }

    public function testOnlyAHeartbeatConfirmsNotOtherReports(): void
    {
        $token = $this->registerOk();
        $r = $this->send('features', $this->env(['features' => ['websites' => 3]]), $token);
        self::assertSame(200, $r->status, $r->body);
        self::assertSame('0', (string) $this->inst()['token_confirmed'], 'a valid report of another kind does not make an installation');
        self::assertSame(200, $this->heartbeat($token)->status);
        self::assertSame('1', (string) $this->inst()['token_confirmed']);
    }

    public function testAnInvalidHeartbeatDoesNotConfirm(): void
    {
        $token = $this->registerOk();
        $r = $this->heartbeat($token, self::UUID, ['nimvor_version' => 'not-a-version']);
        self::assertSame(422, $r->status);
        self::assertSame('0', (string) $this->inst()['token_confirmed']);
    }

    public function testLaterHeartbeatsUpdateTheLastHeartbeatAndNotTheConfirmationTime(): void
    {
        $token = $this->registerOk();
        $this->heartbeat($token);
        $confirmed = $this->inst()['confirmed_at'];
        $this->app->db->run('UPDATE telemetry_installations SET last_heartbeat_at = UTC_TIMESTAMP() - INTERVAL 3 DAY, confirmed_at = UTC_TIMESTAMP() - INTERVAL 5 DAY');
        $confirmed = $this->inst()['confirmed_at'];
        self::assertSame(200, $this->heartbeat($token, self::UUID, ['nimvor_version' => '2.16.0'])->status);
        $row = $this->inst();
        self::assertSame($confirmed, $row['confirmed_at'], 'confirmed once');
        self::assertGreaterThan(time() - 60, strtotime($row['last_heartbeat_at'] . ' UTC'), 'the last heartbeat is now');
        self::assertSame('2.16.0', $row['nimvor_version'], 'and the version follows the heartbeat');
    }

    public function testRetriesAndLostAnswersNeitherDuplicateNorCorrupt(): void
    {
        $r1 = $this->register();
        self::assertSame(201, $r1->status);
        // the answer was lost: the panel registers again with the same id and gets a new token; the old one is dead
        $r2 = $this->register();
        self::assertSame(201, $r2->status);
        $old = json_decode($r1->body, true)['token'];
        $new = json_decode($r2->body, true)['token'];
        self::assertSame(1, (int) $this->app->db->scalar('SELECT COUNT(*) FROM telemetry_installations'), 'one installation, not two');
        self::assertSame(401, $this->heartbeat($old)->status);
        // a heartbeat repeated with the same event id (the answer was lost) is recognised and changes nothing but its time
        $body = $this->env(['nimvor_version' => '2.15.0', 'agent_version' => '2.15.0']);
        self::assertSame('ok', json_decode($this->send('heartbeat', $body, $new)->body, true)['status']);
        $confirmed = $this->inst()['confirmed_at'];
        self::assertSame('duplicate', json_decode($this->send('heartbeat', $body, $new)->body, true)['status']);
        self::assertSame($confirmed, $this->inst()['confirmed_at']);
        self::assertSame(1, (int) $this->app->db->scalar('SELECT COUNT(*) FROM telemetry_heartbeats'));
        // once confirmed, registering the same id again is refused: it cannot take the token over
        self::assertSame(409, $this->register()->status);
        self::assertSame(200, $this->heartbeat($new)->status);
    }

    // ------------------------------------------------------------------ abuse

    public function testRegistrationsFromOneAddressAreLimited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(201, $this->register(self::id(), '198.51.100.7')->status, 'registration ' . ($i + 1));
        }
        $r = $this->register(self::id(), '198.51.100.7');
        self::assertSame(429, $r->status);
        self::assertSame('86400', $r->headers['Retry-After']);
        self::assertSame(201, $this->register(self::id(), '198.51.100.8')->status, 'another sender is not affected');
        self::assertSame(1, (int) $this->app->db->scalar("SELECT COUNT(*) FROM telemetry_security_log WHERE kind = 'register_ip_limit'"));
    }

    public function testRegistrationsOverallAreLimitedPerHour(): void
    {
        for ($i = 0; $i < 30; $i++) {
            for ($j = 0; $j < 10; $j++) {
                self::assertSame(201, $this->register(self::id(), '203.0.113.' . (10 + $i))->status);
            }
        }
        $r = $this->register(self::id(), '203.0.113.200');
        self::assertSame(429, $r->status, 'the 301st registration of the hour is refused whoever sends it');
        self::assertSame(1, (int) $this->app->db->scalar("SELECT COUNT(*) FROM telemetry_security_log WHERE kind = 'register_global_limit'"));
    }

    public function testTheAnswerSaysWhichLimitWasHitAndForHowLong(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->register(self::id(), '203.0.113.9');
        }
        $r = $this->register(self::id(), '203.0.113.9');
        self::assertSame(429, $r->status);
        $body = json_decode($r->body, true);
        self::assertSame('register_per_address', $body['limit']);
        self::assertSame(86400, $body['retry_after']);
    }

    public function testRepeatedRegistrationsOfOneInstallationDoNotUseUpTheBudgetForNewOnes(): void
    {
        $same = self::id();
        for ($i = 0; $i < 5; $i++) {
            // The same installation asking again and again (a lost answer, a retry loop) from different networks.
            $this->register($same, '198.51.100.' . (1 + $i));
        }
        self::assertSame(1, (int) $this->app->cache->get('rl:tel:register:all'), 'only the first one was a new installation');
    }

    public function testTooManyPendingRegistrationsStopNewOnes(): void
    {
        $db = $this->app->db;
        for ($i = 0; $i < 5000; $i += 500) {
            $rows = [];
            $args = [];
            for ($j = 0; $j < 500; $j++) {
                $rows[] = "(?, ?, 0, 'active', 1, '2.15.0', '', UTC_TIMESTAMP(), UTC_TIMESTAMP())";
                array_push($args, 'bulk-' . ($i + $j), hash('sha256', (string) ($i + $j)));
            }
            $db->run('INSERT INTO telemetry_installations (installation_uuid, token_hash, token_confirmed, status, schema_version, nimvor_version, agent_version, registered_at, last_seen) VALUES ' . implode(',', $rows), $args);
        }
        $r = $this->register();
        self::assertSame(503, $r->status);
        self::assertSame('busy', json_decode($r->body, true)['error']);
        self::assertSame(1, (int) $db->scalar("SELECT COUNT(*) FROM telemetry_security_log WHERE kind = 'register_pending_cap'"));
    }

    public function testAVersionOlderThanTheFirstTelemetryReleaseIsRefused(): void
    {
        $r = $this->register(self::UUID, null, '1.9.0');
        self::assertSame(422, $r->status);
        self::assertSame('unsupported_version', json_decode($r->body, true)['error']);
        self::assertSame(0, (int) $this->app->db->scalar('SELECT COUNT(*) FROM telemetry_installations'));
        self::assertSame(1, (int) $this->app->db->scalar("SELECT COUNT(*) FROM telemetry_security_log WHERE kind = 'old_version'"));
        self::assertSame(201, $this->register(self::UUID, null, '1.10.0')->status, 'the first release with a telemetry client is accepted');
    }

    public function testGuessingTokensIsLimitedAndLogged(): void
    {
        $this->registerOk();
        $last = 0;
        for ($i = 0; $i < 31; $i++) {
            $last = $this->send('heartbeat', $this->env(['nimvor_version' => '2.15.0']), 'wrong-' . $i, '192.0.2.50')->status;
        }
        self::assertSame(429, $last, 'the 31st wrong token in an hour is refused for the sender');
        self::assertGreaterThan(0, (int) $this->app->db->scalar("SELECT COUNT(*) FROM telemetry_security_log WHERE kind = 'unauthorized'"));
        self::assertSame('0', (string) $this->inst()['token_confirmed']);
        self::assertLessThanOrEqual(20, (int) $this->app->db->scalar('SELECT COUNT(*) FROM telemetry_security_log'), 'abuse cannot fill the log');
    }

    public function testRepeatedRegistrationOfOneIdIsNoticed(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->register();
        }
        self::assertGreaterThan(0, (int) $this->app->db->scalar("SELECT COUNT(*) FROM telemetry_security_log WHERE kind = 'repeat_registration'"));
        self::assertSame(1, (int) $this->app->db->scalar('SELECT COUNT(*) FROM telemetry_installations'), 'and it is still one installation');
    }

    public function testHeartbeatsAreLimitedPerInstallation(): void
    {
        $token = $this->registerOk();
        $codes = [];
        for ($i = 0; $i < 13; $i++) {
            $codes[] = $this->heartbeat($token)->status;
        }
        self::assertSame(429, end($codes), 'a heartbeat a day is expected; 12 an hour is the limit');
    }

    // ------------------------------------------------------------------ addresses

    public function testNoAddressIsKeptInAnInstallationsRecord(): void
    {
        $token = $this->registerOk();
        $this->heartbeat($token);
        foreach (['telemetry_installations', 'telemetry_heartbeats', 'telemetry_api_events'] as $table) {
            $cols = array_column($this->app->db->all("SHOW COLUMNS FROM {$table}"), 'Field');
            self::assertSame([], array_filter($cols, static fn (string $c): bool => str_contains($c, 'ip') && $c !== 'description'), $table . ' has no address column');
        }
        $dump = json_encode($this->app->db->all('SELECT * FROM telemetry_installations'));
        self::assertStringNotContainsString($this->ip, (string) $dump);
    }

    public function testTheSecurityLogKeepsAnAddressForFourteenDaysAndThenForgetsIt(): void
    {
        $this->send('heartbeat', $this->env(['nimvor_version' => '2.15.0']), 'nope', '192.0.2.77');
        $log = $this->app->db->one('SELECT * FROM telemetry_security_log');
        self::assertSame('192.0.2.77', $log['ip'], 'the address of a refused request is there, for the investigation');
        self::assertSame(16, strlen((string) $log['uuid_hash']), 'the installation id only as a short hash');
        $this->app->db->run('UPDATE telemetry_security_log SET created_at = UTC_TIMESTAMP() - INTERVAL 13 DAY');
        $this->app->telemetry->maintain($this->app->state);
        self::assertSame(1, (int) $this->app->db->scalar('SELECT COUNT(*) FROM telemetry_security_log'), '13 days old: kept');
        $this->app->db->run('UPDATE telemetry_security_log SET created_at = UTC_TIMESTAMP() - INTERVAL 15 DAY');
        $out = $this->app->telemetry->maintain($this->app->state);
        self::assertSame(0, (int) $this->app->db->scalar('SELECT COUNT(*) FROM telemetry_security_log'), '15 days old: gone');
        self::assertSame(1, $out['security_log']);
    }

    // ------------------------------------------------------------------ maintenance

    public function testExpiredPendingRegistrationsAreCleanedAndConfirmedOnesAreNotTouched(): void
    {
        $db = $this->app->db;
        $old = $this->registerOk('aaaaaaaa-0000-4000-8000-000000000001');   // pending, will be 20 days old
        $young = $this->registerOk('aaaaaaaa-0000-4000-8000-000000000002'); // pending, 2 days
        $conf = $this->registerOk('aaaaaaaa-0000-4000-8000-000000000003');  // confirmed, registered long ago
        self::assertSame(200, $this->heartbeat($conf, 'aaaaaaaa-0000-4000-8000-000000000003')->status);
        $db->run("UPDATE telemetry_installations SET registered_at = UTC_TIMESTAMP() - INTERVAL 20 DAY WHERE installation_uuid = 'aaaaaaaa-0000-4000-8000-000000000001'");
        $db->run("UPDATE telemetry_installations SET registered_at = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE installation_uuid = 'aaaaaaaa-0000-4000-8000-000000000002'");
        $db->run("UPDATE telemetry_installations SET registered_at = UTC_TIMESTAMP() - INTERVAL 300 DAY, confirmed_at = UTC_TIMESTAMP() - INTERVAL 290 DAY WHERE installation_uuid = 'aaaaaaaa-0000-4000-8000-000000000003'");

        $first = $this->app->telemetry->maintain($this->app->state);
        self::assertSame(1, $first['unconfirmed'], 'only the pending registration older than 14 days');
        self::assertSame(['aaaaaaaa-0000-4000-8000-000000000002', 'aaaaaaaa-0000-4000-8000-000000000003'], array_column($db->all('SELECT installation_uuid FROM telemetry_installations ORDER BY installation_uuid'), 'installation_uuid'));

        // safe to repeat: nothing more goes, and the running total does not grow
        $second = $this->app->telemetry->maintain($this->app->state);
        self::assertSame(0, $second['unconfirmed']);
        $sum = $this->app->telemetry->maintenanceSummary($this->app->state);
        self::assertSame(1, $sum['expired_total']);
        self::assertSame(0, $sum['last']['unconfirmed']);
        self::assertArrayHasKey('at', $sum['last']);
        self::assertSame(2, (int) $db->scalar('SELECT COUNT(*) FROM telemetry_installations'));
        unset($old, $young);
    }

    public function testAConfirmedInstallationThatWentQuietIsNotDeletedAsPending(): void
    {
        $token = $this->registerOk();
        $this->heartbeat($token);
        $this->app->db->run('UPDATE telemetry_installations SET registered_at = UTC_TIMESTAMP() - INTERVAL 200 DAY, confirmed_at = UTC_TIMESTAMP() - INTERVAL 199 DAY, last_heartbeat_at = UTC_TIMESTAMP() - INTERVAL 100 DAY, last_seen = UTC_TIMESTAMP() - INTERVAL 100 DAY');
        $this->app->telemetry->maintain($this->app->state);
        self::assertSame(1, (int) $this->app->db->scalar('SELECT COUNT(*) FROM telemetry_installations'), 'silent for 100 days is inactive, not deleted (the retention is 400 days)');
        self::assertSame(0, $this->app->telemetry->totals(30)['active']);
        self::assertSame(1, $this->app->telemetry->totals(30)['confirmed']);
    }

    public function testTheMaintenanceCommandPrintsAndRecordsASummary(): void
    {
        $this->registerOk();
        $this->app->db->run('UPDATE telemetry_installations SET registered_at = UTC_TIMESTAMP() - INTERVAL 30 DAY');
        $site = dirname(__DIR__, 2) . '/bin/site';
        self::assertFileExists($site);
        $src = (string) file_get_contents($site);
        self::assertStringContainsString("case 'telemetry:maintain'", $src);
        self::assertStringContainsString('telemetry maintenance done', $src, 'the command says what it did');
        self::assertStringContainsString('->maintain($app->state)', $src, 'and records it for the administrator');
    }

    public function testTheAdminPageKeepsPendingAndConfirmedApart(): void
    {
        $this->createUser('admin@example.test', 'Admin', 'a-long-test-password', 'admin');
        $this->login('admin@example.test');
        $this->registerOk('bbbbbbbb-0000-4000-8000-000000000001');
        $token = $this->registerOk('bbbbbbbb-0000-4000-8000-000000000002');
        $this->heartbeat($token, 'bbbbbbbb-0000-4000-8000-000000000002');
        $this->send('heartbeat', $this->env(['nimvor_version' => '2.15.0']), 'bad', '192.0.2.99');
        $this->app->telemetry->maintain($this->app->state);
        $body = $this->get('/admin/telemetry')->body;
        foreach (['Confirmed installations', 'Pending registrations', 'Registrations expired', 'Heartbeats, last 24 hours', 'Suspicious activity', 'NimVor versions', 'Busiest suspicious senders', '192.0.2.99', 'unauthorized'] as $text) {
            self::assertStringContainsString($text, $body, $text);
        }
        $tiles = [];
        preg_match_all('#<div class="tile"><small>([^<]+)</small><strong>(\d+)</strong>#', $body, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $tiles[$x[1]] = (int) $x[2];
        }
        self::assertSame(1, $tiles['Confirmed installations']);
        self::assertSame(1, $tiles['Pending registrations']);
        // the address is for administrators only: never on a public page
        self::assertStringNotContainsString('192.0.2.99', $this->app->handle(new Request('GET', '/resources/stats', [], [], [], ['REMOTE_ADDR' => '203.0.113.5']))->body);
    }
}
