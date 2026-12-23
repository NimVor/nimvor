<?php

declare(strict_types=1);

namespace NimVor\Tests\Unit;

use NimVor\Database\Connection;
use NimVor\Database\Migrator;
use PHPUnit\Framework\TestCase;

/** A server that once ran the earlier remote-fetch branch already has the fetched_files table (migration 0070). */
final class FetchedFilesMigrationTest extends TestCase
{
    public function testMigrationRunsOnADatabaseThatAlreadyHasTheTable(): void
    {
        $db = Connection::sqlite(':memory:');
        $migrator = new Migrator($db, dirname(__DIR__, 2) . '/database/migrations');
        $migrator->migrate();
        // Forget that 0112 ran, as on a server whose table came from the earlier branch.
        $db->run('DELETE FROM migrations WHERE name = ?', ['0112_fetched_files']);

        $ran = $migrator->migrate();

        $this->assertContains('0112_fetched_files', $ran);
        $this->assertSame([], $migrator->pending());
    }
}
