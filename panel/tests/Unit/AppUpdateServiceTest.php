<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use NimVor\Services\AppUpdateService;
use PHPUnit\Framework\TestCase;

final class AppUpdateServiceTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/nim-appupd-' . bin2hex(random_bytes(4)) . '/app-updates.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @rmdir(dirname($this->file));
    }

    /** @param array<string, array{0: int, 1: ?string}> $answers */
    private function svc(array $answers, array &$asked = []): AppUpdateService
    {
        return new AppUpdateService($this->file, function (string $url) use ($answers, &$asked): array {
            $asked[] = $url;
            return $answers[$url] ?? [404, null];
        });
    }

    public function testFeedsAreReadAndOnlyNewerVersionsAreReported(): void
    {
        $svc = $this->svc([
            'https://api.wordpress.org/core/version-check/1.7/' => [200, '{"offers":[{"response":"upgrade","current":"6.6.1","version":"6.6.1"}]}'],
            'https://api.github.com/repos/go-gitea/gitea/releases/latest' => [200, '{"tag_name":"v1.22.3","prerelease":false,"draft":false}'],
            'https://api.github.com/repos/ClickHouse/ClickHouse/releases/latest' => [200, '{"tag_name":"v24.8.4.13-lts"}'],
            'https://api.github.com/repos/cloudreve/Cloudreve/releases/latest' => [200, '{"tag_name":"4.0.0-beta","prerelease":true}'],
        ]);
        self::assertTrue($svc->due());
        $v = $svc->refresh();
        self::assertSame(['wordpress' => '6.6.1', 'gitea' => '1.22.3', 'clickhouse' => '24.8.4.13'], $v);
        self::assertFalse($svc->due());

        self::assertSame('6.6.1', $svc->newer('wordpress', '6.5.2'));
        self::assertNull($svc->newer('wordpress', '6.6.1'), 'the same version is current');
        self::assertNull($svc->newer('wordpress', '6.7.0'), 'a newer installed version is not an update');
        self::assertNull($svc->newer('wordpress', ''), 'an unknown installed version is neither');
        self::assertSame('1.22.3', $svc->newer('gitea', 'v1.21.0'));
        self::assertNull($svc->newer('cloudreve', '3.0.0'), 'a pre-release is never offered');
        self::assertNull($svc->newer('drupal', '10.0'), 'an application without a feed has no answer');
    }

    public function testAFeedThatDoesNotAnswerKeepsTheLastKnownValue(): void
    {
        $this->svc(['https://api.wordpress.org/core/version-check/1.7/' => [200, '{"offers":[{"current":"6.6.1"}]}']])->refresh();
        $down = $this->svc([]);
        $down->refresh();
        self::assertSame('6.6.1', $down->cached()['versions']['wordpress']);
    }

    public function testAReleaseIsComparedOnlyAsFarAsAnImageTagGoes(): void
    {
        $svc = $this->svc(['https://api.github.com/repos/TryGhost/Ghost/releases/latest' => [200, '{"tag_name":"v6.9.2"}']]);
        $svc->refresh();
        self::assertNull($svc->newerThanTag('ghost', '6'), '6 already means the newest 6.x');
        self::assertNull($svc->newerThanTag('ghost', '6.9-alpine'));
        self::assertSame('6.9.2', $svc->newerThanTag('ghost', '6.8'));
        self::assertSame('6.9.2', $svc->newerThanTag('ghost', '5'));
        self::assertNull($svc->newerThanTag('ghost', 'latest'));
    }

    public function testVersionTextIsNormalised(): void
    {
        self::assertSame('6.5.2', AppUpdateService::normalize('WordPress 6.5.2'));
        self::assertSame('24.8.4.13', AppUpdateService::normalize('v24.8.4.13-lts'));
        self::assertNull(AppUpdateService::normalize('latest'));
    }
}
