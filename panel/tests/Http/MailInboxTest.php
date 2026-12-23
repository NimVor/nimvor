<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Tests\Support\HttpTestCase;

final class MailInboxTest extends HttpTestCase
{
    private const ID = '20260901T120000-00001a1b2c3d';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('res', 'reseller');
        $this->seedUser('cust', 'customer');
    }

    private function inboxStatus(): array
    {
        return ['enabled' => true, 'running' => true, 'port' => 1025, 'host' => '127.0.0.1', 'messages' => 1, 'bytes' => 2048, 'max_messages' => 500, 'max_mb' => 256,
            'smtp' => ['host' => '127.0.0.1', 'port' => 1025, 'encryption' => 'none', 'authentication' => 'none']];
    }

    private function lastCallOrNull(string $action): ?array
    {
        try {
            return $this->lastCall($action);
        } catch (\Throwable) {
            return null;
        }
    }

    private function message(): array
    {
        return ['id' => self::ID, 'received' => '2026-09-01T12:00:00Z', 'from' => 'Ann <ann@shop.test>', 'to' => ['bob@example.org'], 'subject' => 'Password reset <b>', 'size' => 900,
            'attachments' => 1, 'has_html' => true, 'html' => '<p>Hello <script>alert(1)</script></p>', 'text' => 'Hello Bob', 'envelope' => ['mail_from' => 'ann@shop.test', 'rcpt_to' => ['bob@example.org']],
            'headers' => [['name' => 'Subject', 'value' => 'Password reset <b>']], 'attachment_list' => [['index' => 0, 'name' => 'invoice.pdf', 'type' => 'application/pdf', 'size' => 9]]];
    }

    public function testOnlyAdministratorsUseIt(): void
    {
        $this->agent->succeed('mailcatch.status', $this->inboxStatus());
        $this->agent->succeed('mailcatch.list', ['messages' => [], 'total' => 0, 'bytes' => 0]);
        $this->agent->succeed('mailcatch.get', $this->message());
        foreach (['res', 'cust'] as $who) {
            $this->login($who);
            foreach (['/server/mail-inbox', '/server/mail-inbox/' . self::ID, '/server/mail-inbox/' . self::ID . '/html', '/server/mail-inbox/' . self::ID . '/attachment/0', '/server/mail-inbox/' . self::ID . '/raw'] as $path) {
                self::assertContains($this->request('GET', $path)->status(), [302, 403], $who . ' ' . $path);
            }
            self::assertContains($this->post('/server/mail-inbox/settings', ['enabled' => '1'])->status(), [302, 403], $who);
            self::assertContains($this->post('/server/mail-inbox/clear', [])->status(), [302, 403], $who);
        }
        self::assertNull($this->lastCallOrNull('mailcatch.configure'));
        self::assertNull($this->lastCallOrNull('mailcatch.clear'));
    }

    public function testInboxListsMessagesAndExplainsHowToSendMail(): void
    {
        $this->login('admin');
        $this->agent->succeed('mailcatch.status', $this->inboxStatus());
        $this->agent->succeed('mailcatch.list', ['messages' => [$this->message()], 'total' => 1, 'bytes' => 2048]);
        $page = $this->request('GET', '/server/mail-inbox', query: ['q' => 'reset'])->body();
        self::assertSame('reset', $this->lastCall('mailcatch.list')['query']);
        foreach (['127.0.0.1:1025', 'never delivered', 'Ann &lt;ann@shop.test&gt;', 'Password reset &lt;b&gt;', 'mail capture'] as $want) {
            self::assertStringContainsString($want, $page, $want);
        }
        self::assertStringNotContainsString('Password reset <b>', $page);
        self::assertStringContainsString('Empty the inbox', $this->request('GET', '/server/mail-inbox')->body());
    }

    public function testMessageViewKeepsHtmlInASandboxedFrameAndEscapesText(): void
    {
        $this->login('admin');
        $this->agent->succeed('mailcatch.status', $this->inboxStatus());
        $this->agent->succeed('mailcatch.get', $this->message());
        $page = $this->request('GET', '/server/mail-inbox/' . self::ID)->body();
        self::assertStringContainsString('sandbox=""', $page);
        self::assertStringContainsString('/server/mail-inbox/' . self::ID . '/html', $page);
        self::assertStringNotContainsString('<script>alert(1)</script>', $page);
        self::assertStringContainsString('invoice.pdf', $page);
        self::assertStringContainsString('/attachment/0', $page);
        $frame = $this->request('GET', '/server/mail-inbox/' . self::ID . '/html');
        $csp = (string) $frame->header('Content-Security-Policy');
        self::assertStringContainsString("default-src 'none'", $csp);
        self::assertStringContainsString('sandbox', $csp);
        self::assertStringNotContainsString('script-src', $csp);
        self::assertStringContainsString("frame-ancestors 'self'", $csp);
        self::assertSame('SAMEORIGIN', $frame->header('X-Frame-Options'));
    }

    public function testAttachmentsAndRawMessagesAreAlwaysDownloads(): void
    {
        $this->login('admin');
        $this->agent->succeed('mailcatch.attachment', ['name' => '../x<script>.html', 'type' => 'text/html', 'size' => 12, 'data' => base64_encode('<script>1</script>')]);
        $r = $this->request('GET', '/server/mail-inbox/' . self::ID . '/attachment/0');
        self::assertSame('application/octet-stream', $r->header('Content-Type'));
        self::assertStringStartsWith('attachment; filename="', (string) $r->header('Content-Disposition'));
        self::assertDoesNotMatchRegularExpression('/[\/<>]/', (string) $r->header('Content-Disposition') === '' ? '' : substr((string) $r->header('Content-Disposition'), 22));
        self::assertSame('nosniff', $r->header('X-Content-Type-Options'));
        self::assertSame('<script>1</script>', $r->body());
        $this->agent->succeed('mailcatch.raw', ['name' => 'x.eml', 'size' => 3, 'data' => base64_encode('abc')]);
        self::assertSame('abc', $this->request('GET', '/server/mail-inbox/' . self::ID . '/raw')->body());
    }

    public function testBadIdsNeverReachTheAgent(): void
    {
        $this->login('admin');
        $this->agent->succeed('mailcatch.get', $this->message());
        foreach (['../../etc/passwd', 'abc', '20260901T120000-ZZ'] as $bad) {
            self::assertSame(404, $this->request('GET', '/server/mail-inbox/' . rawurlencode($bad))->status(), $bad);
        }
        $this->post('/server/mail-inbox/delete', ['id' => '../x']);
        self::assertNull($this->lastCallOrNull('mailcatch.delete'));
        self::assertNull($this->lastCallOrNull('mailcatch.get'));
    }

    public function testSettingsDeleteAndClear(): void
    {
        $this->login('admin');
        $this->agent->succeed('mailcatch.configure', $this->inboxStatus());
        $this->post('/server/mail-inbox/settings', ['enabled' => '1', 'port' => '2525', 'max_messages' => '100']);
        $c = $this->lastCall('mailcatch.configure');
        self::assertSame([true, 2525, 100], [$c['enabled'], $c['port'], $c['max_messages']]);
        $this->post('/server/mail-inbox/settings', ['port' => 'abc']);
        self::assertNotEmpty($this->flash('error'));
        $this->post('/server/mail-inbox/settings', []);
        self::assertFalse($this->lastCall('mailcatch.configure')['enabled']);
        $this->agent->succeed('mailcatch.delete', ['deleted' => self::ID]);
        $this->post('/server/mail-inbox/delete', ['id' => self::ID]);
        self::assertSame(self::ID, $this->lastCall('mailcatch.delete')['id']);
        $this->agent->succeed('mailcatch.clear', ['deleted' => 4]);
        $this->post('/server/mail-inbox/clear', []);
        self::assertStringContainsString('4 messages', (string) $this->flash('success'));
    }

    public function testAnAgentRefusalIsShown(): void
    {
        $this->login('admin');
        $this->agent->fail('mailcatch.configure', 409, 'conflict', 'The inbox could not listen on 127.0.0.1:2525. Choose another port.');
        $this->post('/server/mail-inbox/settings', ['enabled' => '1', 'port' => '2525']);
        self::assertStringContainsString('Choose another port', (string) $this->flash('error'));
    }
}
