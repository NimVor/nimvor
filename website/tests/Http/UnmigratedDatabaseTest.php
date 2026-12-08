<?php

declare(strict_types=1);

namespace NimVorSite\Tests\Http;

use NimVorSite\Tests\Support\SiteTestCase;

/**
 * A site updated without its migrations (a failed deploy step) must not answer 500: the first query that needs a missing column
 * applies the pending migrations once and carries on.
 */
final class UnmigratedDatabaseTest extends SiteTestCase
{
    public function testPublicPagesApplyAPendingMigrationInsteadOfFailing(): void
    {
        $db = $this->app->db;
        $db->run('ALTER TABLE telemetry_installations DROP KEY telemetry_installations_heartbeat');
        $db->run('ALTER TABLE telemetry_installations DROP KEY telemetry_installations_confirmed');
        $db->run('ALTER TABLE telemetry_installations DROP COLUMN confirmed_at, DROP COLUMN last_heartbeat_at');
        $db->run('DROP TABLE telemetry_security_log');
        $db->run("DELETE FROM migrations WHERE name = '0010_telemetry_confirmation'");
        $this->app->cache->delete('stats:public:v2');

        $this->assertSame(200, $this->get('/')->status);
        $this->assertSame(200, $this->get('/resources/stats')->status);
        $this->assertNotNull($this->row("SELECT name FROM migrations WHERE name = '0010_telemetry_confirmation'"));
        $this->assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM telemetry_security_log'));
    }
}
