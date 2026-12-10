<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Services\InstallQueueService;
use NimVor\Tests\Support\HttpTestCase;

final class InstallQueueTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
    }

    private function svc(): InstallQueueService
    {
        return $this->app->container->get(InstallQueueService::class);
    }

    /** @return list<string> */
    private function statuses(): array
    {
        return array_map(static fn (array $t): string => $t['status'], $this->svc()->snapshot()['tasks']);
    }

    public function testTasksRunOneAfterAnotherAndTheCountFalls(): void
    {
        $this->agent->succeed('packages.install', ['job_id' => 'aaaaaaaaaaaaaaaa']);
        $this->agent->succeed('packages.upgrade', ['job_id' => 'bbbbbbbbbbbbbbbb']);
        $this->post('/packages/install', ['name' => 'fail2ban']);
        $this->post('/packages/upgrade', []);
        self::assertSame(1, $this->calls('packages.install'));
        self::assertSame(0, $this->calls('packages.upgrade'), 'waits for the install');
        $snap = $this->svc()->snapshot();
        self::assertSame(2, $snap['count']);
        self::assertSame(['running', 'queued'], array_column($snap['tasks'], 'status'));

        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $snap = $this->svc()->snapshot();
        self::assertSame(1, $snap['count'], 'one task done, the count went down');
        self::assertSame(1, $this->calls('packages.upgrade'), 'the next one started');
        self::assertContains('succeeded', array_column($snap['tasks'], 'status'));
    }

    public function testAFailedTaskIsKeptAndCanBeTriedAgain(): void
    {
        $this->agent->fail('packages.install', 500, 'internal', 'apt is locked');
        $this->post('/packages/install', ['name' => 'fail2ban']);
        $snap = $this->svc()->snapshot();
        self::assertSame(0, $snap['count']);
        self::assertSame('failed', $snap['tasks'][0]['status']);
        self::assertNotSame('', $snap['tasks'][0]['error']);

        $this->agent->succeed('packages.install', ['job_id' => 'cccccccccccccccc']);
        $res = $this->post('/install-queue/' . $snap['tasks'][0]['id'] . '/retry', []);
        self::assertSame(200, $res->status());
        self::assertSame(['running'], $this->statuses());
    }

    public function testTheSameTaskIsNotQueuedTwiceAndAWaitingOneCanBeRemoved(): void
    {
        $this->agent->succeed('php.extension_install', ['job_id' => 'dddddddddddddddd']);
        $this->post('/php/8.3/extensions/install', ['name' => 'redis']);
        $this->post('/php/8.3/extensions/install', ['name' => 'redis']);
        $this->post('/php/8.3/extensions/install', ['name' => 'intl']);
        $tasks = $this->svc()->snapshot()['tasks'];
        self::assertCount(2, $tasks, 'redis once, intl once');

        $waiting = array_values(array_filter($tasks, static fn (array $t): bool => $t['status'] === 'queued'));
        self::assertCount(1, $waiting);
        $res = $this->post('/install-queue/' . $waiting[0]['id'] . '/cancel', []);
        self::assertSame(200, $res->status());
        self::assertSame(1, $this->svc()->snapshot()['count']);
    }

    public function testOnlyServerAdministratorsSeeTheQueue(): void
    {
        $res = $this->request('GET', '/install-queue', [], ['accept' => 'application/json']);
        self::assertSame(200, $res->status());
        self::assertTrue(json_decode($res->body(), true)['success']);

        $page = $this->request('GET', '/packages')->body();
        self::assertStringContainsString('data-nim-queue-count', $page);
        self::assertStringContainsString('id="nim-queue"', $page);

        $this->seedUser('cust', 'customer');
        $this->session = new \NimVor\Http\Session\ArraySession();
        $this->app = $this->makeApp();
        $this->login('cust');
        $res = $this->request('GET', '/install-queue', [], ['accept' => 'application/json']);
        self::assertContains($res->status(), [302, 403]);
    }

    public function testServiceInstallButtonsAddToTheQueue(): void
    {
        $this->agent->succeed('packages.install', ['job_id' => 'eeeeeeeeeeeeeeee']);
        $this->agent->succeed('php.install', ['job_id' => 'ffffffffffffffff', 'packages' => []]);
        foreach (['/mail/install', '/mail/spam/install', '/memcached/install', '/ftp/install', '/dns/install', '/streaming/icecast/install'] as $path) {
            $res = $this->post($path, []);
            self::assertSame(303, $res->status(), $path);
            self::assertStringContainsString('installation queue', (string) $this->flash('success'), $path);
        }
        $this->post('/php/install', ['version' => '8.4']);
        $labels = array_column($this->svc()->snapshot()['tasks'], 'label');
        self::assertSame(['Install the mail server', 'Install the spam filter', 'Install memcached', 'Install pure-ftpd', 'Install BIND', 'Install Icecast', 'Install PHP 8.4'], $labels);
        self::assertSame(1, $this->calls('packages.install'), 'only the first runs; the rest wait');
    }

    public function testFinishedTasksKeepTheirOutputInTheHistory(): void
    {
        $this->agent->succeed('packages.install', ['job_id' => 'aaaaaaaaaaaaaaaa']);
        $this->post('/packages/install', ['name' => 'fail2ban']);
        $this->agent->succeed('jobs.get', ['status' => 'succeeded']);
        $this->agent->succeed('jobs.log', ['log' => "Reading package lists\nSetting up fail2ban\n", 'offset' => 40, 'done' => true]);
        $snap = $this->svc()->snapshot(true);
        self::assertSame(0, $snap['count']);
        $id = $snap['tasks'][0]['id'];
        $res = $this->request('GET', '/install-queue/' . $id . '/log', [], ['accept' => 'application/json']);
        self::assertSame(200, $res->status());
        $log = json_decode($res->body(), true)['data'];
        self::assertSame('succeeded', $log['status']);
        self::assertStringContainsString('Setting up fail2ban', $log['log']);
        self::assertSame(404, $this->request('GET', '/install-queue/9999/log', [], ['accept' => 'application/json'])->status());
        self::assertStringContainsString('data-nim-queue-view="history"', $this->request('GET', '/packages')->body());

        // Old tasks stay listed for 30 days, then leave the history.
        $this->db()->run("UPDATE install_queue SET finished_at = ? WHERE id = ?", [gmdate('c', time() - 31 * 86400), $id]);
        self::assertSame([], $this->svc()->snapshot(true)['tasks']);
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }
}
