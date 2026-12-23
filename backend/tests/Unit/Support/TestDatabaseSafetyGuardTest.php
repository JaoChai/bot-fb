<?php

namespace Tests\Unit\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use RuntimeException;
use Tests\TestCase;

class TestDatabaseSafetyGuardTest extends PhpUnitTestCase
{
    public function test_allows_sqlite_connection_without_url_override(): void
    {
        TestCase::assertSafeDatabaseConfig('sqlite', [
            'driver' => 'sqlite',
            'url' => null,
            'database' => ':memory:',
        ]);

        $this->assertTrue(true);
    }

    #[DataProvider('safeLoopbackConfigsProvider')]
    public function test_allows_loopback_hosts_for_non_sqlite_connections(string $connectionName, array $config): void
    {
        TestCase::assertSafeDatabaseConfig($connectionName, $config);

        $this->assertTrue(true);
    }

    public static function safeLoopbackConfigsProvider(): array
    {
        return [
            'pgsql 127.0.0.1' => ['pgsql', ['driver' => 'pgsql', 'host' => '127.0.0.1', 'url' => null]],
            'pgsql localhost' => ['pgsql', ['driver' => 'pgsql', 'host' => 'localhost', 'url' => null]],
            'pgsql LOCALHOST uppercase' => ['pgsql', ['driver' => 'pgsql', 'host' => 'LOCALHOST', 'url' => null]],
            'pgsql ::1' => ['pgsql', ['driver' => 'pgsql', 'host' => '::1', 'url' => null]],
            'pgsql DB_URL 127.0.0.1' => ['pgsql', ['driver' => 'pgsql', 'host' => 'remote.invalid', 'url' => 'postgres://user:pass@127.0.0.1:5432/testdb']],
            'pgsql DB_URL localhost' => ['pgsql', ['driver' => 'pgsql', 'host' => 'remote.invalid', 'url' => 'postgresql://user:pass@localhost:5432/testdb']],
            'pgsql DB_URL ipv6 loopback' => ['pgsql', ['driver' => 'pgsql', 'host' => 'remote.invalid', 'url' => 'postgres://user:pass@[::1]:5432/testdb']],
            'pgsql host array loopback' => ['pgsql', ['driver' => 'pgsql', 'host' => ['127.0.0.1', 'localhost', '::1'], 'url' => null]],
            'pgsql read write loopback' => ['pgsql', [
                'driver' => 'pgsql',
                'read' => ['host' => ['127.0.0.1']],
                'write' => ['host' => ['localhost']],
                'url' => null,
            ]],
            'sqlite DB_URL memory' => ['sqlite', ['driver' => 'sqlite', 'url' => 'sqlite:///:memory:']],
        ];
    }

    #[DataProvider('unsafeConfigsProvider')]
    public function test_rejects_non_local_and_unsafe_configurations_without_leaking_secrets(
        string $connectionName,
        ?array $config,
        array $forbiddenSubstrings,
    ): void {
        try {
            TestCase::assertSafeDatabaseConfig($connectionName, $config);
            $this->fail('Expected RuntimeException was not thrown for unsafe database configuration.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Refusing to run tests:', $e->getMessage());
            foreach ($forbiddenSubstrings as $secret) {
                $this->assertStringNotContainsString(
                    $secret,
                    $e->getMessage(),
                    'Safety guard exception message must not leak URL, host, or credentials.'
                );
            }
        }
    }

