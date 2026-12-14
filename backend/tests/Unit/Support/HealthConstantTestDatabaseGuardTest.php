<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Tests\Support\InMemorySqliteGuard;

/**
 * RED-first guard for the review round 1510: the in-memory sqlite guard
 * must also reject a connection URL override (config 'url' / DB_URL can
 * overwrite driver+database through ConfigurationUrlParser), and must
 * check the default connection name, driver, database and app environment.
 * Pure in-memory values only — no connections, no migrations, and no real
 * values are ever included in failure messages.
 */
class HealthConstantTestDatabaseGuardTest extends TestCase
{
    private const SAFE = [
        'driver' => 'sqlite',
        'url' => null,
        'database' => ':memory:',
    ];

    public function test_safe_testing_sqlite_memory_configuration_passes(): void
    {
        InMemorySqliteGuard::assertSafe(self::SAFE, 'sqlite', 'testing');

        $this->assertTrue(true);
    }

    public function test_url_override_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);

        InMemorySqliteGuard::assertSafe(
            ['driver' => 'sqlite', 'url' => 'postgres://example.internal:5432/x', 'database' => ':memory:'],
            'sqlite',
            'testing',
        );
    }

    public function test_non_memory_database_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);

        InMemorySqliteGuard::assertSafe(
            ['driver' => 'sqlite', 'url' => null, 'database' => 'database.sqlite'],
            'sqlite',
            'testing',
        );
    }

    public function test_non_sqlite_driver_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);

        InMemorySqliteGuard::assertSafe(
            ['driver' => 'pgsql', 'url' => null, 'database' => ':memory:'],
            'sqlite',
            'testing',
        );
    }

    public function test_non_sqlite_default_connection_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);

        InMemorySqliteGuard::assertSafe(self::SAFE, 'pgsql', 'testing');
    }

    public function test_non_testing_environment_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);

        InMemorySqliteGuard::assertSafe(self::SAFE, 'sqlite', 'production');
    }

    public function test_missing_url_key_counts_as_safe(): void
    {
        InMemorySqliteGuard::assertSafe(
            ['driver' => 'sqlite', 'database' => ':memory:'],
            'sqlite',
            'testing',
        );

        $this->assertTrue(true);
    }
}
