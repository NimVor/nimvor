<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Tests\Support\SiteTestCase;

/** The product pages of applications and add-ons, and what every product page shares. */
final class ProductPagesTest extends SiteTestCase
{
    public function testEveryApplicationHasAPageLinkedFromTheList(): void
    {
        $apps = require dirname(__DIR__, 2) . '/content/apps.php';
        self::assertGreaterThanOrEqual(50, count($apps));
        $list = $this->get('/apps');
        self::assertSame(200, $list->status);
        self::assertStringContainsString('data-filter', $list->body);
        $seen = [];
        foreach ($apps as $a) {
            self::assertArrayNotHasKey($a['slug'], $seen, 'duplicate ' . $a['slug']);
            $seen[$a['slug']] = true;
            self::assertStringContainsString('href="/apps/' . $a['slug'] . '"', $list->body, $a['slug']);
            $res = $this->get('/apps/' . $a['slug']);
            self::assertSame(200, $res->status, $a['slug']);
            self::assertStringContainsString(htmlspecialchars($a['name'], ENT_QUOTES), $res->body);
            foreach (['Install with NimVor', 'Backup and restore', 'Frequently asked questions', 'On this page'] as $part) {
                self::assertStringContainsString($part, $res->body, $a['slug'] . ' ' . $part);
            }
        }
        self::assertSame(404, $this->get('/apps/nope')->status);
    }

    public function testEveryAddOnHasAPageAndItsRelatedOnesExist(): void
    {
        $addons = require dirname(__DIR__, 2) . '/content/addons.php';
        $slugs = array_column($addons, 'slug');
        self::assertSame($slugs, array_values(array_unique($slugs)));
        $list = $this->get('/addons');
        self::assertSame(200, $list->status);
        foreach ($addons as $a) {
            self::assertStringContainsString('href="/addons/' . $a['slug'] . '"', $list->body, $a['slug']);
            foreach (['faq', 'steps', 'audience', 'features', 'pros', 'cons', 'related'] as $k) {
                self::assertNotEmpty($a[$k], $a['slug'] . ' ' . $k);
            }
            foreach ($a['related'] as $rel) {
                self::assertContains($rel, $slugs, $a['slug'] . ' relates to a missing add-on');
            }
            $res = $this->get('/addons/' . $a['slug']);
            self::assertSame(200, $res->status, $a['slug']);
            $hasGuide = is_file(dirname(__DIR__, 2) . '/content/guides/addons/' . $a['slug'] . '.md');
            foreach ($hasGuide ? ['On this page', 'Frequently asked questions'] : ['On this page', 'Who it is for', 'Frequently asked questions'] as $part) {
                self::assertStringContainsString($part, $res->body, $a['slug'] . ' ' . $part);
            }
        }
        self::assertSame(404, $this->get('/addons/nope')->status);
    }

    public function testEveryServiceAndFeatureHasQuestionsAndStepsAndAnswersMarkup(): void
    {
        $services = require dirname(__DIR__, 2) . '/content/services.php';
        $extras = require dirname(__DIR__, 2) . '/content/service-extras.php';
        foreach ($services as $s) {
            self::assertNotEmpty($extras[$s['slug']]['faq'] ?? [], $s['slug'] . ' has questions');
            self::assertCount(3, $extras[$s['slug']]['steps'] ?? [], $s['slug'] . ' has three steps');
            self::assertNotEmpty($extras[$s['slug']]['audience'] ?? [], $s['slug'] . ' has an audience');
        }
        $groups = require dirname(__DIR__, 2) . '/content/features.php';
        $fx = require dirname(__DIR__, 2) . '/content/feature-extras.php';
        foreach ($groups as [$slug]) {
            self::assertNotEmpty($fx[$slug]['faq'] ?? [], $slug . ' has questions');
        }
        foreach (['/services/nginx', '/services/php'] as $path) {
            $body = $this->get($path)->body;
            self::assertStringContainsString('"@type":"FAQPage"', $body, $path . ': search engines read the questions');
            self::assertStringContainsString('<details>', $body);
        }
    }

    public function testNoProductPageUsesAnInlineScriptOrAClaimAboutOpenLiteSpeed(): void
    {
        foreach (['/services/nginx', '/apps/wordpress', '/addons/modsecurity', '/features/websites'] as $path) {
            $body = $this->get($path)->body;
            self::assertDoesNotMatchRegularExpression('#<script(?![^>]*(src=|type="application/ld\+json"))#', $body, $path . ' has an inline script');
            self::assertStringNotContainsStringIgnoringCase('openlitespeed', $body, $path);
        }
    }
}
