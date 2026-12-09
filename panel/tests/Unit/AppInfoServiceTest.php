<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class AppInfoServiceTest extends TestCase
{
    public function testEveryCatalogSlugHasCuratedFactsAndATile(): void
    {
        $info = require dirname(__DIR__, 2) . '/resources/apps/info.php';
        self::assertNotEmpty($info);
        foreach ($info as $slug => $row) {
            self::assertNotSame('', (string) ($row['author'] ?? ''), $slug);
            self::assertMatchesRegularExpression('#^https://#', (string) ($row['site'] ?? ''), $slug);
            self::assertNotEmpty($row['features'] ?? [], $slug);
            self::assertFileExists(dirname(__DIR__, 2) . '/public/assets/img/apps/' . $slug . '.png', $slug);
        }
    }
}
