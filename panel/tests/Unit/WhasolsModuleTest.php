<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The billing-platform server module (integrations/whasols) has its own tests against a fake panel; this keeps them in the suite. */
final class WhasolsModuleTest extends TestCase
{
    public function testTheModuleTestsPass(): void
    {
        $run = dirname(__DIR__, 3) . '/integrations/whasols/tests/run.php';
        self::assertFileExists($run);
        exec('php ' . escapeshellarg($run) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertStringContainsString('OK:', implode("\n", $out));
    }

    public function testTheWhmcsModuleTestsPass(): void
    {
        $run = dirname(__DIR__, 3) . '/integrations/whmcs/tests/run.php';
        self::assertFileExists($run);
        exec('php ' . escapeshellarg($run) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertStringContainsString('OK:', implode("\n", $out));
    }

    public function testEveryFileOfTheModuleIsValidPhp(): void
    {
        foreach (array_merge(glob(dirname(__DIR__, 3) . '/integrations/whasols/modules/servers/nimvor/*.php') ?: [], glob(dirname(__DIR__, 3) . '/integrations/whmcs/modules/servers/nimvor/*.php') ?: []) as $f) {
            exec('php -l ' . escapeshellarg($f) . ' 2>&1', $out, $code);
            self::assertSame(0, $code, $f);
        }
    }
}
