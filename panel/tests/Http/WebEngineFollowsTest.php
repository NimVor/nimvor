<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

/**
 * The pages that name the web server follow a switch: with Apache serving, the dashboard card, the Websites list and the pages that
 * configure Nginx say so instead of showing Nginx (reported after a successful switch on a real server).
 */
final class WebEngineFollowsTest extends HttpTestCase
{
    private function engine(string $active): void
    {
        $this->agent->succeed('webserver.status', [
            'default' => 'nginx', 'active' => $active, 'ports' => [80, 443], 'switch_available' => false, 'readiness' => [], 'capabilities' => [], 'conflicts' => [], 'listeners' => [], 'listeners_known' => true,
            'engines' => [
                ['id' => 'nginx', 'name' => 'Nginx', 'installed' => true, 'version' => '1.24.0', 'unit' => 'nginx.service', 'running' => $active === 'nginx', 'enabled' => true, 'managed' => true, 'config_ok' => true],
                ['id' => 'apache', 'name' => 'Apache HTTP Server', 'installed' => true, 'version' => '2.4.58', 'unit' => 'nimvor-apache.service', 'running' => $active === 'apache', 'enabled' => $active === 'apache', 'managed' => true, 'config_ok' => true],
            ],
        ]);
        $this->agent->succeed('nginx.status', ['installed' => true, 'running' => $active === 'nginx', 'config_ok' => true, 'config_error' => '', 'tuning' => []]);
        $this->agent->succeed('discovery.inventory', ['websites' => ['nginx_version' => '1.24.0', 'catch_all_vhosts' => 0, 'warnings' => [], 'websites' => []]]);
        $this->agent->succeed('php.fpm_health', ['versions' => []]);
        $this->agent->succeed('security.pending', ['pending' => null]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
    }

    public function testTheWebsitesListNamesTheActiveWebServer(): void
    {
        $this->engine('apache');
        $page = $this->request('GET', '/websites')->body();
        self::assertStringContainsString('Apache 2.4.58', $page);
        self::assertStringNotContainsString('Nginx 1.24.0', $page, 'the chip beside Add site no longer names Nginx');
        self::assertStringContainsString('href="/server/web-server"', $page);
        self::assertStringContainsString('Add site', $page);
    }

    public function testTheWebsitesListStillShowsNginxWhenNginxServes(): void
    {
        $this->engine('nginx');
        $page = $this->request('GET', '/websites')->body();
        self::assertStringContainsString('Nginx 1.24.0', $page);
        self::assertStringNotContainsString('Apache 2.4.58', $page);
    }

    public function testTheDashboardWebCardDescribesApacheWhileApacheServes(): void
    {
        $this->engine('apache');
        $html = (string) ((array) json_decode($this->request('GET', '/dashboard/popover/web')->body(), true))['html'];
        self::assertStringContainsString('Apache', $html);
        self::assertStringNotContainsString('status module, which is not enabled', $html, 'Nginx-only remark');
        self::assertStringContainsString('href="/server/web-server"', $html, 'the card links to the page that manages the active server');
        self::assertStringNotContainsString('href="/nginx"', $html);
    }

    public function testTheDashboardWebCardStillDescribesNginxWhenNginxServes(): void
    {
        $this->engine('nginx');
        $html = (string) ((array) json_decode($this->request('GET', '/dashboard/popover/web')->body(), true))['html'];
        self::assertStringContainsString('Nginx', $html);
        self::assertStringContainsString('href="/nginx"', $html);
    }

    public function testThePagesThatConfigureNginxSaySoWhileApacheServes(): void
    {
        $this->engine('apache');
        $page = $this->request('GET', '/nginx')->body();
        self::assertStringContainsString('Apache is the web server now.', $page);
        self::assertStringContainsString('configure Nginx, which is not serving', $page);
    }

    public function testThePagesThatConfigureNginxHaveNoNoticeWhileNginxServes(): void
    {
        $this->engine('nginx');
        self::assertStringNotContainsString('is the web server now.', $this->request('GET', '/nginx')->body());
    }

    public function testAnAgentThatCannotSayLeavesNginxAsBefore(): void
    {
        $this->agent->fail('webserver.status', 404, 'unknown_action', 'The requested action does not exist.');
        $this->agent->succeed('discovery.inventory', ['websites' => ['nginx_version' => '1.24.0', 'catch_all_vhosts' => 0, 'warnings' => [], 'websites' => []]]);
        $this->agent->succeed('security.pending', ['pending' => null]);
        $page = $this->request('GET', '/websites')->body();
        self::assertStringContainsString('Nginx 1.24.0', $page, 'an older agent: the page behaves as it did');
    }
}
