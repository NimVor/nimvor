<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class ContainerImagesTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('op', 'operator');
        $this->seedUser('cust', 'customer');
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function image(array $over = []): array
    {
        return $over + ['engine' => 'docker', 'id' => 'bf8527eb54c3', 'tags' => ['alpine:3.20'], 'digests' => [], 'size_mb' => 7.4, 'created' => '2026-04-16T23:53:26Z', 'os' => 'linux', 'architecture' => 'amd64', 'dangling' => false, 'used_by' => []];
    }

    private function runtimes(): void
    {
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true], ['engine' => 'podman', 'name' => 'Podman', 'installed' => false, 'reachable' => false]]]);
    }

    public function testOnlyPeopleWithTheContainersPermissionUseIt(): void
    {
        $this->runtimes();
        foreach (['op', 'cust'] as $who) {
            $this->login($who);
            self::assertContains($this->request('GET', '/containers/images')->status(), [302, 403], $who);
            foreach (['pull', 'remove', 'prune'] as $p) {
                self::assertContains($this->post("/containers/images/$p", ['runtime' => 'docker', 'image' => 'x'])->status(), [302, 403], "$who $p");
            }
        }
        foreach (['image.pull', 'image.remove', 'image.prune', 'image.list'] as $a) {
            self::assertNull($this->lastCallOrNull($a), $a);
        }
    }

    public function testListShowsImagesWhoUsesThemAndHidesRemoveForUsedOnes(): void
    {
        $this->login('admin');
        $this->runtimes();
        $this->agent->succeed('image.list', ['images' => [$this->image(['used_by' => ['web1']]), $this->image(['id' => '222222222222', 'tags' => ['nginx:1.27']]), $this->image(['id' => '333333333333', 'tags' => [], 'dangling' => true])]]);
        $page = $this->request('GET', '/containers/images')->body();
        foreach (['alpine:3.20', 'nginx:1.27', 'web1', 'no name', 'Clean up unnamed images', 'Remove the image nginx:1.27'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringNotContainsString('Remove the image alpine:3.20', $page);
    }

    public function testSearchShowsEscapedResultsWithADownloadButton(): void
    {
        $this->login('admin');
        $this->runtimes();
        $this->agent->succeed('image.list', ['images' => []]);
        $this->agent->succeed('image.search', ['term' => 'wp', 'results' => [['name' => 'wordpress', 'description' => 'CMS <script>x</script>', 'stars' => 5898, 'official' => true]]]);
        $page = $this->request('GET', '/containers/images', query: ['q' => 'wp'])->body();
        self::assertSame('wp', $this->lastCall('image.search')['term']);
        self::assertStringContainsString('official', $page);
        self::assertStringContainsString('5898', $page);
        self::assertStringContainsString('CMS &lt;script&gt;x&lt;/script&gt;', $page);
        self::assertStringNotContainsString('<script>x', $page);
    }

    public function testPullRemoveAndPruneCallTheAgentWithTheRuntime(): void
    {
        $this->login('admin');
        $this->agent->succeed('image.pull', ['job_id' => '0123456789abcdef']);
        $this->post('/containers/images/pull', ['runtime' => 'docker', 'image' => 'nginx:1.27']);
        self::assertSame(['engine' => 'docker', 'image' => 'nginx:1.27'], $this->lastCall('image.pull'));
        self::assertStringContainsString('Downloading nginx:1.27', (string) $this->flash('success'));
        $this->agent->succeed('image.remove', ['removed' => 'nginx:1.27']);
        $this->post('/containers/images/remove', ['runtime' => 'podman', 'image' => 'nginx:1.27']);
        self::assertSame(['engine' => 'podman', 'image' => 'nginx:1.27'], $this->lastCall('image.remove'));
        $this->agent->succeed('image.prune', ['output' => '']);
        $this->post('/containers/images/prune', ['runtime' => 'docker']);
        self::assertSame(['engine' => 'docker'], $this->lastCall('image.prune'));
        self::assertGreaterThanOrEqual(3, (int) $this->app->container->get(\NimVor\Database\Connection::class)->scalar("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'image.%'"));
    }

    public function testBadRuntimesAndEmptyNamesNeverReachTheAgent(): void
    {
        $this->login('admin');
        $this->post('/containers/images/pull', ['runtime' => 'lxd', 'image' => 'nginx']);
        $this->post('/containers/images/pull', ['runtime' => 'docker', 'image' => '']);
        $this->post('/containers/images/remove', ['runtime' => 'docker; id', 'image' => 'x']);
        $this->post('/containers/images/prune', ['runtime' => '']);
        foreach (['image.pull', 'image.remove', 'image.prune'] as $a) {
            self::assertNull($this->lastCallOrNull($a), $a);
        }
    }

    public function testARefusalFromTheAgentIsShown(): void
    {
        $this->login('admin');
        $this->agent->fail('image.remove', 409, 'conflict', 'The image is used by web1. Remove or recreate those containers first.');
        $this->post('/containers/images/remove', ['runtime' => 'docker', 'image' => 'alpine:3.20']);
        self::assertStringContainsString('used by web1', (string) $this->flash('error'));
    }

    public function testNoRuntimePointsToTheRuntimePage(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'installed' => false, 'reachable' => false]]]);
        self::assertStringContainsString('Install or start Docker or Podman', $this->request('GET', '/containers/images')->body());
    }

    public function testTheRuntimeInTheAddressIsUsedWhenItAnswers(): void
    {
        $this->login('admin');
        $this->agent->succeed('container_runtime.detect', ['runtimes' => [['engine' => 'docker', 'name' => 'Docker', 'reachable' => true], ['engine' => 'podman', 'name' => 'Podman', 'reachable' => true]]]);
        $this->agent->succeed('image.list', ['images' => []]);
        $this->request('GET', '/containers/images', query: ['runtime' => 'podman']);
        self::assertSame('podman', $this->lastCall('image.list')['engine']);
        $this->request('GET', '/containers/images', query: ['runtime' => 'lxd']);
        self::assertSame('docker', $this->lastCall('image.list')['engine']);
    }
}
