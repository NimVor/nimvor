<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Security\Crypto;
use NimVor\Services\WebhookService;
use NimVor\Support\UserFacingException;
use NimVor\Tests\Support\HttpTestCase;

/** Outgoing webhooks: signed, public https addresses only, retried, queued from real account events. */
final class WebhooksTest extends HttpTestCase
{
    private Connection $db;
    /** @var list<array{url: string, body: string, headers: array<string, string>}> */
    private array $sent = [];
    private int $answer = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->login('admin');
        $this->db = $this->app->container->get(Connection::class);
        // A service whose network is the test's own: names resolve as written below, and a delivery is recorded.
        $svc = new WebhookService(
            $this->db,
            $this->app->container->get(Crypto::class),
            function (string $url, string $body, array $headers): array {
                $this->sent[] = ['url' => $url, 'body' => $body, 'headers' => $headers];
                return [$this->answer, $this->answer === 0 ? 'connection refused' : ''];
            },
            static fn (string $host): array => match ($host) {
                'billing.example.com' => ['93.184.216.34'],
                'internal.example.com' => ['10.0.0.5'],
                'local.example.com' => ['127.0.0.1'],
                default => [],
            },
        );
        $this->app->container->instance(WebhookService::class, $svc);
    }

    private function svc(): WebhookService
    {
        return $this->app->container->get(WebhookService::class);
    }

    public function testOnlyPublicHttpsAddressesAreAccepted(): void
    {
        foreach (['http://billing.example.com/h', 'https://internal.example.com/h', 'https://local.example.com/h', 'https://nowhere.example.com/h', 'https://user:pw@billing.example.com/h', 'ftp://billing.example.com', 'not a url'] as $bad) {
            try {
                $this->svc()->assertSafeUrl($bad);
                self::fail($bad . ' was accepted');
            } catch (UserFacingException) {
                self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM outgoing_webhook_endpoints'));
            }
        }
        $this->svc()->assertSafeUrl('https://billing.example.com/hooks/nimvor');
        $this->post('/webhooks', ['url' => 'https://internal.example.com/h']);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM outgoing_webhook_endpoints'));
    }

    public function testAnEventIsSignedDeliveredOnceAndOnlyToWhoAskedForIt(): void
    {
        $this->post('/webhooks', ['url' => 'https://billing.example.com/all']);
        $secret = (string) ((array) $this->flash('webhook_secret'))['secret'];
        self::assertSame(48, strlen($secret));
        self::assertStringNotContainsString($secret, (string) json_encode($this->db->fetchAll('SELECT * FROM outgoing_webhook_endpoints')), 'the secret is kept only encrypted');
        $this->post('/webhooks', ['url' => 'https://billing.example.com/suspends', 'events' => ['account.suspend']]);

        self::assertSame(2, $this->svc()->emit('account.suspend', ['target_id' => '7']));
        self::assertSame(1, $this->svc()->emit('account.create', ['target_id' => '8']), 'the second address wants suspensions only');
        self::assertSame(0, $this->svc()->emit('not.an.event', []));
        self::assertSame(['sent' => 3, 'failed' => 0], $this->svc()->deliverDue());
        self::assertSame(['sent' => 0, 'failed' => 0], $this->svc()->deliverDue(), 'nothing is sent twice');

        $d = $this->sent[0];
        $ts = (int) $d['headers']['X-NimVor-Timestamp'];
        self::assertSame(WebhookService::sign($secret, $ts, $d['body']), $d['headers']['X-NimVor-Signature']);
        self::assertSame('account.suspend', $d['headers']['X-NimVor-Event']);
        $p = json_decode($d['body'], true);
        self::assertSame('account.suspend', $p['event']);
        self::assertSame($d['headers']['X-NimVor-Delivery'], $p['id']);
    }

    public function testAFailingReceiverIsRetriedWithGrowingPausesThenGivenUp(): void
    {
        $this->post('/webhooks', ['url' => 'https://billing.example.com/h']);
        $this->svc()->emit('user.create', ['target_id' => '1']);
        $this->answer = 500;
        $this->svc()->deliverDue();
        $row = $this->db->fetch('SELECT * FROM outgoing_webhook_deliveries');
        self::assertSame('pending', $row['status']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertGreaterThan(time() + 30, (int) $row['next_attempt_at']);
        self::assertSame(['sent' => 0, 'failed' => 0], $this->svc()->deliverDue(), 'not before its time');

        for ($i = 0; $i < count(WebhookService::BACKOFF); $i++) {
            $this->db->run('UPDATE outgoing_webhook_deliveries SET next_attempt_at = 0');
            $this->svc()->deliverDue();
        }
        $row = $this->db->fetch('SELECT * FROM outgoing_webhook_deliveries');
        self::assertSame('failed', $row['status']);
        self::assertSame(count(WebhookService::BACKOFF) + 1, (int) $row['attempts']);

        // It recovers: the next event goes through.
        $this->answer = 204;
        $this->svc()->emit('user.delete', []);
        self::assertSame(1, $this->svc()->deliverDue()['sent']);
    }

    public function testAddressTurnedOffReceivesNothingAndRealAccountEventsAreQueued(): void
    {
        $this->post('/webhooks', ['url' => 'https://billing.example.com/h']);
        $id = (int) $this->db->scalar('SELECT id FROM outgoing_webhook_endpoints');

        // A real action: creating a user writes the audit record, which queues the event.
        $role = (int) $this->app->container->get(\NimVor\Repositories\RoleRepository::class)->findByName('customer')['id'];
        $this->post('/users', ['username' => 'newbie', 'email' => 'n@example.test', 'role_id' => (string) $role, 'password' => 'a-long-test-password', 'password_confirmation' => 'a-long-test-password', 'is_active' => '1']);
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM outgoing_webhook_deliveries WHERE event = 'user.create'"));
        $payload = json_decode((string) $this->db->scalar("SELECT payload FROM outgoing_webhook_deliveries WHERE event = 'user.create'"), true);
        self::assertSame('newbie', $payload['data']['details']['username']);
        self::assertStringNotContainsString('a-long-test-password', (string) $this->db->scalar('SELECT payload FROM outgoing_webhook_deliveries'));

        $this->post('/webhooks/' . $id . '/toggle', ['on' => '0']);
        self::assertSame(0, $this->svc()->emit('user.delete', []));
        $this->svc()->deliverDue();
        self::assertSame([], $this->sent, 'the delivery queued before it was turned off is cancelled, not sent');
        self::assertSame('cancelled', $this->db->scalar("SELECT status FROM outgoing_webhook_deliveries WHERE event = 'user.create'"));
    }

    public function testOnlyAdministratorsSeeThePage(): void
    {
        self::assertStringContainsString('Webhooks', $this->request('GET', '/webhooks')->body());
        $this->seedUser('cust', 'customer');
        $this->login('cust');
        self::assertNotSame(200, $this->request('GET', '/webhooks')->status());
        $this->post('/webhooks', ['url' => 'https://billing.example.com/h']);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM outgoing_webhook_endpoints'));
    }
}
