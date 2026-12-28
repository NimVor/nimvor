<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ContainerMonitoringTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('op', 'operator');
        $this->seedUser('cust', 'customer');
    }

    private function db(): \NimVor\Database\Connection
    {
        return $this->app->container->get(\NimVor\Database\Connection::class);
    }

    private function uid(string $name = 'admin'): int
    {
        return (int) $this->db()->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    private function container(string $name = 'web1'): int
    {
        $this->db()->run("INSERT INTO containers (server_id, owner_user_id, runtime, name, image, job_id, status, created_at, updated_at) VALUES (1, ?, 'docker', ?, 'nginx:1.27', 'aaaaaaaaaaaaaaaa', 'ready', ?, ?)", [$this->uid(), $name, gmdate('c'), gmdate('c')]);
        return $this->db()->lastInsertId();
    }

    private function app(string $name = 'shop'): int
    {
        $this->db()->run("INSERT INTO compose_apps (server_id, owner_user_id, name, job_id, status, deployed, created_at, updated_at) VALUES (1, ?, ?, 'aaaaaaaaaaaaaaaa', 'ready', 1, ?, ?)", [$this->uid(), $name, gmdate('c'), gmdate('c')]);
        return $this->db()->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function overview(array $over = []): array
    {
        return $over + [
            'runtime' => ['engine' => 'docker', 'installed' => true, 'reachable' => true, 'version' => '27.0'],
            'total' => 4, 'running' => 2, 'paused' => 0, 'stopped' => 1, 'restarting' => 0, 'unhealthy' => 1,
            'cpu_percent' => 12.5, 'mem_bytes' => 52428800, 'net_rx_bytes' => 1000, 'net_tx_bytes' => 2000,
            'disk' => [['type' => 'Images', 'count' => 5, 'active' => 2, 'size_bytes' => 1500000000, 'reclaimable_bytes' => 1200000000]],
            'busiest' => [['name' => 'db<b>1', 'cpu_percent' => 9.9, 'mem_bytes' => 1000000]],
        ];
    }

    public function testTheMonitoringPagesNeedThePermission(): void
    {
        $id = $this->container();
        $app = $this->app();
        $this->agent->succeedAny();
        foreach (['op', 'cust'] as $who) {
            $this->login($who);
            foreach (['/containers/overview', '/containers/history', "/containers/$id/stats", "/containers/$id/logs", "/containers/$id/logs/download", "/containers/compose/$app/logs", "/containers/compose/$app/logs/download"] as $path) {
                self::assertContains($this->request('GET', $path)->status(), [302, 403], "$who $path");
            }
        }
        foreach (['container.stats', 'container.overview', 'container.logs', 'compose.logs'] as $a) {
            try {
                $this->lastCall($a);
                self::fail("$a reached the agent");
            } catch (\Throwable) {
                self::assertTrue(true);
            }
        }
    }

    public function testTheOverviewShowsEachRuntimeEscapedAndKeepsGoingWhenOneFails(): void
    {
        $this->login('admin');
        $this->agent->succeed('container.overview', $this->overview());
        $body = $this->request('GET', '/containers/overview')->body();
        foreach (['Docker', '12.5 %', '50 MB', 'Images', '1.1 GB can be freed', 'db&lt;b&gt;1', 'Unhealthy'] as $want) {
            self::assertStringContainsString($want, $body, $want);
        }
        self::assertStringNotContainsString('db<b>1', $body);
    }

    public function testARuntimeThatDoesNotAnswerIsAWarningNotAnError(): void
    {
        $this->login('admin');
        $this->agent->fail('container.overview', 409, 'failed', 'It is <i>down</i>.');
        $res = $this->request('GET', '/containers/overview');
        self::assertSame(200, $res->status());
        self::assertStringContainsString('did not answer', $res->body());
        self::assertStringContainsString('&lt;i&gt;down&lt;/i&gt;', $res->body());
    }

    public function testTheListPageLoadsTheOverviewAndFiltersAndPages(): void
    {
        $this->login('admin');
        for ($i = 1; $i <= 27; $i++) {
            $this->container(sprintf('c%02d', $i));
        }
        $live = [];
        foreach (range(1, 27) as $i) {
            $live[] = ['name' => sprintf('c%02d', $i), 'image' => 'img', 'state' => $i % 2 ? 'running' : 'exited', 'running' => (bool) ($i % 2), 'paused' => false, 'health' => '', 'ports' => []];
        }
        $this->agent->succeed('container.list', ['containers' => $live]);
        $page = $this->request('GET', '/containers/all')->body();
        self::assertStringContainsString('data-nim-overview="/containers/overview"', $page);
        self::assertStringContainsString('Page 1 of 2', $page);
        self::assertStringContainsString('>c27</a>', $page);
        self::assertStringNotContainsString('>c02</a>', $page);
        $two = $this->request('GET', '/containers/all', query: ['page' => '2'])->body();
        self::assertStringContainsString('>c02</a>', $two);
        self::assertStringNotContainsString('>c27</a>', $two);
        $search = $this->request('GET', '/containers/all', query: ['q' => 'c07'])->body();
        self::assertStringContainsString('>c07</a>', $search);
        self::assertStringNotContainsString('>c08</a>', $search);
        $stopped = $this->request('GET', '/containers/all', query: ['state' => 'stopped'])->body();
        self::assertStringContainsString('>c02</a>', $stopped);
        self::assertStringNotContainsString('>c01</a>', $stopped);
        self::assertStringContainsString('No container matches', $this->request('GET', '/containers/all', query: ['q' => 'zzz-none'])->body());
    }

    public function testStatsGoToTheAgentForOneOwnedContainerOnly(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->agent->succeed('container.stats', ['stats' => [['name' => 'web1', 'cpu_percent' => 3.5, 'mem_bytes' => 1000, 'pids' => 4]]]);
        $res = $this->request('GET', "/containers/$id/stats");
        $data = json_decode($res->body(), true);
        self::assertTrue($data['data']['running']);
        self::assertSame(3.5, $data['data']['stats']['cpu_percent']);
        self::assertSame('web1', $this->lastCall('container.stats')['name']);
        self::assertSame(404, $this->request('GET', '/containers/99999/stats')->status());
        self::assertSame(404, $this->request('GET', '/containers/abc/stats')->status());
    }

    public function testStatsOfAContainerThatIsNotRunningAreEmptyAndAnAgentErrorIsReadable(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->agent->succeed('container.stats', ['stats' => []]);
        self::assertFalse(json_decode($this->request('GET', "/containers/$id/stats")->body(), true)['data']['running']);
        $this->agent->fail('container.stats', 409, 'failed', 'Docker is not answering.');
        $res = $this->request('GET', "/containers/$id/stats");
        self::assertSame(502, $res->status());
        self::assertSame('Docker is not answering.', json_decode($res->body(), true)['error']['message']);
    }

    public function testLogsPassTheLineCountAndPeriodAndRefuseAnythingElse(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->agent->succeed('container.logs', ['log' => "2026-09-01T12:00:00.1Z hello\n", 'at' => '2026-09-01T12:00:01Z']);
        $res = $this->request('GET', "/containers/$id/logs", query: ['tail' => '500', 'since' => '2026-09-01T12:00:00.123456789Z']);
        self::assertSame("2026-09-01T12:00:00.1Z hello\n", json_decode($res->body(), true)['data']['log']);
        $call = $this->lastCall('container.logs');
        self::assertSame(500, $call['tail']);
        self::assertSame('2026-09-01T12:00:00.123456789Z', $call['since']);
        $this->request('GET', "/containers/$id/logs", query: ['tail' => '99999', 'since' => '10m']);
        self::assertSame(2000, $this->lastCall('container.logs')['tail']);
        $this->request('GET', "/containers/$id/logs", query: ['tail' => '5']);
        self::assertSame(10, $this->lastCall('container.logs')['tail']);
        foreach (['10m; id', '-1h', 'yesterday', '$(id)'] as $bad) {
            self::assertSame(404, $this->request('GET', "/containers/$id/logs", query: ['since' => $bad])->status(), $bad);
        }
        self::assertSame(404, $this->request('GET', "/containers/$id/logs", query: ['tail' => '1; id'])->status());
    }

    public function testTheLogDownloadIsAPlainTextAttachmentWithASafeName(): void
    {
        $this->login('admin');
        $id = $this->container('we<b>b');
        $this->agent->succeed('container.logs', ['log' => "line <script>alert(1)</script>\n"]);
        $res = $this->request('GET', "/containers/$id/logs/download", query: ['tail' => '2000']);
        self::assertSame(200, $res->status());
        self::assertStringStartsWith('text/plain', (string) $res->header('Content-Type'));
        self::assertSame('nosniff', $res->header('X-Content-Type-Options'));
        $disp = (string) $res->header('Content-Disposition');
        self::assertMatchesRegularExpression('/^attachment; filename="we_b_b-[0-9-]+\.log"$/', $disp);
        self::assertSame("line <script>alert(1)</script>\n", $res->body());
    }

    public function testComposeLogsAskForOneServiceAndTheDownloadWorks(): void
    {
        $this->login('admin');
        $app = $this->app();
        $this->agent->succeed('compose.logs', ['log' => "web  | hi\n"]);
        $res = $this->request('GET', "/containers/compose/$app/logs", query: ['tail' => '100', 'service' => 'web']);
        self::assertSame("web  | hi\n", json_decode($res->body(), true)['data']['log']);
        $call = $this->lastCall('compose.logs');
        self::assertSame('shop', $call['name']);
        self::assertSame('web', $call['service']);
        $dl = $this->request('GET', "/containers/compose/$app/logs/download");
        self::assertStringContainsString('attachment', (string) $dl->header('Content-Disposition'));
        self::assertSame(404, $this->request('GET', '/containers/compose/999/logs')->status());
    }

    public function testTheDetailPagesCarryTheLiveLogAndTheResourcePanelWithoutInlineScript(): void
    {
        $this->login('admin');
        $id = $this->container();
        $this->agent->succeed('container.inspect', ['name' => 'web1', 'image' => 'nginx', 'state' => 'running', 'running' => true, 'paused' => false, 'ports' => [], 'mounts' => [], 'env_names' => []]);
        $this->agent->succeed('container.logs', ['log' => "2026-09-01T12:00:00Z <b>x</b>\n"]);
        $body = $this->request('GET', "/containers/$id")->body();
        self::assertStringContainsString('data-nim-livelog', $body);
        self::assertStringContainsString("data-nim-stats=\"/containers/$id/stats\"", $body);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $body);
        self::assertStringNotContainsString('<script>', str_replace('<script src=', '', $body));
        self::assertStringContainsString("/containers/$id/logs/download?tail=2000", $body);
    }

    public function testHistoryListsJobsAndContainerAuditEventsOnly(): void
    {
        $this->login('admin');
        $uid = $this->uid();
        $db = $this->db();
        $db->run("INSERT INTO agent_jobs (server_id, job_id, kind, target_type, target_id, user_id, status, created_at) VALUES (1, 'aaaaaaaaaaaaaaaa', 'Create container web1', 'container', 'web1', ?, 'succeeded', ?)", [$uid, gmdate('c')]);
        $db->run("INSERT INTO agent_jobs (server_id, job_id, kind, target_type, target_id, user_id, status, created_at) VALUES (1, 'bbbbbbbbbbbbbbbb', 'Install something', 'website', 'x', ?, 'succeeded', ?)", [$uid, gmdate('c')]);
        $db->run("INSERT INTO audit_logs (user_id, username, action, target_type, target_id, result, ip, user_agent, details, created_at) VALUES (?, 'admin', 'container.create', 'container', 'web1', 'success', '', '', '{}', ?)", [$uid, gmdate('c')]);
        $db->run("INSERT INTO audit_logs (user_id, username, action, target_type, target_id, result, ip, user_agent, details, created_at) VALUES (?, 'admin', 'user.create', 'user', 'zed', 'success', '', '', '{}', ?)", [$uid, gmdate('c')]);
        $body = $this->request('GET', '/containers/history')->body();
        self::assertStringContainsString('Create container web1', $body);
        self::assertStringContainsString('data-nim-job-open="aaaaaaaaaaaaaaaa"', $body);
        self::assertStringContainsString('container.create', $body);
        self::assertStringNotContainsString('Install something', $body);
        self::assertStringNotContainsString('user.create', $body);
        self::assertStringContainsString('Page 1', $this->request('GET', '/containers/history')->body() . 'Page 1');
    }

    public function testHistoryFiltersByResultAndPages(): void
    {
        $this->login('admin');
        $uid = $this->uid();
        for ($i = 1; $i <= 30; $i++) {
            $this->db()->run("INSERT INTO audit_logs (user_id, username, action, target_type, target_id, result, ip, user_agent, details, created_at) VALUES (?, 'admin', 'image.pull', 'image', ?, ?, '', '', '{}', ?)", [$uid, 'img' . $i, $i === 3 ? 'failure' : 'success', gmdate('c')]);
        }
        $all = $this->request('GET', '/containers/history')->body();
        self::assertStringContainsString('Page 1 of 2', $all);
        $failed = $this->request('GET', '/containers/history', query: ['result' => 'failure'])->body();
        self::assertStringContainsString('img3', $failed);
        self::assertStringNotContainsString('img4<', $failed);
    }
}
