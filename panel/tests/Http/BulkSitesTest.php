<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** One action for several websites chosen on the websites list. */
final class BulkSitesTest extends HttpTestCase
{
    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->seedUser('admin', 'admin');
        $this->login('admin');
        $user = (array) $this->app->container->get(UserRepository::class)->find($admin);
        foreach (['one.test', 'two.test', 'three.test'] as $d) {
            $this->ids[] = $this->app->container->get(WebsiteService::class)->create(['domain' => $d, 'kind' => 'static'], $user);
        }
        $this->agent->succeed('backup.create', ['job_id' => 'cccccccccccccccc']);
        $this->agent->succeed('backup.key_info', ['exists' => true, 'key_id' => 'abcd', 'path' => '/k']);
    }

    public function testTheListOffersAChoiceOfWebsitesAndActions(): void
    {
        $this->agent->succeed('discovery.inventory', ['websites' => ['nginx_version' => '1.24.0', 'catch_all_vhosts' => 0, 'warnings' => [], 'websites' => []]]);
        $page = $this->request('GET', '/websites', [], [], '', ['view' => 'list'])->body();
        self::assertStringContainsString('data-nim-bulk-form', $page);
        self::assertSame(3, substr_count($page, 'data-nim-bulk-id aria-label="Select '));
        self::assertStringContainsString('Back up now', $page);
        self::assertStringContainsString('Renew the HTTPS certificate', $page);
    }

    public function testBackupStartsForEveryChosenWebsite(): void
    {
        $res = $this->post('/websites/bulk', ['action' => 'backup', 'ids' => [(string) $this->ids[0], (string) $this->ids[1]]]);
        self::assertSame('/websites', $res->header('Location'));
        self::assertSame(2, $this->calls('backup.create'));
        self::assertStringContainsString('Backup started for 2 websites', (string) $this->flash('success'));
    }

    public function testASiteThatCannotTakeTheActionIsSkippedWithTheReason(): void
    {
        $this->post('/websites/bulk', ['action' => 'ssl_renew', 'ids' => [(string) $this->ids[0], '99999']]);
        $err = (string) $this->flash('error');
        self::assertStringContainsString('one.test: HTTPS is not on', $err);
        self::assertStringContainsString('#99999: not found', $err);
    }

    public function testNothingChosenOrAnUnknownActionChangesNothing(): void
    {
        $this->post('/websites/bulk', ['action' => 'backup', 'ids' => []]);
        self::assertStringContainsString('Select at least one', (string) $this->flash('error'));
        $this->post('/websites/bulk', ['action' => 'delete', 'ids' => [(string) $this->ids[0]]]);
        self::assertStringContainsString('Choose what to do', (string) $this->flash('error'));
        self::assertSame(0, $this->calls('backup.create'));
    }

    public function testACustomerCannotReachAnotherCustomersWebsites(): void
    {
        $this->seedUser('cust', 'customer');
        $this->login('cust');
        $this->post('/websites/bulk', ['action' => 'backup', 'ids' => [(string) $this->ids[0]]]);
        self::assertSame(0, $this->calls('backup.create'));
    }
}
