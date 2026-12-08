<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Repositories\UserRepository;
use NimVor\Services\FeatureService;
use NimVor\Services\PlanService;
use NimVor\Tests\Support\HttpTestCase;

/** Feature lists on a reseller's plans: only the lists an administrator allowed, and never beyond the reseller's own plan. */
final class ResellerFeatureListsTest extends HttpTestCase
{
    private Connection $db;
    private FeatureService $features;
    private int $reseller;
    private int $customer;
    private int $open;
    private int $closed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->reseller = $this->seedUser('resell', 'reseller');
        $this->customer = $this->seedUser('cust', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        $this->features = $this->app->container->get(FeatureService::class);
        $this->db->run('UPDATE users SET parent_id = ? WHERE id = ?', [$this->reseller, $this->customer]);
        $all = array_keys(FeatureService::FEATURES);
        $this->open = $this->features->save(null, ['name' => 'Shared', 'features' => array_values(array_diff($all, ['mongodb'])), 'reseller_usable' => '1'], 1);
        $this->closed = $this->features->save(null, ['name' => 'Private', 'features' => $all], 1);
    }

    /** @return array<string, string> */
    private function planBody(string $name, string $list): array
    {
        return ['name' => $name, 'feature_list_id' => $list] + array_fill_keys(array_keys(PlanService::FIELDS), '0');
    }

    public function testAnAdministratorMarksAListForResellers(): void
    {
        self::assertSame(1, (int) $this->db->scalar('SELECT reseller_usable FROM feature_lists WHERE id = ?', [$this->open]));
        self::assertSame(0, (int) $this->db->scalar('SELECT reseller_usable FROM feature_lists WHERE id = ?', [$this->closed]));
        self::assertSame([$this->open], array_map(static fn (array $l): int => (int) $l['id'], $this->features->listsForReseller()));
    }

    public function testAResellerChoosesOnlyAmongTheOfferedLists(): void
    {
        $this->login('resell');
        $page = $this->request('GET', '/plans')->body();
        self::assertStringContainsString('Shared', $page);
        self::assertStringNotContainsString('Private', $page);

        $this->post('/plans', $this->planBody('Gold', (string) $this->open));
        $plan = (int) $this->db->scalar("SELECT id FROM plans WHERE name = 'Gold'");
        self::assertSame($this->open, (int) $this->db->scalar('SELECT feature_list_id FROM plans WHERE id = ?', [$plan]));

        $this->post('/plans', $this->planBody('Sneaky', (string) $this->closed));
        self::assertNull($this->db->scalar("SELECT id FROM plans WHERE name = 'Sneaky'"), 'a list that was not offered is refused');

        // Editing without touching the list keeps it; choosing "all features" clears it.
        $this->post('/plans', ['plan_id' => (string) $plan] + array_diff_key($this->planBody('Gold', ''), ['feature_list_id' => 1]));
        self::assertSame($this->open, (int) $this->db->scalar('SELECT feature_list_id FROM plans WHERE id = ?', [$plan]));
        $this->post('/plans', ['plan_id' => (string) $plan] + $this->planBody('Gold', ''));
        self::assertNull($this->db->scalar('SELECT feature_list_id FROM plans WHERE id = ?', [$plan]));
    }

    public function testACustomerGetsWhatTheListAndTheResellersOwnPlanBothInclude(): void
    {
        // The reseller's own plan turns Redis off; the customer's plan list turns MongoDB off: the customer has neither.
        $noRedis = $this->features->save(null, ['name' => 'NoRedis', 'features' => array_values(array_diff(array_keys(FeatureService::FEATURES), ['redis']))], 1);
        $own = (int) $this->db->scalar("INSERT INTO plans (name, feature_list_id, created_at, updated_at) VALUES ('ResellerPlan', $noRedis, 'x', 'x') RETURNING id");
        $this->db->run('UPDATE users SET plan_id = ? WHERE id = ?', [$own, $this->reseller]);
        $this->login('resell');
        $this->post('/plans', $this->planBody('ForCustomers', (string) $this->open));
        $plan = (int) $this->db->scalar("SELECT id FROM plans WHERE name = 'ForCustomers'");
        $this->db->run('UPDATE users SET plan_id = ? WHERE id = ?', [$plan, $this->customer]);

        $off = (new FeatureService($this->db))->disabledFor((array) $this->app->container->get(UserRepository::class)->find($this->customer));
        self::assertContains('mongodb', $off);
        self::assertContains('redis', $off, 'the reseller\'s plan bounds the customer');
    }
}