    public static function unsafeConfigsProvider(): array
    {
        return [
            'pgsql remote host' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => 'ep-remote-db.invalid', 'password' => 'top-secret-pw', 'url' => null],
                ['ep-remote-db.invalid', 'top-secret-pw'],
            ],
            'pgsql remote DB_URL overriding localhost host' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => '127.0.0.1', 'url' => 'postgres://dbuser:super_secret_pw@ep-remote-db.invalid:5432/prod?sslmode=require'],
                ['postgres://', 'dbuser', 'super_secret_pw', 'ep-remote-db.invalid', 'prod'],
            ],
            'sqlite connection hijacked by remote postgres DB_URL' => [
                'sqlite',
                ['driver' => 'sqlite', 'database' => ':memory:', 'url' => 'postgresql://dbuser:hijack_secret@ep-remote-db.invalid:5432/prod'],
                ['postgresql://', 'dbuser', 'hijack_secret', 'ep-remote-db.invalid', 'prod'],
            ],
            'DB_URL query param host override' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => '127.0.0.1', 'url' => 'postgres://dbuser:query_secret@127.0.0.1:5432/test?host=ep-remote-db.invalid'],
                ['postgres://', 'dbuser', 'query_secret', 'ep-remote-db.invalid'],
            ],
            'DB_URL query param hostaddr override' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => '127.0.0.1', 'url' => 'postgres://dbuser:addr_secret@127.0.0.1:5432/test?hostaddr=203.0.113.10'],
                ['postgres://', 'dbuser', 'addr_secret', '203.0.113.10'],
            ],
            'spoofed localhost subdomain' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => 'localhost.attacker.invalid', 'url' => null],
                ['localhost.attacker.invalid'],
            ],
            'spoofed 127.0.0.1 subdomain' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => '127.0.0.1.attacker.invalid', 'url' => null],
                ['127.0.0.1.attacker.invalid'],
            ],
            'non-loopback 127.0.0.2' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => '127.0.0.2', 'url' => null],
                ['127.0.0.2'],
            ],
            'empty host falls back to PGHOST' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => '', 'url' => null],
                [],
            ],
            'missing host key' => [
                'pgsql',
                ['driver' => 'pgsql', 'url' => null],
                [],
            ],
            'host array containing one remote host' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => ['127.0.0.1', 'ep-remote-db.invalid'], 'url' => null],
                ['ep-remote-db.invalid'],
            ],
            'read host remote while write host local' => [
                'pgsql',
                ['driver' => 'pgsql', 'read' => ['host' => 'ep-remote-read.invalid'], 'write' => ['host' => '127.0.0.1'], 'url' => null],
                ['ep-remote-read.invalid'],
            ],
            'malformed DB_URL with secret' => [
                'pgsql',
                ['driver' => 'pgsql', 'host' => '127.0.0.1', 'url' => 'http://:malformed_secret_pw@:badport'],
                ['malformed_secret_pw', 'badport'],
            ],
            'missing connection config' => [
                'pgsql',
                null,
                [],
            ],
        ];
    }

    public function test_base_test_case_blocks_remote_db_url_before_refresh_database_runs(): void
    {
        $probe = new class('probe') extends TestCase
        {
            use RefreshDatabase;

            public bool $refreshDatabaseCalled = false;

            public function probe(): void {}

            protected function refreshApplication(): void
            {
                parent::refreshApplication();

                config([
                    'database.default' => 'pgsql',
                    'database.connections.pgsql.host' => '127.0.0.1',
                    'database.connections.pgsql.url' => 'postgres://u:never_print_secret@ep-remote-db.invalid:5432/prod',
                ]);
            }

            protected function refreshDatabase(): void
            {
                $this->refreshDatabaseCalled = true;
            }

            public function runSetUp(): void
            {
                $this->setUp();
            }

            public function runTearDown(): void
            {
                $this->tearDown();
            }
        };

        try {
            $probe->runSetUp();
            $this->fail('Expected TestCase::setUp() to refuse remote DB_URL before RefreshDatabase.');
        } catch (RuntimeException $e) {
            $this->assertFalse($probe->refreshDatabaseCalled, 'RefreshDatabase must NOT run when the database host is unsafe.');
            $this->assertStringNotContainsString('never_print_secret', $e->getMessage());
            $this->assertStringNotContainsString('ep-remote-db.invalid', $e->getMessage());
            $this->assertStringNotContainsString('postgres://', $e->getMessage());
        } finally {
            $probe->runTearDown();
        }
    }
}
