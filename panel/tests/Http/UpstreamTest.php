<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** A reverse-proxy website's pool of local backends. */
final class UpstreamTest extends HttpTestCase
{
    private int $proxyId;
    private int $phpId;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (array) $this->app->container->get(UserRepository::class)->find($this->seedUser('admin', 'admin'));
        $this->login('admin');
        $svc = $this->app->container->get(WebsiteService::class);
        $this->proxyId = $svc->create(['domain' => 'api.test', 'kind' => 'proxy', 'proxy_pass' => 'http://127.0.0.1:3000'], $admin);
        $this->phpId = $svc->create(['domain' => 'plain.test', 'kind' => 'php', 'php_version' => '8.3'], $admin);
    }

    private function url(int $id, string $tail = ''): string
    {
        return '/sites/' . $id . '/upstream' . $tail;
    }

    public function testThePageIsOnlyForProxyWebsitesAndShowsTheSingleTarget(): void
    {
        $body = $this->request('GET', $this->url($this->proxyId))->body();
        self::assertStringContainsString('127.0.0.1:3000', $body);
        self::assertStringContainsString($this->url($this->proxyId), $this->request('GET', '/sites/' . $this->proxyId . '/redirects')->body(), 'in the menu');
        self::assertSame(404, $this->request('GET', $this->url($this->phpId))->status());
        self::assertStringNotContainsString($this->url($this->phpId), $this->request('GET', '/sites/' . $this->phpId . '/redirects')->body());
    }

    public function testSavingAPoolSendsItToTheAgentAndKeepsTheFirstBackendAsTheTarget(): void
    {
        $this->agent->succeedAny();
        $this->post($this->url($this->proxyId), ['servers' => "127.0.0.1:3001\n127.0.0.1:3002 weight=2\n127.0.0.1:3003 backup", 'method' => 'least_conn', 'max_fails' => '2', 'fail_timeout' => '20', 'keepalive' => '8', 'health_path' => '/health']);
        self::assertStringContainsString('pool of 3 backends', $this->flash('success') ?? '');
        $json = json_encode($this->lastCall('sites.apply'));
        self::assertStringContainsString('"upstream"', (string) $json);
        self::assertStringContainsString('127.0.0.1:3002', (string) $json);
        self::assertStringContainsString('least_conn', (string) $json);
        self::assertStringContainsString('http:\/\/127.0.0.1:3001', (string) $json, 'the single target follows the first backend');
        self::assertStringContainsString('127.0.0.1:3003', $this->request('GET', $this->url($this->proxyId))->body());
    }

    public function testBadPoolsAreRefusedWithoutAskingTheAgent(): void
    {
        foreach ([
            ['servers' => "10.0.0.5:3001\n127.0.0.1:3002", 'method' => 'round_robin'],
            ['servers' => "127.0.0.1:3001\n127.0.0.1:3001", 'method' => 'round_robin'],
            ['servers' => "127.0.0.1:3001\n127.0.0.1:3002 backup", 'method' => 'ip_hash'],
            ['servers' => "127.0.0.1:3001 backup\n127.0.0.1:3002 backup", 'method' => 'round_robin'],
            ['servers' => "127.0.0.1:3001 weight=0", 'method' => 'round_robin'],
            ['servers' => '', 'method' => 'round_robin'],
            ['servers' => "127.0.0.1:3001\n127.0.0.1:3002", 'method' => 'random'],
        ] as $in) {
            $before = count($this->agent->requests);
            $this->post($this->url($this->proxyId), $in + ['max_fails' => '3', 'fail_timeout' => '30', 'keepalive' => '16']);
            self::assertSame($before, count($this->agent->requests), json_encode($in) . ' must not reach the agent');
        }
        $before = count($this->agent->requests);
        $this->post($this->url($this->proxyId), ['servers' => "127.0.0.1:3001\n127.0.0.1:3002", 'method' => 'round_robin', 'max_fails' => '99', 'fail_timeout' => '30', 'keepalive' => '16', 'health_path' => 'no-slash']);
        self::assertSame($before, count($this->agent->requests), 'a count out of range must not reach the agent either');
    }

    public function testCheckNowShowsWhichBackendsAnswer(): void
    {
        $this->agent->succeed('sites.upstream_health', ['servers' => [
            ['addr' => '127.0.0.1:3000', 'up' => true, 'status' => 200, 'latency_ms' => 4],
            ['addr' => '127.0.0.1:3001', 'up' => false, 'latency_ms' => 1, 'error' => 'nothing is listening on 127.0.0.1:3001'],
        ]]);
        $body = $this->post($this->url($this->proxyId, '/check'), [])->body();
        self::assertStringContainsString('Up (200)', $body);
        self::assertStringContainsString('nothing is listening', $body);
    }
}
