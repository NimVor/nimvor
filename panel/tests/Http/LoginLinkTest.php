<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\ArraySession;
use NimVor\Services\ApiTokenService;
use NimVor\Security\TwoFactor;
use NimVor\Services\LoginLinkService;
use NimVor\Tests\Support\HttpTestCase;

/** One-time sign-in links made through the API: who may make one, that it works once, briefly, for the right account, and is audited. */
final class LoginLinkTest extends HttpTestCase
{
    private Connection $db;
    private int $admin;
    private int $reseller;
    private int $mine;
    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->seedUser('admin', 'admin');
        $this->reseller = $this->seedUser('resell', 'reseller');
        $this->mine = $this->seedUser('mine', 'customer');
        $this->other = $this->seedUser('other', 'customer');
        $this->db = $this->app->container->get(Connection::class);
        $this->db->run('UPDATE users SET parent_id = ? WHERE id = ?', [$this->reseller, $this->mine]);
    }

    private function token(int $userId): string
    {
        return $this->app->container->get(ApiTokenService::class)->create($userId, ['name' => 't' . bin2hex(random_bytes(2)), 'ability' => 'write', 'all_scopes' => '1', 'expires_days' => 30]);
    }

    /** @param array<string, mixed> $json */
    private function api(string $path, string $token, array $json = []): Response
    {
        return $this->app->handle(new Request('POST', $path, [], [], ['REMOTE_ADDR' => '192.0.2.50'], ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $token, 'host' => 'panel.example.test:8443'], $json === [] ? '' : (string) json_encode($json)));
    }

    /** A visitor with no session opens an address. */
    private function visit(string $url): Response
    {
        $this->session = new ArraySession();
        $this->app = $this->makeApp();
        return $this->request('GET', (string) parse_url($url, PHP_URL_PATH));
    }

    private function link(int $for, string $token, array $json = []): string
    {
        $res = $this->api('/api/v1/users/' . $for . '/login-link', $token, $json);
        self::assertSame(201, $res->status(), $res->body());
        return (string) ((array) json_decode($res->body(), true))['data']['url'];
    }

    public function testALinkSignsTheCustomerInOnceAndOnlyOnce(): void
    {
        $url = $this->link($this->other, $this->token($this->admin));
        self::assertStringStartsWith('http://panel.example.test:8443/sso/nvl_', $url);

        $res = $this->visit($url);
        self::assertSame('/', $res->header('Location'));
        self::assertSame('no-referrer', $res->header('Referrer-Policy'));
        self::assertStringContainsString('no-store', (string) $res->header('Cache-Control'));
        self::assertSame(200, $this->request('GET', '/websites')->status(), 'signed in');
        self::assertSame(403, $this->request('GET', '/users')->status(), 'it is the customer\'s session, not an administrator\'s');
        self::assertStringNotContainsString('data-nim-impersonation-bar', $this->request('GET', '/websites')->body(), 'a normal session, not "signed in as"');

        $again = $this->visit($url);
        self::assertSame('/login', $again->header('Location'), 'the second use is refused');
        self::assertNotSame(200, $this->request('GET', '/websites')->status());
        $audit = $this->db->fetchAll("SELECT action, result, details FROM audit_logs WHERE action IN ('account.login_link', 'auth.login') ORDER BY id");
        $text = json_encode($audit);
        self::assertStringContainsString('login_link', (string) $text);
        self::assertStringNotContainsString(substr($url, strrpos($url, '/') + 1), (string) $text, 'the token is never in the audit log');
    }

    public function testTheLinkReplacesThePasswordOnlyAnAccountWithTwoFactorStillGivesItsCode(): void
    {
        $fixed = static fn (): int => 1_800_000_000;
        $use = function () use ($fixed): void {
            $c = $this->app->container;
            $c->instance(TwoFactor::class, new TwoFactor($c->get(Connection::class), $c->get(\NimVor\Security\Crypto::class), $fixed));
        };
        // The customer turns two-factor on in the panel.
        $use();
        $this->login('other');
        $this->post('/profile/two-factor/setup');
        preg_match('/secret=([A-Z2-7]{32})/', $this->request('GET', '/profile')->body(), $m);
        $secret = $m[1];
        $code = TwoFactor::code($secret, intdiv(1_800_000_000, TwoFactor::PERIOD));
        $this->post('/profile/two-factor/enable', ['code' => $code, 'current_password' => 'a-long-test-password']);
        self::assertTrue($this->app->container->get(TwoFactor::class)->enabled($this->other));

        $url = $this->link($this->other, $this->token($this->admin));
        $this->session = new ArraySession();
        $this->app = $this->makeApp();
        $use();
        $res = $this->request('GET', (string) parse_url($url, PHP_URL_PATH));
        self::assertSame('/login/two-factor', $res->header('Location'), 'the code is asked next');
        self::assertNotSame(200, $this->request('GET', '/websites')->status(), 'not signed in yet');
        $bad = $this->post('/login/two-factor', ['code' => '000000']);
        self::assertNotSame('/', $bad->header('Location'));
        self::assertNotSame(200, $this->request('GET', '/websites')->status(), 'a wrong code does not sign in');

        // The same link again is dead, and a new one with the right code signs in.
        $url = $this->link($this->other, $this->token($this->admin));
        $this->session = new ArraySession();
        $this->app = $this->makeApp();
        $use();
        $this->request('GET', (string) parse_url($url, PHP_URL_PATH));
        $good = $this->post('/login/two-factor', ['code' => TwoFactor::code($secret, intdiv(1_800_000_000, TwoFactor::PERIOD) + 1)]);
        self::assertSame('/', $good->header('Location'));
        self::assertSame(200, $this->request('GET', '/websites')->status(), 'signed in after the code');
        $audit = (string) json_encode($this->db->fetchAll("SELECT details FROM audit_logs WHERE action = 'auth.login'"));
        self::assertStringContainsString('login_link', $audit);
    }

    public function testALinkExpiresAfterAMinute(): void
    {
        $url = $this->link($this->other, $this->token($this->admin));
        $this->db->run('UPDATE login_links SET expires_at = expires_at - 61');
        self::assertSame('/login', $this->visit($url)->header('Location'));
    }

    public function testOnlyTheRightAccountsGetLinks(): void
    {
        $admin = $this->token($this->admin);
        self::assertSame(403, $this->api('/api/v1/users/' . $this->admin . '/login-link', $admin)->status(), 'not for yourself');
        $otherAdmin = $this->seedUser('boss2', 'admin');
        $res = $this->api('/api/v1/users/' . $otherAdmin . '/login-link', $admin);
        self::assertSame(403, $res->status(), 'never for an administrator');
        self::assertSame(404, $this->api('/api/v1/users/9999/login-link', $admin)->status());
        self::assertSame(422, $this->api('/api/v1/users/' . $this->other . '/login-link', $admin, ['redirect' => 'https://evil.example/'])->status(), 'only a path inside the panel');

        $this->db->run('UPDATE users SET suspended_at = \'2026-01-01T00:00:00Z\' WHERE id = ?', [$this->other]);
        self::assertSame(403, $this->api('/api/v1/users/' . $this->other . '/login-link', $admin)->status(), 'not for a suspended account');
        $this->db->run('UPDATE users SET suspended_at = NULL WHERE id = ?', [$this->other]);

        // A reseller: their own customer only.
        $rt = $this->token($this->reseller);
        self::assertSame(201, $this->api('/api/v1/users/' . $this->mine . '/login-link', $rt)->status());
        self::assertSame(404, $this->api('/api/v1/users/' . $this->other . '/login-link', $rt)->status(), 'another reseller\'s or the provider\'s customer is not theirs');
        self::assertSame(404, $this->api('/api/v1/users/' . $this->admin . '/login-link', $rt)->status());
    }

    public function testAnAccountThatCannotSignInAnyMoreIsRefusedAtTheLink(): void
    {
        $url = $this->link($this->other, $this->token($this->admin));
        $this->db->run('UPDATE users SET is_active = 0 WHERE id = ?', [$this->other]);
        self::assertSame('/login', $this->visit($url)->header('Location'));
        $url = $this->link($this->mine, $this->token($this->admin));
        $this->db->run('UPDATE users SET suspended_at = \'2026-01-01T00:00:00Z\' WHERE id = ?', [$this->mine]);
        self::assertSame('/login', $this->visit($url)->header('Location'));
    }

    public function testRedirectGuessesAndTooManyLinks(): void
    {
        $admin = $this->token($this->admin);
        $url = $this->link($this->other, $admin, ['redirect' => '/websites']);
        self::assertSame('/websites', $this->visit($url)->header('Location'));

        self::assertSame('/', LoginLinkService::safeRedirect('//evil.example'));
        self::assertSame('/', LoginLinkService::safeRedirect('/../etc'));
        self::assertSame('/', LoginLinkService::safeRedirect('https://evil.example'));
        self::assertSame('/', LoginLinkService::safeRedirect("/a\r\nSet-Cookie: x"));
        self::assertSame('/mail', LoginLinkService::safeRedirect('/mail'));

        foreach (['/sso/nvl_' . str_repeat('0', 48), '/sso/short', '/sso/' . str_repeat('x', 300)] as $bad) {
            self::assertSame('/login', $this->visit('http://x' . $bad)->header('Location'), 'a guessed token');
        }
        for ($i = 0; $i < 5; $i++) {
            $this->api('/api/v1/users/' . $this->other . '/login-link', $admin);
        }
        self::assertSame(429, $this->api('/api/v1/users/' . $this->other . '/login-link', $admin)->status(), 'only a few waiting links per account');
    }

    public function testOnlyAHashIsStoredAndGuessingIsSlowedDown(): void
    {
        $url = $this->link($this->other, $this->token($this->admin));
        $token = substr($url, strrpos($url, '/') + 1);
        $stored = (string) $this->db->scalar('SELECT token_hash FROM login_links');
        self::assertSame(hash('sha256', $token), $stored);
        self::assertStringNotContainsString($token, (string) json_encode($this->db->fetchAll('SELECT * FROM login_links')));
        for ($i = 0; $i < 12; $i++) {
            $this->visit('http://x/sso/nvl_' . bin2hex(random_bytes(24)));
        }
        self::assertSame('/login', $this->visit($url)->header('Location'), 'after many wrong tries from one address even the right link waits');
    }
}
