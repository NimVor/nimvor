<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ContainerAccountsTest extends HttpTestCase
{
    private const JOB = ['job_id' => 'aaaaaaaaaaaaaaaa'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('op', 'operator');
        $this->seedUser('anna', 'customer');
        $this->seedUser('ben', 'customer');
        $this->db()->run("INSERT INTO plans (name, max_containers, container_memory_mb, created_at, updated_at) VALUES ('Apps', 4, 2048, ?, ?)", [gmdate('c'), gmdate('c')]);
        $this->db()->run('UPDATE users SET plan_id = ? WHERE username IN (?, ?)', [$this->db()->lastInsertId(), 'anna', 'ben']);
        $this->db()->run("INSERT INTO container_catalog (slug, customer_enabled, cpu_percent, memory_mb, updated_at) VALUES ('ghost', 1, 50, 512, ?)", [gmdate('c')]);
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }

    private function uid(string $name): int
    {
        return (int) $this->db()->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    private function application(string $name, string $owner = 'anna', int $containers = 2): int
    {
        $this->db()->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, deployed, template, containers, cpu_percent, memory_mb, created_at, updated_at) VALUES (1, ?, ?, 'bbbbbbbbbbbbbbbb', 'ready', 1, 'ghost', ?, 100, 1024, ?, ?)", [$this->uid($owner), $name, $containers, gmdate('c'), gmdate('c')]);
        return $this->db()->lastInsertId();
    }

    private function row(int $id): array
    {
        return (array) $this->db()->fetch('SELECT * FROM compose_apps WHERE id = ?', [$id]);
    }

    /** @return list<string> */
    private function sent(string $action): array
    {
        return array_values(array_map(static fn (array $r): string => (string) $r['body'], array_filter($this->agent->requests, static fn (array $r): bool => $r['path'] === '/v1/actions/' . $action)));
    }

    public function testTheAccountsPageShowsUseAgainstThePlanAndNeedsTheWholeServer(): void
    {
        $this->application('anna-blog');
        $this->login('admin');
        $page = $this->request('GET', '/containers/accounts')->body();
        foreach (['anna', 'anna-blog', 'Apps', '2 of 4', '1024 of 2048', 'ben'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        foreach (['op', 'anna'] as $who) {
            $this->login($who);
            self::assertContains($this->request('GET', '/containers/accounts')->status(), [302, 403], $who);
        }
    }

    public function testSuspendAndResumeGoToTheAgentAndAreRecorded(): void
    {
        $id = $this->application('blog');
        $this->login('admin');
        $this->agent->succeed('compose.suspend', self::JOB);
        $this->post("/containers/accounts/$id/suspend", []);
        self::assertSame(['1', 'admin'], [(string) $this->row($id)['suspended'], $this->row($id)['suspended_reason']]);
        $this->agent->fail('compose.resume', 409, 'failed', 'Docker is not answering.');
        $this->post("/containers/accounts/$id/resume", []);
        self::assertSame('1', (string) $this->row($id)['suspended'], 'a failed resume leaves it suspended');
        $this->agent->succeed('compose.resume', self::JOB);
        $this->post("/containers/accounts/$id/resume", []);
        self::assertSame('0', (string) $this->row($id)['suspended']);
        self::assertSame(404, $this->post('/containers/accounts/999/suspend', [])->status());
    }

    public function testResumeIsRefusedWhenThePlanNoLongerFitsIt(): void
    {
        $id = $this->application('blog');
        $this->db()->run("UPDATE compose_apps SET suspended = 1, suspended_reason = 'admin' WHERE id = ?", [$id]);
        $this->db()->run('UPDATE plans SET max_running_containers = 1');
        $this->login('admin');
        $this->post("/containers/accounts/$id/resume", []);
        self::assertSame('1', (string) $this->row($id)['suspended']);
        self::assertSame([], $this->sent('compose.resume'));
    }

    public function testSuspendingAnAccountStopsItsApplicationsAndResumingBringsBackOnlyThose(): void
    {
        $a = $this->application('one');
        $b = $this->application('two');
        $this->db()->run("UPDATE compose_apps SET suspended = 1, suspended_reason = 'admin' WHERE id = ?", [$b]);
        $this->agent->succeedAny();
        $this->agent->succeed('compose.suspend', self::JOB);
        $this->agent->succeed('compose.resume', self::JOB);
        $admin = (array) $this->app->container->get(\NimVor\Repositories\UserRepository::class)->find($this->uid('admin'));
        $svc = $this->app->container->get(\NimVor\Services\SuspensionService::class);
        $svc->suspend($this->uid('anna'), 'unpaid', $admin);
        self::assertSame('account', $this->row($a)['suspended_reason']);
        self::assertCount(1, $this->sent('compose.suspend'));
        $svc->unsuspend($this->uid('anna'), $admin);
        self::assertSame('0', (string) $this->row($a)['suspended']);
        self::assertSame('1', (string) $this->row($b)['suspended'], 'an administrator\'s suspension stays');
    }

    public function testTransferMovesTheApplicationOnlyWhenTheNewAccountMayHoldIt(): void
    {
        $id = $this->application('blog');
        $this->login('admin');
        $this->agent->succeed('compose.transfer', []);
        $move = fn (string $to) => $this->post("/containers/accounts/$id/transfer", ['owner' => $to]);
        foreach (['', 'x', (string) $this->uid('admin'), (string) $this->uid('op'), (string) $this->uid('anna'), '99999'] as $bad) {
            $move($bad);
        }
        $this->db()->run('UPDATE users SET plan_id = NULL WHERE username = ?', ['ben']);
        $move((string) $this->uid('ben'));
        self::assertSame([], $this->sent('compose.transfer'));
        self::assertSame($this->uid('anna'), (int) $this->row($id)['owner_user_id']);

        $this->db()->run('UPDATE users SET plan_id = (SELECT id FROM plans) WHERE username = ?', ['ben']);
        $this->db()->run("INSERT INTO websites (server_id, domain, system_user, root, document_root, kind, created_at, updated_at) VALUES (1, 'a.test', 'u', '/srv/a', '/srv/a', 'proxy', ?, ?)", [gmdate('c'), gmdate('c')]);
        $this->db()->run("INSERT INTO container_sites (server_id, kind, ref_id, website_id, port, created_at) VALUES (1, 'compose', ?, ?, 20000, ?)", [$id, $this->db()->lastInsertId(), gmdate('c')]);
        $move((string) $this->uid('ben'));
        self::assertSame([], $this->sent('compose.transfer'), 'a published application keeps its website\'s owner');
        $this->db()->run('DELETE FROM container_sites');

        $this->agent->fail('compose.transfer', 409, 'failed', 'no');
        $move((string) $this->uid('ben'));
        self::assertSame($this->uid('anna'), (int) $this->row($id)['owner_user_id'], 'a refused transfer is undone');
        $this->agent->succeed('compose.transfer', []);
        $move((string) $this->uid('ben'));
        self::assertSame($this->uid('ben'), (int) $this->row($id)['owner_user_id']);
        self::assertStringContainsString('"owner":"' . $this->uid('ben') . '"', $this->sent('compose.transfer')[1]);
    }

    public function testAnAccountWithApplicationsIsRemovedOnlyByTerminationWhichRemovesThem(): void
    {
        $id = $this->application('blog');
        $admin = (array) $this->app->container->get(\NimVor\Repositories\UserRepository::class)->find($this->uid('admin'));
        try {
            $this->app->container->get(\NimVor\Services\UserService::class)->delete($this->uid('anna'), (int) $admin['id']);
            self::fail('deleted an account that still runs applications');
        } catch (\NimVor\Support\UserFacingException $e) {
            self::assertStringContainsString('container applications', $e->getMessage());
        }
        $term = $this->app->container->get(\NimVor\Services\TerminationService::class);
        $this->agent->succeedAny();
        $this->agent->fail('compose.remove', 409, 'failed', 'Docker is not answering.');
        $result = $term->terminate([$this->uid('anna')], 'TERMINATE', 1, $admin);
        self::assertFalse($result[0]['ok']);
        self::assertNotSame([], $this->row($id));
        $this->agent->succeed('compose.remove', self::JOB);
        $result = $term->terminate([$this->uid('anna')], 'TERMINATE', 1, $admin);
        self::assertTrue($result[0]['ok'], (string) $result[0]['message']);
        self::assertSame([], $this->row($id));
        self::assertStringContainsString('"volumes":true', $this->sent('compose.remove')[1]);
    }

    public function testTheDefaultRuntimeIsSaved(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => []]);
        $this->post('/containers/runtime/default', ['engine' => 'podman']);
        self::assertStringContainsString('<option value="podman" selected>', $this->request('GET', '/containers/runtime')->body());
        $this->post('/containers/runtime/default', ['engine' => 'lxc']);
        self::assertStringContainsString('<option value="podman" selected>', $this->request('GET', '/containers/runtime')->body());
    }
}
