<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Services\Catalog;
use NimVorSite\Tests\Support\SiteTestCase;

/** Every product page: its links resolve, its metadata is its own, and its structure is sound. */
final class GuideLinksTest extends SiteTestCase
{
    /** @return list<string> */
    private function pages(): array
    {
        $root = dirname(__DIR__, 2);
        $paths = [];
        foreach (Catalog::KINDS as $kind => [, , $prefix]) {
            $paths[] = $prefix;
            foreach (array_keys((new Catalog($root))->all($kind)) as $slug) {
                $paths[] = $prefix . '/' . $slug;
            }
        }
        return $paths;
    }

    public function testEveryInternalLinkOnEveryProductPageResolves(): void
    {
        $seen = [];
        $bad = [];
        foreach ($this->pages() as $path) {
            $body = $this->get($path)->body;
            preg_match_all('/href="(\/[^"#?]*)/', $body, $m);
            foreach (array_unique($m[1]) as $href) {
                if (isset($seen[$href]) || str_starts_with($href, '/assets/') || str_starts_with($href, '/docs/') || $href === '/docs' || $href === '/api-reference' || str_starts_with($href, '/api-reference/')) {
                    continue; // assets are files; /docs and /api-reference are read from GitHub and are checked by their own tests
                }
                $seen[$href] = $this->get($href)->status;
                if ($seen[$href] >= 400) {
                    $bad[] = $path . ' → ' . $href . ' (' . $seen[$href] . ')';
                }
            }
        }
        self::assertSame([], $bad, "broken links:\n" . implode("\n", $bad));
        self::assertGreaterThan(40, count($seen));
    }

    public function testTitlesAndDescriptionsAreUniqueAndEveryPageHasItsMetadata(): void
    {
        $titles = [];
        $descs = [];
        foreach ($this->pages() as $path) {
            $body = $this->get($path)->body;
            self::assertSame(1, preg_match('#<title>([^<]+)</title>#', $body, $t), $path . ' has a title');
            self::assertSame(1, preg_match('#<meta name="description" content="([^"]{40,})"#', $body, $d), $path . ' has a description');
            self::assertStringContainsString('<link rel="canonical" href="https://nimvor.test' . $path . '">', $body, $path . ' canonical');
            self::assertStringContainsString('<meta property="og:title"', $body, $path);
            self::assertSame(1, substr_count($body, '<h1'), $path . ' has one h1');
            $titles[$t[1]][] = $path;
            $descs[$d[1]][] = $path;
        }
        $dupT = array_filter($titles, static fn (array $p): bool => count($p) > 1);
        $dupD = array_filter($descs, static fn (array $p): bool => count($p) > 1);
        self::assertSame([], $dupT, 'duplicate titles: ' . json_encode($dupT));
        self::assertSame([], $dupD, 'duplicate descriptions: ' . json_encode(array_map(static fn (array $p): array => array_slice($p, 0, 3), $dupD)));
    }

    public function testEveryGuideHasBreadcrumbMarkupAndNoUnlabelledImages(): void
    {
        foreach (glob(dirname(__DIR__, 2) . '/content/guides/*/*.md') ?: [] as $file) {
            $kind = basename(dirname($file));
            $slug = basename($file, '.md');
            $body = $this->get(Catalog::KINDS[$kind][2] . '/' . $slug)->body;
            self::assertStringContainsString('"@type":"BreadcrumbList"', $body, $slug);
            self::assertDoesNotMatchRegularExpression('/<img(?![^>]*\balt=)/', $body, $slug . ' has an image without alt text');
        }
    }

    public function testTheSitemapListsEveryProductPage(): void
    {
        $map = $this->get('/sitemap.xml')->body;
        foreach ($this->pages() as $path) {
            self::assertStringContainsString('<loc>https://nimvor.test' . $path . '</loc>', $map, $path);
        }
    }
}
