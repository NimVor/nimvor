<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class RecoveryTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('res', 'reseller');
        $this->seedUser('cust', 'customer');
    }

    private function recStatus(array $over = []): array
    {
        return $over + [
            'enabled' => false, 'resumes' => 2, 'max_restarts_per_hour' => 3,
            'last_resume' => ['at' => '2026-09-01T12:00:00Z', 'kind' => 'resume', 'detail' => 'The computer woke up after about 2h0m0s asleep.'],
            'failed' => [['unit' => 'mariadb.service', 'enabled' => true, 'will_restart' => true, 'why_not' => '', 'sub_state' => 'failed'], ['unit' => 'redis-server.service', 'enabled' => false, 'will_restart' => false, 'why_not' => 'it is not enabled at boot, so it is left alone']],
            'events' => [['at' => '2026-09-01T12:01:00Z', 'kind' => 'restarted', 'unit' => 'nginx.service', 'detail' => 'nginx.service had failed and was restarted <b>.'], ['at' => '2026-09-01T12:00:00Z', 'kind' => 'resume', 'unit' => '', 'detail' => 'woke']],
        ];
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    public function testOnlyAdministratorsUseIt(): void
    {
        $this->agent->succeed('recovery.status', $this->recStatus());
        foreach (['res', 'cust'] as $who) {
            $this->login($who);
            self::assertContains($this->request('GET', '/server/recovery')->status(), [302, 403], $who);
            self::assertContains($this->post('/server/recovery/settings', ['enabled' => '1'])->status(), [302, 403], $who);
            self::assertContains($this->post('/server/recovery/run', [])->status(), [302, 403], $who);
        }
        self::assertNull($this->lastCallOrNull('recovery.configure'));
        self::assertNull($this->lastCallOrNull('recovery.run'));
    }

    public function testPageShowsWakeUpsFailedServicesAndEscapesDetails(): void
    {
        $this->login('admin');
        $this->agent->succeed('recovery.status', $this->recStatus());
        $page = $this->request('GET', '/server/recovery')->body();
        foreach (['Automatic recovery', 'woken from sleep', 'mariadb.service', 'would be restarted if recovery were on', 'not enabled at boot', 'Restarted', 'Turn on automatic recovery', 'at most three restarts'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringContainsString('restarted &lt;b&gt;.', $page);
        self::assertStringNotContainsString('restarted <b>.', $page);
    }

    public function testTurnOnOffAndRunNow(): void
    {
        $this->login('admin');
        $this->agent->succeed('recovery.configure', $this->recStatus(['enabled' => true]));
        $this->post('/server/recovery/settings', ['enabled' => '1']);
        self::assertTrue($this->lastCall('recovery.configure')['enabled']);
        self::assertStringContainsString('is on', (string) $this->flash('success'));
        $this->post('/server/recovery/settings', []);
        self::assertFalse($this->lastCall('recovery.configure')['enabled']);
        $this->agent->succeed('recovery.run', $this->recStatus());
        $this->post('/server/recovery/run', []);
        self::assertNotNull($this->lastCallOrNull('recovery.run'));
    }
}
