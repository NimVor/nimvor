<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use NimVor\Services\PhpFpmProfiles;
use PHPUnit\Framework\TestCase;

final class PhpFpmProfilesTest extends TestCase
{
    public function testRecommendationFollowsMemory(): void
    {
        self::assertSame('small', PhpFpmProfiles::recommend(1024));
        self::assertSame('standard', PhpFpmProfiles::recommend(4096));
        self::assertSame('high', PhpFpmProfiles::recommend(32768));
        self::assertSame('standard', PhpFpmProfiles::recommend(0), 'unknown memory: the middle one, but nothing is applied without memory');
    }

    public function testTheProcessCeilingIsAShareOfMemoryOverTheWorkerSizeWithinBounds(): void
    {
        self::assertSame(8, PhpFpmProfiles::settings('small', 512, 200)['process_max'], 'never fewer than 8');
        self::assertSame(2000, PhpFpmProfiles::settings('high', 4_000_000, 1)['process_max'], 'never more than 2000');
        self::assertSame(28, PhpFpmProfiles::settings('standard', 4096, 50)['process_max']);
        self::assertSame(0, PhpFpmProfiles::settings('standard', 0, 50)['process_max']);
    }

    public function testMeasuredWorkerSizeBeatsTheAssumedOne(): void
    {
        $d = PhpFpmProfiles::describe(['memory_mb' => 4096, 'avg_worker_mb' => 100]);
        self::assertTrue($d['worker_measured']);
        self::assertSame(14, $d['profiles']['standard']['settings']['process_max']);
        $d = PhpFpmProfiles::describe(['memory_mb' => 4096]);
        self::assertFalse($d['worker_measured']);
        self::assertSame(PhpFpmProfiles::DEFAULT_WORKER_MB, $d['worker_mb']);
    }

    public function testCurrentProfileIsDetectedFromTheSavedValues(): void
    {
        $d = PhpFpmProfiles::describe(['memory_mb' => 8192]);
        self::assertSame('default', PhpFpmProfiles::current([], $d));
        self::assertSame('high', PhpFpmProfiles::current($d['profiles']['high']['settings'], $d));
        self::assertSame('custom', PhpFpmProfiles::current(['process_max' => 5] + $d['profiles']['high']['settings'], $d));
        self::assertSame('custom', PhpFpmProfiles::current(['process_max' => 128], $d));
    }
}
