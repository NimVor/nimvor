<?php

declare(strict_types=1);

namespace NimVor\Tests\Http;

use NimVor\Database\Connection;
use NimVor\Services\UsageReportService;
use NimVor\Tests\Support\HttpTestCase;

/** Hosting → Usage report: each hosting account against its plan, as a table and as CSV, scoped to who may see it. */
final class UsageReportTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedUser('admin', 'admin');
        $this->seedUser('alice', 'customer');
        $this->seedUser('bob', 'customer');
        $this->login('admin');
    }

    public function testTheReportListsHostingAccountsNotAdministrators(): void
    {
        $body = $this->request('GET', '/reports/usage')->body();
        self::assertStringContainsString('alice', $body);
        self::assertStringContainsString('bob', $body);
        self::assertStringContainsString('Disk space (MB)', $body);
        self::assertStringNotContainsString('admin@example.test', $body);
    }

    public function testTheCsvDownloadHasOneLinePerAccount(): void
    {
        $res = $this->request('GET', '/reports/usage.csv');
        self::assertSame(200, $res->status());
        self::assertStringContainsString('text/csv', $res->header('Content-Type'));
        self::assertStringContainsString('attachment', $res->header('Content-Disposition'));
        $csv = $res->body();
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        self::assertCount(3, $lines, 'a header and two accounts');
        self::assertStringStartsWith('Account,Email,Plan,Suspended,Websites', $lines[0]);
        self::assertStringContainsString('alice,alice@example.test', $csv);
    }

    public function testCustomersCannotOpenTheReport(): void
    {
        $this->login('alice');
        self::assertNotSame(200, $this->request('GET', '/reports/usage')->status());
    }

    public function testSpreadsheetFormulasAreNeutralised(): void
    {
        self::assertSame("'=1+1", UsageReportService::cell('=1+1'));
        self::assertSame("'@x", UsageReportService::cell('@x'));
        self::assertSame('-5', UsageReportService::cell(-5));
        self::assertSame('plain', UsageReportService::cell('plain'));
    }
}
