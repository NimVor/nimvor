<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Tests\Support\SiteTestCase;

/** Every service, application and add-on has its own icon, and the pages show it. */
final class CatalogIconsTest extends SiteTestCase
{
    public function testEveryEntryHasItsOwnIconFile(): void
    {
        $root = dirname(__DIR__, 2);
        $missing = [];
        foreach (['services' => 'services', 'apps' => 'apps', 'addons' => 'addons'] as $kind => $file) {
            foreach (require $root . '/content/' . $file . '.php' as $e) {
                $png = $root . '/public/assets/img/' . $kind . '/' . $e['slug'] . '.png';
                if (!is_file($png) || @getimagesize($png) === false) {
                    $missing[] = $kind . '/' . $e['slug'];
                }
            }
        }
        self::assertSame([], $missing, 'entries without an icon');
    }

    public function testListsAndGuidesShowTheIconInsteadOfTheGenericOne(): void
    {
        foreach (['/apps' => '/assets/img/apps/wordpress.png', '/addons' => '/assets/img/addons/modsecurity.png', '/services' => '/assets/img/services/nginx.png', '/apps/wordpress' => '/assets/img/apps/wordpress.png'] as $url => $icon) {
            $res = $this->get($url);
            self::assertSame(200, $res->status, $url);
            self::assertStringContainsString($icon, $res->body, $url);
        }
        self::assertStringNotContainsString('class="tile-icon"', $this->get('/apps')->body, 'the shared placeholder is gone from the application list');
    }
}
