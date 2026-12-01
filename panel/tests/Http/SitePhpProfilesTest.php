<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\SitePhpProfiles;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** Process-manager profiles of one website's PHP pool: worked out from the server, applied by administrators only. */
final class SitePhpProfilesTest extends HttpTestCase
{
    private int $siteId;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $cust = $this->seedUser('cust', 'customer');
        $users = $this->app->container->get(UserRepository::class);
        $this->siteId = $this->app->container->get(WebsiteService::class)->create(['domain' => 'shop.test', 'kind' => 'php', 'php_version' => '8.3'], ['role_scope' => 'all', 'id' => 1] + (array) $users->find($cust));
        $this->db = $this->app->container->get(Connection::class);
        $this->db->run('UPDATE websites SET owner_id = ? WHERE id = ?', [$cust, $this->siteId]);
        $this->agent->succeed('php.fpm_get', ['file' => 'x', 'settings' => ['process_max' => 40], 'log_levels' => [],
            'detected' => ['memory_mb' => 8192, 'cores' => 4, 'pools' => 4, 'workers' => 3, 'avg_worker_mb' => 50, 'largest_worker_mb' => 80]]);
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return (array) json_decode((string) $this->db->scalar('SELECT php_settings FROM websites WHERE id = ?', [$this->siteId]), true);
    }

    public function testAnAdministratorSeesAndAppliesProfiles(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/sites/' . $this->siteId . '/php')->body();
        foreach (['Process profile', 'Low traffic', 'Balanced', 'High traffic', 'name="profile" value="balanced"', 'its share of the 40 processes'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        // 40 processes over 4 websites: 10 each.
        $this->agent->succeed('sites.apply', ['changed' => []]);
        $this->post('/sites/' . $this->siteId . '/php/profile', ['profile' => 'balanced']);
        $s = $this->settings();
        self::assertSame(['dynamic', 10, 3, 2, 5], [$s['pm'], $s['max_children'], $s['start_servers'], $s['min_spare_servers'], $s['max_spare_servers']]);
        self::assertSame('dynamic', $this->lastCall('sites.apply')['php']['pm'] ?? null, 'the pool was rewritten');
        self::assertStringContainsString('Balanced in use', $this->request('GET', '/sites/' . $this->siteId . '/php')->body());

        $this->post('/sites/' . $this->siteId . '/php/profile', ['profile' => 'high']);
        $s = $this->settings();
        self::assertSame(['static', 10], [$s['pm'], $s['max_children']], 'at most six per core would be 24; the budget is 10');
        $this->post('/sites/' . $this->siteId . '/php/profile', ['profile' => 'nope']);
        self::assertSame('Unknown profile.', $this->flash('error'));
        $this->db->run('UPDATE websites SET php_settings = ? WHERE id = ?', [json_encode(['max_children' => 9] + $this->settings()), $this->siteId]);
        self::assertStringContainsString('Customized', $this->request('GET', '/sites/' . $this->siteId . '/php')->body());
    }

    public function testACustomerNeitherSeesNorUsesThem(): void
    {
        $this->login('cust');
        self::assertStringNotContainsString('Process profile', $this->request('GET', '/sites/' . $this->siteId . '/php')->body());
        $before = $this->settings();
        $this->post('/sites/' . $this->siteId . '/php/profile', ['profile' => 'high']);
        self::assertSame($before, $this->settings());
        self::assertStringContainsString('Only an administrator', (string) $this->flash('error'));
    }

    public function testTheBudgetFollowsTheAccountMemoryAndTheServerCeiling(): void
    {
        $server = ['memory_mb' => 8192, 'cores' => 4, 'pools' => 4, 'avg_worker_mb' => 100];
        // No process.max saved: the Standard share of memory (35 % of 8 GB / 100 MB = 28 processes) over 4 websites.
        $d = SitePhpProfiles::describe($server, 0, 0);
        self::assertSame([7, 'server'], [$d['budget'], $d['limited_by']]);
        // An account with 512 MB for PHP workers of 100 MB: 80 % of it is 4 processes, fewer than the server's share.
        $d = SitePhpProfiles::describe($server, 0, 512);
        self::assertSame([4, 'account'], [$d['budget'], $d['limited_by']]);
        $p = $d['profiles']['balanced']['settings'];
        self::assertTrue(1 <= $p['min_spare_servers'] && $p['min_spare_servers'] <= $p['start_servers'] && $p['start_servers'] <= $p['max_spare_servers'] && $p['max_spare_servers'] <= $p['max_children'], 'dynamic needs min <= start <= max spare <= max');
        self::assertSame(2, SitePhpProfiles::describe($server, 0, 64)['budget'], 'never fewer than 2');
        self::assertSame('high', SitePhpProfiles::current($d['profiles']['high']['settings'], $d));
        self::assertSame('low', SitePhpProfiles::current([], SitePhpProfiles::describe($server, 5 * 4, 0)), 'a site that never saved the fields has the defaults: on demand, 5 processes');
    }

    /** The page's sections are tabs, not one long page: settings form, directives, process profile, configuration files. */
    public function testThePageIsOrganisedInTabs(): void
    {
        $this->login('admin');
        $page = $this->request('GET', '/sites/' . $this->siteId . '/php')->body();
        self::assertStringContainsString('data-nim-hash-tabs', $page);
        foreach (['php-tab-settings' => 'Version and limits', 'php-tab-directives' => 'PHP directives', 'php-tab-profile' => 'Process profile', 'php-tab-files' => 'Configuration files'] as $id => $label) {
            self::assertStringContainsString('data-bs-target="#' . $id . '"', $page, $id);
            self::assertStringContainsString('id="' . $id . '" role="tabpanel"', $page, $id);
            self::assertStringContainsString($label, $page, $label);
        }
        // Only the first tab is shown on load; the others are panes that wait for a click.
        self::assertSame(1, preg_match_all('/class="tab-pane fade show active"/', $page));
        self::assertMatchesRegularExpression('/id="php-tab-settings"/', $page);
        self::assertMatchesRegularExpression('/class="tab-pane fade show active" id="php-tab-settings"/', $page);
        // The version, the limits and the directives are one form (one Save), the profile cards are their own forms outside it.
        $form = substr($page, (int) strpos($page, 'action="/sites/' . $this->siteId . '/php"'));
        self::assertStringContainsString('id="php-version"', $form);
        self::assertStringContainsString('id="php-ini"', $form);
        self::assertGreaterThanOrEqual(2, substr_count($page, 'Save and apply'), 'both form tabs have the Save button');
        $formEnd = strpos($page, '</form>', (int) strpos($page, 'id="php-ini"'));
        self::assertLessThan((int) strpos($page, 'id="php-tab-profile"'), (int) $formEnd, 'the profile forms are not nested in the settings form');
        self::assertStringContainsString('id="php-config"', $page, 'the files section is inside its tab (the #php-config link opens it)');
    }

    public function testADirectiveErrorOpensTheDirectivesTab(): void
    {
        $this->login('admin');
        $this->post('/sites/' . $this->siteId . '/php', ['php_version' => '8.3', 'memory_limit_mb' => 256, 'ini' => ['date.timezone' => 'Nowhere/Atlantis']]);
        $page = $this->request('GET', '/sites/' . $this->siteId . '/php')->body();
        self::assertStringContainsString('invalid-feedback', $page, 'the refused directive is marked');
        self::assertMatchesRegularExpression('/class="tab-pane fade show active" id="php-tab-directives"/', $page);
        self::assertDoesNotMatchRegularExpression('/class="tab-pane fade show active" id="php-tab-settings"/', $page);
        self::assertMatchesRegularExpression('/class="active" data-bs-toggle="tab" data-bs-target="#php-tab-directives"/', $page);
        self::assertStringContainsString('badge text-bg-danger', $page, 'the tab says it has an error');
    }
}
