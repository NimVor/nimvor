<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Http\Session\ArraySession;
use NimVor\Repositories\UserRepository;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\HttpTestCase;

/** Signing in as an account: administrators as anyone, resellers as their own customers, always audited and always reversible. */
final class ImpersonationTest extends HttpTestCase
{
    private Connection $db;
    private int $admin;
    private int $reseller;
    private int $mine;
    private int $other;
    private int $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->seedUser('admin', 'admin');
        $this->reseller = $this->seedUser('resell', 'reseller');
        $this->mine = $this->seedUser('mine', 'customer');
        $this->other = $this->seedUser('other', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        $this->db->run('UPDATE users SET parent_id = ? WHERE id = ?', [$this->reseller, $this->mine]);
        $this->agent->succeedAny();
        $this->site = $this->app->container->get(WebsiteService::class)->create(['domain' => 'client.test', 'kind' => 'static'], (array) $this->app->container->get(UserRepository::class)->find($this->mine));
    }

    private function signIn(string $user): void
    {
        $this->session = new ArraySession();
        $this->app = $this->makeApp();
        $this->login($user);
    }

    private function me(): string
    {
        $body = $this->request('GET', '/profile')->body();
        return preg_match('/data-nim-current-user="([^"]+)"/', $body, $m) === 1 ? $m[1] : '';
    }

    public function testAnAdministratorSignsInAsAnyAccountAndReturns(): void
    {
        $this->signIn('admin');
        $res = $this->post('/users/' . $this->other . '/impersonate');
        self::assertSame('/', $res->header('Location'));
        $page = $this->request('GET', '/websites')->body();
        self::assertStringContainsString('data-nim-impersonation-bar', $page);
        self::assertStringContainsString('signed in as <strong>other</strong>', $page);
        self::assertStringContainsString('as admin', $page);
        self::assertStringNotContainsString('href="/users"', $this->request('GET', '/websites')->body(), 'the customer\'s menu, not the administrator\'s');

        $this->post('/impersonate/stop');
        self::assertStringNotContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body());
        self::assertSame(200, $this->request('GET', '/users')->status(), 'the administrator again');

        $actions = array_column($this->db->fetchAll("SELECT action, user_id FROM audit_logs WHERE action LIKE 'account.impersonate%' ORDER BY id"), 'user_id', 'action');
        self::assertSame($this->admin, (int) $actions['account.impersonate'], 'the real person is named');
        self::assertSame($this->admin, (int) $actions['account.impersonate_end']);
    }

    public function testSigningInFromAWebsiteOpensItAsItsOwner(): void
    {
        $this->signIn('admin');
        self::assertStringContainsString('/sites/' . $this->site . '/impersonate', $this->request('GET', '/sites/' . $this->site . '/redirects')->body());
        $res = $this->post('/sites/' . $this->site . '/impersonate');
        self::assertSame('/sites/' . $this->site, $res->header('Location'));
        self::assertSame(200, $this->request('GET', '/sites/' . $this->site . '/redirects')->status());
        self::assertStringNotContainsString('/sites/' . $this->site . '/impersonate', $this->request('GET', '/sites/' . $this->site . '/redirects')->body(), 'no nesting');
    }

    public function testAResellerSignsInOnlyAsTheirOwnCustomers(): void
    {
        $this->signIn('resell');
        $this->post('/users/' . $this->other . '/impersonate');
        self::assertStringNotContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body(), 'someone else\'s customer');
        $this->post('/users/' . $this->admin . '/impersonate');
        self::assertStringNotContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body(), 'an administrator');
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'account.impersonate' AND result = 'success'"));

        $this->post('/users/' . $this->mine . '/impersonate');
        self::assertStringContainsString('signed in as <strong>mine</strong>', $this->request('GET', '/websites')->body());
        $this->post('/impersonate/stop');
        self::assertSame(200, $this->request('GET', '/users')->status());

        $this->post('/sites/' . $this->site . '/impersonate');
        self::assertStringContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body());
    }

    public function testACustomerCannotSignInAsAnyone(): void
    {
        $this->signIn('mine');
        $this->post('/users/' . $this->other . '/impersonate');
        self::assertStringNotContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body());
        $this->post('/sites/' . $this->site . '/impersonate');
        self::assertStringNotContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body());
    }

    public function testSuspendedOrOffAccountsAndNestingAreRefused(): void
    {
        $this->signIn('admin');
        $this->db->run("UPDATE users SET suspended_at = '2026-01-01T00:00:00Z' WHERE id = ?", [$this->other]);
        $this->post('/users/' . $this->other . '/impersonate');
        self::assertStringNotContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body());
        $this->db->run('UPDATE users SET is_active = 0 WHERE id = ?', [$this->reseller]);
        $this->post('/users/' . $this->reseller . '/impersonate');
        self::assertStringNotContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body());

        $this->post('/users/' . $this->mine . '/impersonate');
        $this->post('/users/' . $this->admin . '/impersonate');
        self::assertStringContainsString('signed in as <strong>mine</strong>', $this->request('GET', '/websites')->body(), 'still the first one: no second level');
    }

    public function testWhileSignedInAsSomeoneTheirSecretsCannotBeChanged(): void
    {
        $this->signIn('admin');
        $this->post('/users/' . $this->mine . '/impersonate');
        $before = (string) $this->db->scalar('SELECT password_hash FROM users WHERE id = ?', [$this->mine]);
        foreach (['/profile/password' => ['current_password' => 'a-long-test-password', 'password' => 'Another-long-pass-9', 'password_confirmation' => 'Another-long-pass-9'], '/profile/two-factor/setup' => [], '/profile/tokens' => ['name' => 'x'], '/profile/sessions/revoke' => []] as $path => $body) {
            self::assertSame(403, $this->post($path, $body)->status(), $path);
        }
        self::assertSame($before, (string) $this->db->scalar('SELECT password_hash FROM users WHERE id = ?', [$this->mine]));
    }

    public function testAnExpiredSessionBringsThePersonBackToTheirOwnAccount(): void
    {
        $this->signIn('admin');
        $this->post('/users/' . $this->mine . '/impersonate');
        $key = '_auth_impersonator';
        $saved = $this->session->get($key);
        $saved['started_at'] = time() - 4000;
        $this->session->set($key, $saved);
        self::assertStringNotContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body());
        self::assertSame(200, $this->request('GET', '/users')->status());
    }
}
