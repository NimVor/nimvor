<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Services\NewFeatures;
use NimVor\Tests\Support\HttpTestCase;

/** The "New" badges (what came with the last two updates applied here) and the pages the search (Ctrl+K) finds. */
final class NewBadgesAndSearchTest extends HttpTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        // The running version is fixed, so the test does not change with each release.
        $this->config = ['app' => ['version' => '2.43.0']];
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->db = $this->app->container->get(Connection::class);
        $this->db->run('DELETE FROM version_history');
    }

    /** @param list<string> $history oldest first */
    private function routesFor(array $history, string $current): array
    {
        $this->db->run('DELETE FROM version_history');
        foreach ($history as $v) {
            $this->db->run('INSERT INTO version_history (version, seen_at) VALUES (?, ?)', [$v, gmdate('c')]);
        }
        return (new NewFeatures($this->db, $current))->routes();
    }

    public function testAPageIsNewForTheLastTwoUpdatesOnly(): void
    {
        // Updated 2.41.0 → 2.42.0 → 2.43.0: both updates' pages are new.
        self::assertEqualsCanonicalizing(['mail.reputation', 'plugins.store'], $this->routesFor(['2.41.0', '2.42.0', '2.43.0'], '2.43.0'));
        // One more update (a patch): the oldest of the three updates drops out.
        self::assertSame(['plugins.store'], $this->routesFor(['2.41.0', '2.42.0', '2.42.1', '2.43.0'], '2.43.0'));
        // Two updates later still: nothing from 2.42.0 or 2.43.0.
        self::assertSame([], $this->routesFor(['2.42.0', '2.43.0', '2.43.1', '2.43.2'], '2.43.2'));
        // One update applied: what it brought, including releases it skipped over.
        self::assertEqualsCanonicalizing(['mail.reputation', 'plugins.store'], $this->routesFor(['2.41.0', '2.43.0'], '2.43.0'));
        // Only the version now running recorded (no update seen): none.
        self::assertSame([], $this->routesFor(['2.40.0'], '2.40.0'));
    }

    public function testAPanelWithoutAHistoryIsTakenToHaveComeFromTheSeedVersion(): void
    {
        $svc = new NewFeatures($this->db, '2.43.0');
        self::assertEqualsCanonicalizing(['mail.reputation', 'plugins.store'], $svc->routes());
        self::assertSame(['2.41.0', '2.43.0'], array_column($this->db->fetchAll('SELECT version FROM version_history ORDER BY id'), 'version'));
        self::assertSame(1, (int) $this->db->scalar('SELECT assumed FROM version_history ORDER BY id LIMIT 1'));
        // Recorded once: asking again, or a new request, adds nothing; a new version adds one row.
        (new NewFeatures($this->db, '2.43.0'))->routes();
        self::assertSame(2, (int) $this->db->scalar('SELECT COUNT(*) FROM version_history'));
        (new NewFeatures($this->db, '2.44.0'))->routes();
        self::assertSame(3, (int) $this->db->scalar('SELECT COUNT(*) FROM version_history'));
    }

    public function testTheSidebarAndTheSearchShowTheBadgeAndFindThePages(): void
    {
        $this->routesFor(['2.41.0', '2.42.0', '2.43.0'], '2.43.0');
        $this->agent->succeed('mail.status', ['installed' => [], 'configured' => false]);
        $page = $this->request('GET', '/')->body();
        // Sending reputation and the Plugin store are menu pages now, and New.
        self::assertMatchesRegularExpression('#<a class="nim-subnav-link"[^>]*href="/mail/reputation"[^>]*><span>Sending reputation</span><span class="nim-new"#', $page);
        self::assertMatchesRegularExpression('#href="/admin/plugins/store"[^>]*><span>Plugin store</span><span class="nim-new"#', $page);
        // The search holds them, and pages that were in no menu.
        self::assertStringContainsString('data-search="email sending reputation', mb_strtolower($page));
        foreach (['Redis key browser', 'PostgreSQL backups', 'Name servers', 'IP address ranges', 'Live resource usage', 'Feature Manager', 'Certificate signing request', 'Telemetry'] as $label) {
            self::assertStringContainsString($label, $page, $label . ' is not in the search');
        }
        // Pages from older updates are not marked.
        self::assertStringNotContainsString('<span>Installed plugins</span><span class="nim-new"', $page);
    }

    public function testACustomerSeesNoAdminPagesInTheSearch(): void
    {
        $this->seedUser('cust', 'customer');
        $this->login('cust');
        $page = $this->request('GET', '/websites')->body();
        foreach (['Sending reputation', 'Plugin store', 'Name servers', 'Redis key browser'] as $label) {
            self::assertStringNotContainsString($label, $page, $label);
        }
    }
}
