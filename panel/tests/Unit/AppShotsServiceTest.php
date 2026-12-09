<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use NimVor\Core\Config;
use NimVor\Services\AppShotsService;
use NimVor\Support\UserFacingException;
use PHPUnit\Framework\TestCase;

final class AppShotsServiceTest extends TestCase
{
    private string $dir;
    private AppShotsService $svc;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/nim-shots-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->svc = new AppShotsService(new Config([]), $this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (glob($this->dir . '/*') ?: [] as $d) {
            rmdir($d);
        }
        rmdir($this->dir);
    }

    private function png(int $w = 200, int $h = 120): string
    {
        $im = imagecreatetruecolor($w, $h);
        $p = tempnam(sys_get_temp_dir(), 'png');
        imagepng($im, $p);
        return $p;
    }

    public function testAnImageIsKeptUnderARandomNameAndListedAndRemoved(): void
    {
        $p = $this->png();
        $name = $this->svc->add('wordpress', $p);
        self::assertMatchesRegularExpression('/^[a-f0-9]{16}\.png$/', $name);
        self::assertSame([$name], $this->svc->list('wordpress'));
        self::assertSame('image/png', $this->svc->find('wordpress', $name)[1]);
        self::assertTrue($this->svc->remove('wordpress', $name));
        self::assertSame([], $this->svc->list('wordpress'));
        unlink($p);
    }

    public function testOnlyRealPicturesAreAccepted(): void
    {
        $bad = tempnam(sys_get_temp_dir(), 'bad');
        file_put_contents($bad, '<?php echo 1; ?>');
        foreach ([[$bad, 'text'], [$this->png(10, 10), 'tiny']] as [$f, $why]) {
            try {
                $this->svc->add('wordpress', $f);
                self::fail($why . ' was accepted');
            } catch (UserFacingException) {
                self::assertSame([], $this->svc->list('wordpress'));
            }
        }
        $svg = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200"><script>alert(1)</script></svg>');
        $this->expectException(UserFacingException::class);
        $this->svc->add('wordpress', $svg);
    }

    public function testAtMostEightPerApplicationAndNamesNeverEscape(): void
    {
        $p = $this->png();
        for ($i = 0; $i < AppShotsService::MAX_PER_APP; $i++) {
            $this->svc->add('joomla', $p);
        }
        try {
            $this->svc->add('joomla', $p);
            self::fail('a ninth was accepted');
        } catch (UserFacingException) {
        }
        self::assertNull($this->svc->find('joomla', '../../etc/passwd'));
        self::assertNull($this->svc->find('../x', 'aaaaaaaaaaaaaaaa.png'));
        self::assertSame([], $this->svc->list('../..'));
        unlink($p);
    }
}
