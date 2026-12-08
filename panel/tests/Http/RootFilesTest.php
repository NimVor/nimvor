<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** The administrator's root file manager: every website's folder under one root, each handled by that website's own file manager. */
final class RootFilesTest extends HttpTestCase
{
    private const API = '/admin/files/api';

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (array) $this->app->container->get(UserRepository::class)->find($this->seedUser('admin', 'admin'));
        $this->login('admin');
        $svc = $this->app->container->get(WebsiteService::class);
        $svc->create(['domain' => 'shop.test', 'kind' => 'php', 'php_version' => '8.3'], $admin);
        $svc->create(['domain' => 'blog.test', 'kind' => 'php', 'php_version' => '8.3'], $admin);
        $this->agent->succeedAny();
    }

    /** @return array<string, mixed> */
    private function api(array $body): array
    {
        return (array) json_decode($this->post(self::API, $body)->body(), true);
    }

    public function testThePageIsInTheMenuAndUsesTheRootEndpoints(): void
    {
        $body = $this->request('GET', '/admin/files')->body();
        self::assertStringContainsString('data-api="/admin/files/api"', $body);
        self::assertStringContainsString('All websites', $body);
        self::assertStringContainsString('/admin/files', $this->request('GET', '/server/web-server')->body(), 'in the Server menu');
    }

    public function testTheRootListsTheWebsitesAsFolders(): void
    {
        $r = $this->api(['op' => 'list', 'path' => '']);
        self::assertTrue($r['success']);
        self::assertSame(['blog.test', 'shop.test'], array_column($r['data'], 'name'));
        self::assertSame('dir', $r['data'][0]['type']);
        self::assertSame(0, $this->calls('files.list'), 'the list of websites needs no agent call');
    }

    public function testAPathStartsWithTheWebsiteAndTheRestGoesToItsOwnFileManager(): void
    {
        $this->agent->succeed('files.list', [['name' => 'index.php', 'type' => 'file', 'size' => 3, 'mode' => '0644', 'mtime' => '2026-01-01T00:00:00Z']]);
        $this->api(['op' => 'list', 'path' => 'shop.test/public_html']);
        $call = $this->lastCall('files.list');
        $p = $call['params'] ?? $call;
        self::assertSame('shop.test', $p['domain']);
        self::assertSame('public_html', $p['path']);

        $this->api(['op' => 'write', 'path' => 'blog.test/public_html/a.txt', 'content' => 'x']);
        $p = $this->lastCall('files.write');
        $p = $p['params'] ?? $p;
        self::assertSame('blog.test', $p['domain']);
        self::assertSame('public_html/a.txt', $p['path']);

        $this->api(['op' => 'delete', 'paths' => ['shop.test/tmp/a', 'shop.test/tmp/b']]);
        $p = $this->lastCall('files.delete');
        $p = $p['params'] ?? $p;
        self::assertSame(['tmp/a', 'tmp/b'], $p['paths']);
    }

    public function testSearchResultsComeBackWithPathsFromTheRoot(): void
    {
        $this->agent->succeed('files.search', [['name' => 'a.php', 'type' => 'file', 'path' => 'public_html/a.php']]);
        $r = $this->api(['op' => 'search', 'path' => 'shop.test', 'query' => 'a']);
        self::assertSame('shop.test/public_html/a.php', $r['data'][0]['path']);
    }

    public function testWhatMustBeRefusedNeverReachesTheAgent(): void
    {
        $before = count($this->agent->requests);
        foreach ([
            ['op' => 'copy', 'from' => 'shop.test/public_html/a', 'to' => 'blog.test/public_html/a'],
            ['op' => 'rename', 'from' => 'shop.test/a', 'to' => 'blog.test/a'],
            ['op' => 'delete', 'paths' => ['shop.test/a', 'blog.test/b']],
            ['op' => 'delete', 'paths' => ['shop.test']],
            ['op' => 'rename', 'from' => 'shop.test', 'to' => 'shop.test/x'],
            ['op' => 'mkdir', 'path' => 'new-folder'],
            ['op' => 'write', 'path' => 'unknown.test/a.txt', 'content' => 'x'],
            ['op' => 'list', 'path' => '../etc'],
            ['op' => 'list', 'path' => 'shop.test/../blog.test'],
            ['op' => 'search', 'path' => '', 'query' => 'a'],
            ['op' => 'trash_empty', 'path' => 'shop.test'],
            ['op' => 'replace', 'path' => 'shop.test', 'query' => 'a'],
        ] as $body) {
            $r = $this->api($body);
            self::assertFalse($r['success'] ?? true, json_encode($body) . ' must be refused');
        }
        self::assertSame($before, count($this->agent->requests));
    }

    public function testAnArchiveMayUnpackIntoTheWebsiteFolderItself(): void
    {
        $r = $this->api(['op' => 'extract', 'path' => 'shop.test/public_html/a.zip', 'dest' => 'shop.test']);
        self::assertTrue($r['success'] ?? false, json_encode($r));
        $p = $this->lastCall('files.extract');
        $p = $p['params'] ?? $p;
        self::assertSame('', $p['dest'] ?? '');
    }

    public function testCustomersAndResellersCannotUseIt(): void
    {
        $this->post('/logout');
        $this->seedUser('cust', 'customer');
        $this->login('cust');
        self::assertContains($this->request('GET', '/admin/files')->status(), [302, 403, 404]);
        $res = $this->post(self::API, ['op' => 'list', 'path' => '']);
        self::assertContains($res->status(), [302, 403, 404]);
        self::assertStringNotContainsString('shop.test', $res->body());
    }
}
