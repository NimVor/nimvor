<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Tests\Support\SiteTestCase;

/**
 * Every page the sitemap lists is a real, indexable page with its own title and description, a canonical address, one main heading,
 * a described image and the page language. Pages read from GitHub (the documentation, the API reference, releases) have their own tests.
 */
final class SeoQualityTest extends SiteTestCase
{
    /** @return list<string> */
    private function listed(): array
    {
        $xml = $this->get('/sitemap.xml')->body;
        preg_match_all('#<loc>https://nimvor\.test([^<]*)</loc>#', $xml, $m);
        return array_values(array_filter($m[1], static fn (string $p): bool => !str_starts_with($p, '/docs') && !str_starts_with($p, '/api-reference') && !str_starts_with($p, '/resources/releases')));
    }

    public function testSitemapIsValidAndHasNoDuplicates(): void
    {
        $r = $this->get('/sitemap.xml');
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('application/xml', (string) ($r->headers['Content-Type'] ?? ''));
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($r->body), 'well-formed XML');
        $locs = [];
        foreach ($doc->getElementsByTagName('loc') as $n) {
            $locs[] = $n->textContent;
        }
        $this->assertGreaterThan(100, count($locs));
        $this->assertSame($locs, array_values(array_unique($locs)), 'no URL twice');
        $this->assertLessThanOrEqual(50000, count($locs));
    }

    public function testRobotsPointsToTheSitemap(): void
    {
        $this->assertStringContainsString('Sitemap: https://nimvor.test/sitemap.xml', $this->get('/robots.txt')->body);
    }

    public function testEverySitemapPageIsSound(): void
    {
        $titles = [];
        $descriptions = [];
        $problems = [];
        foreach ($this->listed() as $path) {
            $r = $this->get($path);
            if ($r->status !== 200) {
                $problems[] = "$path → {$r->status}";
                continue;
            }
            $b = $r->body;
            $title = preg_match('#<title>([^<]+)</title>#', $b, $t) ? trim(html_entity_decode($t[1])) : '';
            $desc = preg_match('#<meta name="description" content="([^"]*)"#', $b, $d) ? html_entity_decode($d[1]) : '';
            if ($title === '') {
                $problems[] = "$path: no title";
            } elseif (isset($titles[$title])) {
                $problems[] = "$path: same title as {$titles[$title]}";
            }
            $titles[$title] ??= $path;
            if (mb_strlen($desc) < 40) {
                $problems[] = "$path: description missing or too short";
            }
            if (mb_strlen($desc) > 320) {
                $problems[] = "$path: description over 320 characters";
            }
            if (isset($descriptions[$desc]) && $path !== '/') {
                $problems[] = "$path: same description as {$descriptions[$desc]}";
            }
            $descriptions[$desc] ??= $path;
            if (!str_contains($b, '<link rel="canonical" href="https://nimvor.test' . $path . '">') && !($path === '/' && str_contains($b, 'rel="canonical" href="https://nimvor.test"'))) {
                $problems[] = "$path: canonical missing or wrong";
            }
            if (substr_count($b, '<h1') !== 1) {
                $problems[] = "$path: " . substr_count($b, '<h1') . ' h1 elements';
            }
            if (!preg_match('#<html[^>]*\slang="#', $b)) {
                $problems[] = "$path: no html lang";
            }
            if (preg_match('#<img(?![^>]*\balt=)[^>]*>#i', $b)) {
                $problems[] = "$path: image without alt";
            }
            if (preg_match('#<meta name="robots"[^>]*noindex#i', $b)) {
                $problems[] = "$path: listed in the sitemap but noindex";
            }
        }
        $this->assertSame([], $problems, implode("\n", $problems));
    }
}
