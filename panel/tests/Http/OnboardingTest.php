<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Mail\Mailer;
use NimVor\Repositories\RoleRepository;
use NimVor\Repositories\UserRepository;
use NimVor\Services\SettingsService;
use NimVor\Services\WebsiteService;
use NimVor\Tests\Support\ArrayMailer;
use NimVor\Tests\Support\HttpTestCase;

/** A new customer's welcome email (optional, never with the password) and getting-started checklist. */
final class OnboardingTest extends HttpTestCase
{
    private ArrayMailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mailer = new ArrayMailer();
        $this->app->container->instance(Mailer::class, $this->mailer);
        $this->seedUser('admin', 'admin');
        $this->login('admin');
    }

    private function create(string $name): void
    {
        $role = (int) $this->app->container->get(RoleRepository::class)->findByName('customer')['id'];
        $this->post('/users', ['username' => $name, 'email' => $name . '@example.test', 'role_id' => (string) $role, 'password' => 'a-long-test-password', 'password_confirmation' => 'a-long-test-password', 'is_active' => '1']);
    }

    public function testNoWelcomeEmailUnlessTurnedOn(): void
    {
        $this->create('first');
        self::assertCount(0, $this->mailer->sent);
    }

    public function testTheWelcomeEmailHasTheStepsButNeverThePassword(): void
    {
        $this->app->container->get(SettingsService::class)->update(['welcome_email' => '1', 'dns_nameservers' => 'ns1.example.com, ns2.example.com', 'panel_url' => 'https://panel.example.com'], 1);
        $this->create('second');
        self::assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0];
        self::assertSame(['second@example.test'], $mail['to']);
        foreach (['"second"', 'https://panel.example.com', 'Turn on HTTPS', 'ns1.example.com'] as $want) {
            self::assertStringContainsString($want, $mail['text']);
        }
        self::assertStringNotContainsString('a-long-test-password', $mail['subject'] . $mail['text']);
    }

    public function testTheChecklistTracksWhatTheCustomerHasDone(): void
    {
        $cust = $this->seedUser('cust', 'customer');
        $db = $this->app->container->get(Connection::class);
        $svc = $this->app->container->get(\NimVor\Services\OnboardingService::class);
        $user = (array) $this->app->container->get(UserRepository::class)->find($cust);
        self::assertSame([false, false, false, false], array_column($svc->checklist($user), 'done'));

        $this->app->container->get(WebsiteService::class)->create(['domain' => 'mine.test', 'kind' => 'php', 'php_version' => '8.3', 'owner_id' => (string) $cust], (array) $this->app->container->get(UserRepository::class)->find(1));
        self::assertTrue($svc->checklist($user)[0]['done']);
        self::assertFalse($svc->checklist($user)[1]['done']);

        // It is shown on a customer's Websites page while something is left.
        $this->login('cust');
        self::assertStringContainsString('Getting started', $this->request('GET', '/websites')->body());
        $db->run('UPDATE websites SET https = 1 WHERE domain = ?', ['mine.test']);
        $db->run("INSERT INTO user_two_factor (user_id, secret, enabled_at) VALUES (?, 'x', ?)", [$cust, gmdate('c')]);
        self::assertSame([true, true, false, true], array_column($svc->checklist($user), 'done'));
    }
}
