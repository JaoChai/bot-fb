<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Static guard for the health-experiment test suite (review round 1510):
 * everything must run on the sqlite :memory: TESTING connection and
 * nothing else. The connection URL override ('url' / DB_URL) is rejected
 * outright — the framework's ConfigurationUrlParser merges url-derived
 * driver/database OVER the raw config, so a URL can silently point the
 * "sqlite" connection at a real database.
 *
 * Failure messages are constant strings: real configuration values are
 * never included.
 */
final class InMemorySqliteGuard
{
    public static function assertSafe(array $connection, string $default, string $environment): void
    {
        $url = $connection['url'] ?? null;

        if (is_string($url) && trim($url) !== '') {
            throw new RuntimeException('Unsafe test database: a connection URL override is not allowed.');
        }

        $driver = $connection['driver'] ?? null;
        $database = $connection['database'] ?? null;

        if ($default !== 'sqlite' || $driver !== 'sqlite' || $database !== ':memory:' || $environment !== 'testing') {
            throw new RuntimeException('Unsafe test database: only the sqlite :memory: testing connection is allowed.');
        }
    }
}
