<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Agent\AgentClient;
use NimVor\Services\UpdateCheckService;
use NimVor\Tests\Support\HttpTestCase;

/** The top bar's one "Check for updates" window: its data, starting the update from it, and who may use it. */
final class UpdateModalTest extends HttpTestCase
{
    private string $file;
    private string $sha = '';
    private string $newest = '';
    private int $code = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->file = sys_get_temp_dir() . '/nim-upd-' . bin2hex(random_bytes(4)) . '.json';
        $this->sha = str_repeat('a', 40);
        $svc = new UpdateCheckService($this->app->container->get(AgentClient::class), $this->file, fn (string $url): array => [$this->code, $this->newest]);
        $this->app->container->instance(UpdateCheckService::class, $svc);
        $this->agent->succeed('nimvor.update_status', ['git' => true, 'commit' => str_repeat('a', 40), 'branch' => 'main', 'remote' => 'https://github.com/NimVor/nimvor.git', 'updatable' => true, 'running' => false, 'path' => '/opt/nimvor', 'command' => 'sudo nimvor-update', 'log' => '', 'last_result' => '']);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function newest(string $sha, int $code = 200): void
    {
        $this->newest = $sha;
        $this->code = $code;
    }

    /** @return array<string, mixed> */
    private function windowData(string $query = ''): array
    {
        $res = $this->request('GET', '/nimvor/update/status', [], ['accept' => 'application/json'], '', $query === '' ? [] : ['refresh' => '1']);
        self::assertSame(200, $res->status(), $res->body());
        return (array) json_decode($res->body(), true)['data'];
    }

    public function testThePageHasOneUpdateIconAndTheWindowWithTheFeedbackAndChangeLogButtons(): void
    {
        $page = $this->request('GET', '/')->body();
        self::assertStringContainsString('data-bs-target="#nim-update"', $page);
        self::assertStringContainsString('id="nim-update"', $page);
        self::assertStringNotContainsString('title="Send feedback"', $page, 'the separate feedback icon is gone');
        self::assertStringNotContainsString('title="What changed"', $page, 'the separate change log trigger is gone');
        foreach (['data-nim-modal-switch="#nim-feedback"', 'Submit feedback', 'data-nim-modal-switch="#nim-changelog"', 'View change logs', 'Update now'] as $s) {
            self::assertStringContainsString($s, $page, $s);
        }
        self::assertStringContainsString('id="nim-feedback"', $page, 'the forms the buttons open are still on the page');
        self::assertStringContainsString('id="nim-changelog"', $page);
    }

    public function testUpToDateAndUpdateAvailableAreTold(): void
    {
        $this->newest($this->sha);
        $d = $this->windowData('refresh');
        self::assertSame('current', $d['state']);
        self::assertFalse($d['available']);
        self::assertTrue($d['updatable']);

        $this->newest(str_repeat('b', 40));
        $d = $this->windowData('refresh');
        self::assertSame('available', $d['state']);
        self::assertTrue($d['available']);
        self::assertSame(str_repeat('b', 40), $d['latest']);
        self::assertSame('main', $d['branch']);
    }

    public function testALookupThatFailsIsSaidSoAndNeverCalledUpToDate(): void
    {
        $this->newest('', 404);
        $d = $this->windowData('refresh');
        self::assertNotSame('current', $d['state']);
        self::assertFalse($d['available']);
        self::assertNotSame('', $d['reason']);
    }

    public function testTheUpdateStartsFromTheWindowAndIsAuditedAndRefusedForOthers(): void
    {
        $this->agent->succeed('nimvor.update', ['started' => true]);
        $res = $this->request('POST', '/nimvor/update', ['_token' => $this->app->container->get(\NimVor\Security\Csrf::class)->token()], ['accept' => 'application/json']);
        self::assertSame(200, $res->status(), $res->body());
        self::assertTrue((bool) json_decode($res->body(), true)['success']);
        self::assertSame(1, $this->calls('nimvor.update'));

        $this->seedUser('cust', 'customer');
        $this->login('cust');
        $before = $this->calls('nimvor.update');
        self::assertNotSame(200, $this->request('GET', '/nimvor/update/status', [], ['accept' => 'application/json'])->status());
        $this->request('POST', '/nimvor/update', ['_token' => $this->app->container->get(\NimVor\Security\Csrf::class)->token()], ['accept' => 'application/json']);
        self::assertSame($before, $this->calls('nimvor.update'));
        self::assertStringNotContainsString('id="nim-update"', $this->request('GET', '/websites')->body(), 'a customer has no update window');
    }

    public function testTheLastUpdateCanBeUndoneFromTheWindowAndThePage(): void
    {
        $this->agent->succeed('nimvor.update_status', ['git' => true, 'commit' => str_repeat('a', 40), 'branch' => 'main', 'updatable' => true, 'running' => false, 'path' => '/opt/nimvor', 'command' => 'sudo nimvor update', 'log' => '', 'last_result' => '',
            'can_undo' => true, 'snapshots' => [['name' => '20261210T080000Z-2.37.0', 'version' => '2.37.0', 'time' => '2026-12-10T08:00:00Z']]]);
        $d = $this->windowData();
        self::assertTrue($d['can_undo']);
        self::assertSame('2.37.0', $d['snapshot']['version']);
        $page = $this->request('GET', '/')->body();
        self::assertStringContainsString('data-nim-updm-undo', $page);
        self::assertStringContainsString('data-undo-url="/nimvor/update/undo"', $page);
        $update = $this->request('GET', '/nimvor/update')->body();
        self::assertStringContainsString('Undo last update', $update);
        self::assertStringContainsString('back to 2.37.0', $update);

        $this->agent->succeed('nimvor.rollback', ['started' => true]);
        $res = $this->request('POST', '/nimvor/update/undo', ['_token' => $this->app->container->get(\NimVor\Security\Csrf::class)->token()], ['accept' => 'application/json']);
        self::assertSame(200, $res->status(), $res->body());
        self::assertSame(1, $this->calls('nimvor.rollback'));

        $this->agent->fail('nimvor.rollback', 409, 'conflict', 'There is no backup from an earlier update to go back to.');
        $res = $this->request('POST', '/nimvor/update/undo', ['_token' => $this->app->container->get(\NimVor\Security\Csrf::class)->token()], ['accept' => 'application/json']);
        self::assertSame(422, $res->status());
        self::assertStringContainsString('no backup', $res->body());

        $this->seedUser('cust', 'customer');
        $this->login('cust');
        $before = $this->calls('nimvor.rollback');
        $this->request('POST', '/nimvor/update/undo', ['_token' => $this->app->container->get(\NimVor\Security\Csrf::class)->token()], ['accept' => 'application/json']);
        self::assertSame($before, $this->calls('nimvor.rollback'), 'a customer cannot undo an update');
    }
}
