<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Tests\Support\SiteTestCase;

/** The bar above the menu: the newest post on the left, GitHub, the family and Sponsor on the right. */
final class NewsBarTest extends SiteTestCase
{
    public function testItShowsTheNewestPostAndTheLinks(): void
    {
        $this->app->posts->save(null, 'older-post', 'An older post', 'x', 'Body', 'published', null);
        $this->app->posts->save(null, 'newest-post', 'The newest post', 'x', 'Body', 'published', null);
        $this->app->db->run("UPDATE posts SET published_at = '2020-01-01 00:00:00' WHERE slug = 'older-post'");
        $this->app->db->run("UPDATE posts SET published_at = '2026-01-02 00:00:00' WHERE slug = 'newest-post'");
        $this->app->cache->delete('site:latest-news');
        $body = $this->get('/')->body;
        self::assertStringContainsString('class="announce-news"', $body);
        self::assertStringContainsString('href="/resources/blog/newest-post">The newest post</a>', $body);
        self::assertStringNotContainsString('An older post</a><time', $body);
        self::assertStringContainsString('2026-01-02', $body);
        self::assertStringContainsString('href="https://github.com/NimVor/nimvor"', $body);
        self::assertStringContainsString('<a class="announce-family" href="https://whasys.com" rel="noopener">A <strong>WhaSys</strong> family project</a>', $body);
        self::assertStringContainsString('class="announce-sponsor" href="/resources/sponsors"', $body);
        self::assertSame($body === '' ? 0 : 1, substr_count($body, 'class="announce"'), 'one bar per page');
    }

    public function testWithoutPostsTheBarStillSaysWhatNimVorIs(): void
    {
        $this->app->cache->delete('site:latest-news');
        $body = $this->get('/')->body;
        self::assertStringContainsString('NimVor is free and open source under the MIT licence.', $body);
        self::assertStringContainsString('announce-sponsor', $body);
    }

    public function testItIsOnEveryPage(): void
    {
        foreach (['/services', '/features', '/resources/sponsors'] as $path) {
            self::assertStringContainsString('class="announce-links"', $this->get($path)->body, $path);
        }
    }
}
