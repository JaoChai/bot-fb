<?php

namespace Tests;

use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\ConfigurationUrlParser;
use RuntimeException;
use Tests\Support\SafeTestConnectionFactory;
use Throwable;

/**
 * Base test case with database safety guards preventing tests from opening
 * non-SQLite PDO connections to any host outside 127.0.0.1, localhost, or ::1.
 *
 * Scope note: These guards apply only to tests extending Tests\TestCase and do
 * not cover test classes extending PHPUnit\Framework\TestCase directly.
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * Loopback hosts permitted when running tests against a non-SQLite database.
     *
     * @var list<string>
     */
    private const ALLOWED_TEST_DB_HOSTS = [
        '127.0.0.1',
        'localhost',
        '::1',
    ];

    /**
     * Boot the application and install SafeTestConnectionFactory so every
     * database connection (default, non-default, read/write split, or
     * reconfigured/purged mid-test) is checked before opening a real PDO.
     *
     * @return Application
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $factory = new SafeTestConnectionFactory($app);
        $app->instance('db.factory', $factory);

        // DatabaseServiceProvider::boot() resolves `db` during bootstrap and
        // injects the original ConnectionFactory into DatabaseManager::$factory.
        // Rebind that property on the live DatabaseManager instance so already-
        // wired resolvers (including Model::$resolver and DB facade) use the
        // guarded factory without opening any connection during bootstrap.
        if ($app->resolved('db')) {
            $manager = $app->make('db');

            if ($manager instanceof DatabaseManager) {
                Closure::bind(
                    function () use ($factory): void {
                        $this->factory = $factory;
                    },
                    $manager,
                    DatabaseManager::class
                )();
            }
        }

        return $app;
    }

    protected function setUpTraits()
    {
        $this->assertSafeTestDatabase();

        return parent::setUpTraits();
    }

    protected function assertSafeTestDatabase(): void
    {
        $defaultConnection = (string) config('database.default', '');
        $connectionConfig = config("database.connections.{$defaultConnection}");

        self::assertSafeDatabaseConfig(
            $defaultConnection,
            is_array($connectionConfig) ? $connectionConfig : null
        );
    }

    /**
     * Refuse to run tests against any non-SQLite database whose resolved host
     * (including hosts resolved from DB_URL or read/write overrides) is not a
     * local loopback address. Never interpolates URLs, hosts, or credentials.
     *
     * @param  array<string, mixed>|null  $connectionConfig
     */
    public static function assertSafeDatabaseConfig(string $defaultConnection, ?array $connectionConfig): void
    {
        if ($defaultConnection === '' || $connectionConfig === null || $connectionConfig === []) {
            throw new RuntimeException(
                'Refusing to run tests: default database connection configuration is missing.'
            );
        }

        $resolved = self::parseConnectionConfig($connectionConfig);
        $driver = strtolower((string) ($resolved['driver'] ?? ''));

        $readConfig = isset($resolved['read']) && is_array($resolved['read'])
            ? self::parseConnectionConfig($resolved['read'])
            : null;
        $writeConfig = isset($resolved['write']) && is_array($resolved['write'])
            ? self::parseConnectionConfig($resolved['write'])
            : null;

        if ($driver === 'sqlite' && $readConfig === null && $writeConfig === null) {
            return;
        }

        if ($driver === '') {
            throw new RuntimeException(
                'Refusing to run tests: database driver could not be determined safely.'
            );
        }

        $hostsToCheck = [];
        $hasSplitHosts = false;

        foreach ([$readConfig, $writeConfig] as $splitConfig) {
            if ($splitConfig === null) {
                continue;
            }

            if (array_key_exists('host', $splitConfig)) {
                $hasSplitHosts = true;
                $hostsToCheck = array_merge($hostsToCheck, self::extractHosts($splitConfig['host']));
            }

            if (array_key_exists('hostaddr', $splitConfig) && $splitConfig['hostaddr'] !== null && $splitConfig['hostaddr'] !== '') {
                $hostsToCheck = array_merge($hostsToCheck, self::extractHosts($splitConfig['hostaddr']));
            }
        }

        if (! $hasSplitHosts || array_key_exists('host', $resolved)) {
            if (! array_key_exists('host', $resolved) && ! $hasSplitHosts) {
                throw new RuntimeException(
                    'Refusing to run tests: non-SQLite database host must be 127.0.0.1, localhost, or ::1.'
                );
            }

            if (array_key_exists('host', $resolved)) {
                $hostsToCheck = array_merge($hostsToCheck, self::extractHosts($resolved['host']));
            }
        }

        if (array_key_exists('hostaddr', $resolved) && $resolved['hostaddr'] !== null && $resolved['hostaddr'] !== '') {
            $hostsToCheck = array_merge($hostsToCheck, self::extractHosts($resolved['hostaddr']));
        }

        if ($hostsToCheck === []) {
            throw new RuntimeException(
                'Refusing to run tests: non-SQLite database host must be 127.0.0.1, localhost, or ::1.'
            );
        }

        foreach ($hostsToCheck as $host) {
            if (! self::isAllowedLoopbackHost($host)) {
                throw new RuntimeException(
                    'Refusing to run tests: non-SQLite database host must be 127.0.0.1, localhost, or ::1.'
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function parseConnectionConfig(array $config): array
    {
        if (array_key_exists('url', $config) && $config['url'] !== null && $config['url'] !== '') {
            if (! is_string($config['url']) || trim($config['url']) === '') {
                throw new RuntimeException(
                    'Refusing to run tests: database URL configuration is invalid.'
                );
            }
        }

        try {
            $parsed = (new ConfigurationUrlParser)->parseConfiguration($config);
        } catch (Throwable) {
            throw new RuntimeException(
                'Refusing to run tests: database URL could not be parsed safely.'
            );
        }

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * @return list<string>
     */
    private static function extractHosts(mixed $rawHost): array
    {
        if (is_string($rawHost)) {
            return [$rawHost];
        }

        if (is_array($rawHost) && $rawHost !== []) {
            $hosts = [];
            foreach ($rawHost as $entry) {
                if (! is_string($entry)) {
                    throw new RuntimeException(
                        'Refusing to run tests: non-SQLite database host must be 127.0.0.1, localhost, or ::1.'
                    );
                }
                $hosts[] = $entry;
            }

            return $hosts;
        }

        throw new RuntimeException(
            'Refusing to run tests: non-SQLite database host must be 127.0.0.1, localhost, or ::1.'
        );
    }

    private static function isAllowedLoopbackHost(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        return in_array(strtolower($host), self::ALLOWED_TEST_DB_HOSTS, true);
    }
}
