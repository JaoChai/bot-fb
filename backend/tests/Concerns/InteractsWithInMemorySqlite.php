<?php

namespace Tests\Concerns;

use RuntimeException;
use Tests\Support\InMemorySqliteGuard;

/**
 * Shared guard for the health-experiment test files (review round 1510):
 * refuses to migrate or tear down anything but the sqlite :memory:
 * TESTING connection. Checks the default connection name, the resolved
 * driver, the database path, the app environment AND a connection URL
 * override (DB_URL can silently retarget the "sqlite" connection —
 * DatabaseManager runs configs through ConfigurationUrlParser, whose
 * array_merge lets the URL overwrite driver/database).
 *
 * Runs before migrate --force and before tearDown. Failure messages are
 * constant strings — no real configuration values are printed.
 */
trait InteractsWithInMemorySqlite
{
    protected function guardTestDatabase(): void
    {
        try {
            InMemorySqliteGuard::assertSafe(
                (array) config('database.connections.'.config('database.default')),
                (string) config('database.default'),
                (string) config('app.env'),
            );
        } catch (RuntimeException $exception) {
            $this->fail($exception->getMessage());
        }
    }
}
