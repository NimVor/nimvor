<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\BackupService;
use NimVor\Services\WebsiteService;
use NimVor\Support\Events;
use NimVor\Tests\Support\HttpTestCase;

/** backup.completed and backup.failed carry the backup as it is after the result was saved, not as it was before. */
final class BackupEventsTest extends HttpTestCase
{
    public function testTheEventsCarryTheSavedResult(): void
    {
        $admin = $this->seedUser('admin', 'admin');
        $this->login('admin');
        $site = $this->app->container->get(WebsiteService::class)->create(['domain' => 'shop.test', 'kind' => 'static'], (array) $this->app->container->get(UserRepository::class)->find($admin));
        $heard = [];
        $events = $this->app->container->get(Events::class);
        $events->on('backup.failed', static function (array $p) use (&$heard): void { $heard['failed'] = $p['backup']; });
        $events->on('backup.completed', static function (array $p) use (&$heard): void { $heard['completed'] = $p['backup']; });

        $this->agent->succeed('backup.create', ['job_id' => 'aaaaaaaaaaaaaaaa']);
        $this->post('/sites/' . $site . '/backups', ['files' => '1']);
        $this->agent->succeed('jobs.get', ['id' => 'aaaaaaaaaaaaaaaa', 'status' => 'failed', 'error' => 'No space left on device']);
        $this->app->container->get(BackupService::class)->refresh();
        self::assertSame('failed', $heard['failed']['status'], 'the status after it failed, not "running"');
        self::assertSame('No space left on device', $heard['failed']['error'], 'the real error text');
        self::assertNotSame('', (string) $heard['failed']['finished_at']);

        $this->agent->succeed('backup.create', ['job_id' => 'bbbbbbbbbbbbbbbb']);
        $this->post('/sites/' . $site . '/backups', ['files' => '1']);
        $this->agent->succeed('jobs.get', ['id' => 'bbbbbbbbbbbbbbbb', 'status' => 'succeeded', 'result' => ['id' => '20260901T030000Z-a1b2c3', 'kind' => 'site', 'domain' => 'shop.test', 'encrypted' => false, 'local' => true, 'size' => 4096, 'files' => []]]);
        $this->app->container->get(BackupService::class)->refresh();
        self::assertSame('completed', $heard['completed']['status']);
        self::assertSame(4096, (int) $heard['completed']['size'], 'the size that was saved');
        self::assertSame('20260901T030000Z-a1b2c3', $heard['completed']['backup_id']);
    }
}
