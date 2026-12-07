<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Tests\Support\SiteTestCase;

/** The feature pages, the supported-services pages and the credits page. */
final class CatalogPagesTest extends SiteTestCase
{
    public function testEveryFeatureOnTheFeaturesPageLinksToItsOwnPage(): void
    {
        $groups = require dirname(__DIR__, 2) . '/content/features.php';
        $list = $this->get('/features')->body;
        foreach ($groups as [$slug, , $title]) {
            self::assertStringContainsString('href="/features/' . $slug . '"', $list, $slug);
            $res = $this->get('/features/' . $slug);
            self::assertSame(200, $res->status, $slug);
            self::assertStringContainsString($title, $res->body);
            self::assertStringContainsString('class="crumbs"', $res->body, 'breadcrumbs');
            self::assertStringContainsString('On this page', $res->body);
            if (!is_file(dirname(__DIR__, 2) . '/content/guides/features/' . $slug . '.md')) {
                self::assertStringContainsString('Capabilities', $res->body);
            }
            self::assertStringContainsString('Frequently asked questions', $res->body);
            self::assertMatchesRegularExpression('#<meta name="description" content="[^"]{20,}#', $res->body);
        }
    }

    public function testEveryFeatureHasItsDetails(): void
    {
        $groups = require dirname(__DIR__, 2) . '/content/features.php';
        $details = require dirname(__DIR__, 2) . '/content/feature-details.php';
        $slugs = array_column($groups, 0);
        foreach ($slugs as $slug) {
            self::assertArrayHasKey($slug, $details, $slug);
            foreach (['how', 'benefits', 'options', 'related'] as $k) {
                self::assertNotEmpty($details[$slug][$k], $slug . ' ' . $k);
            }
            foreach ($details[$slug]['related'] as $rel) {
                self::assertContains($rel, $slugs, $slug . ' relates to a page that does not exist');
            }
        }
        self::assertSame(404, $this->get('/features/nope')->status);
    }

    public function testTheServicesPageHasAFilterAndEveryServiceHasAPage(): void
    {
        $services = require dirname(__DIR__, 2) . '/content/services.php';
        $list = $this->get('/services');
        self::assertSame(200, $list->status);
        self::assertStringContainsString('data-filter', $list->body);
        self::assertStringNotContainsString('data-carousel', $list->body, 'the scrolling row is gone');
        foreach (['Fully integrated', 'Optional integration', 'Host technology'] as $label) {
            self::assertStringContainsString($label, $list->body);
        }
        $slugs = array_column($services, 'slug');
        self::assertSame($slugs, array_values(array_unique($slugs)));
        foreach ($services as $s) {
            self::assertContains($s['status'], ['integrated', 'optional', 'host'], $s['slug']);
            self::assertStringContainsString('href="/services/' . $s['slug'] . '"', $list->body, $s['slug']);
            $res = $this->get('/services/' . $s['slug']);
            self::assertSame(200, $res->status, $s['slug']);
            // A service with a guide shows the documentation layout; the others show the overview page.
            $parts = is_file(dirname(__DIR__, 2) . '/content/guides/services/' . $s['slug'] . '.md')
                ? ['On this page', 'Frequently asked questions']
                : ['Everything you need to manage', 'How NimVor works with it', 'Versions', 'Advantages', 'Things to know', 'Frequently asked questions'];
            foreach ($parts as $part) {
                self::assertStringContainsString($part, $res->body, $s['slug'] . ' ' . $part);
            }
            foreach ($s['related'] as $rel) {
                self::assertContains($rel, $slugs, $s['slug'] . ' relates to a page that does not exist');
            }
            if (!empty($s['logo'])) {
                self::assertFileExists(dirname(__DIR__, 2) . '/public/assets/img/services/' . $s['logo'] . '.png');
            }
        }
        self::assertSame(404, $this->get('/services/openlitespeed')->status, 'OpenLiteSpeed is only detected, never managed');
        self::assertSame(200, $this->get('/services/apache')->status);
        self::assertSame(200, $this->get('/services/tomcat')->status);
    }

    public function testTheServicesPageMakesNoClaimsAboutSoftwareNimVorDoesNotManage(): void
    {
        $body = $this->get('/services')->body;
        self::assertStringContainsString('not managed by NimVor', $body);
        foreach (['/services/openlitespeed'] as $path) {
            self::assertStringNotContainsString('href="' . $path . '"', $body);
        }
    }

    public function testCreditsNameOnlySourcesThatAreRecorded(): void
    {
        $res = $this->get('/credits');
        self::assertSame(200, $res->status);
        self::assertStringContainsString('devicon', $res->body);
        self::assertStringContainsString('Simple Icons', $res->body);
        self::assertStringContainsString('Flaticon', $res->body);
        self::assertStringContainsString('Dashboard Icons', $res->body);
    }

    public function testTheNewPagesAreInTheSitemapAndNavigation(): void
    {
        $map = $this->get('/sitemap.xml')->body;
        self::assertStringContainsString('/features/websites', $map);
        self::assertStringContainsString('/services/nginx', $map);
        self::assertStringContainsString('/credits', $map);
        self::assertStringContainsString('href="/services"', $this->get('/')->body);
    }

    public function testScreenshotsExistAndAreCaptionedAsADemonstration(): void
    {
        $details = require dirname(__DIR__, 2) . '/content/feature-details.php';
        $services = require dirname(__DIR__, 2) . '/content/services.php';
        $shots = array_filter(array_column($details, 'shot')) + array_filter(array_column($services, 'shot'));
        self::assertNotEmpty($shots);
        foreach ($shots as $shot) {
            self::assertFileExists(dirname(__DIR__, 2) . '/public/assets/img/screens/panel-' . $shot . '.jpg');
        }
        // Guides show screenshots taken from a real NimVor install, captioned with the panel version.
        foreach (['/features/websites', '/services/nginx', '/apps/joomla'] as $path) {
            $page = $this->get($path)->body;
            self::assertStringContainsString('<figure class="shot">', $page, $path);
            self::assertStringContainsString('(NimVor panel', $page, $path . ' names the panel in the caption');
        }
        foreach (glob(dirname(__DIR__, 2) . '/content/guides/*/*.md') ?: [] as $f) {
            preg_match_all('#\((/assets/(?:docs|img/screens)/[^)]+)\)#', (string) file_get_contents($f), $m);
            foreach ($m[1] as $img) {
                self::assertFileExists(dirname(__DIR__, 2) . '/public' . $img, basename($f));
            }
        }
    }
}
