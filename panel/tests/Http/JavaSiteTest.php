<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** A Java (Tomcat) website: a proxy to Tomcat's connector, one Tomcat application per website. */
final class JavaSiteTest extends HttpTestCase
{
    /** @var array<string, mixed> */
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = (array) $this->app->container->get(UserRepository::class)->find($this->seedUser('admin', 'admin'));
        $this->login('admin');
        $this->agent->succeedAny();
        $this->agent->succeed('tomcat.status', ['installed' => true, 'running' => true, 'proxy_target' => 'http://127.0.0.1:8080']);
    }

    private function create(string $domain, string $context = 'ROOT'): int
    {
        return $this->app->container->get(WebsiteService::class)->create(['domain' => $domain, 'kind' => 'java', 'java_context' => $context], $this->admin);
    }

    public function testAJavaSiteIsAProxyToTomcatWithItsContextAsThePath(): void
    {
        $id = $this->create('shop.test', 'shop');
        $site = $this->app->container->get(\NimVor\Repositories\WebsiteRepository::class)->find(1, $id, null);
        self::assertSame('proxy', $site['kind']);
        self::assertSame('java:tomcat', $site['app_runtime']);
        self::assertSame('http://127.0.0.1:8080/shop/', $site['proxy_pass']);
        self::assertSame('shop', WebsiteService::javaContext($site));
        self::assertStringContainsString('"proxy_pass":"http:\/\/127.0.0.1:8080\/shop\/"', (string) json_encode($this->lastCall('sites.apply')));

        $root = $this->create('root.test');
        $r = $this->app->container->get(\NimVor\Repositories\WebsiteRepository::class)->find(1, $root, null);
        self::assertSame('http://127.0.0.1:8080', $r['proxy_pass']);
        self::assertSame('ROOT', WebsiteService::javaContext($r));
    }

    public function testTheMenuShowsTheJavaPageOnlyForJavaSites(): void
    {
        $java = $this->create('shop.test', 'shop');
        $php = $this->app->container->get(WebsiteService::class)->create(['domain' => 'plain.test', 'kind' => 'php', 'php_version' => '8.3'], $this->admin);
        self::assertStringContainsString('/sites/' . $java . '/java', $this->request('GET', '/sites/' . $java . '/redirects')->body());
        self::assertStringNotContainsString('/sites/' . $php . '/java', $this->request('GET', '/sites/' . $php . '/redirects')->body());
        self::assertSame(404, $this->request('GET', '/sites/' . $php . '/java')->status());
        self::assertStringNotContainsString('/sites/' . $java . '/upstream', $this->request('GET', '/sites/' . $java . '/redirects')->body(), 'Tomcat is one backend, not a pool');
        self::assertStringContainsString('shop', $this->request('GET', '/sites/' . $java . '/java')->body());
    }

    public function testABadOrTakenContextAndMissingTomcatAreRefused(): void
    {
        $this->create('shop.test', 'shop');
        foreach (['shop' => 'already serves', '../x' => 'Use the application', 'manager' => 'Use the application', 'a b' => 'Use the application'] as $ctx => $msg) {
            try {
                $this->create('other' . md5($ctx) . '.test', $ctx);
                self::fail('accepted ' . $ctx);
            } catch (\NimVor\Support\ValidationException $e) {
                self::assertStringContainsString($msg, (string) ($e->errors()['java_context'] ?? ''));
            }
        }
        $this->agent->succeed('tomcat.status', ['installed' => false, 'running' => false]);
        try {
            $this->create('nojava.test', 'app');
            self::fail('Tomcat is not running');
        } catch (\NimVor\Support\ValidationException $e) {
            self::assertStringContainsString('Tomcat is not installed', (string) ($e->errors()['kind'] ?? ''));
        }
    }

    public function testDeployingSendsTheArchiveOfThisWebsiteOnly(): void
    {
        $id = $this->create('shop.test', 'shop');
        $this->post('/sites/' . $id . '/java/deploy', ['war' => 'public_html/app.war']);
        self::assertStringContainsString('handed to Tomcat', (string) $this->flash('success'));
        $call = $this->lastCall('tomcat.deploy');
        $params = $call['params'] ?? $call;
        self::assertSame('shop', $params['context']);
        self::assertSame('/home/nimvor/shop.test', $params['root']);
        self::assertSame('/home/nimvor/shop.test/public_html/app.war', $params['war']);
        $before = $this->calls('tomcat.deploy');
        foreach (['../other.test/a.war', 'public_html/app.txt', 'public_html/../../x.war', ''] as $bad) {
            $this->post('/sites/' . $id . '/java/deploy', ['war' => $bad]);
        }
        self::assertSame($before, $this->calls('tomcat.deploy'), 'a path outside the website must not reach the agent');
        $this->post('/sites/' . $id . '/java/undeploy');
        $u = $this->lastCall('tomcat.undeploy');
        self::assertSame('shop', ($u['params'] ?? $u)['context']);
    }
}
