<?php

namespace Tests\Feature;

use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Support\Facades\DB;
use Tests\Support\UnsafeTestDatabaseError;
use Tests\TestCase;
use Throwable;

class TestDatabaseConnectionGuardTest extends TestCase
{
    public function test_unused_unsafe_connection_in_config_does_not_fail_test(): void
    {
        config([
            'database.connections.mhha_acc.url' => 'postgres://stockuser:unused_secret_pw@unused-stock.invalid:5432/stockdb',
        ]);
        DB::purge('mhha_acc');

        // Default connection still works normally; unused mhha_acc is never rejected.
        $rows = DB::select('SELECT 1 AS ok');

        $this->assertSame(1, (int) $rows[0]->ok);
    }

    public function test_blocks_mhha_acc_with_remote_url_before_opening_pdo_without_leaking_host_or_credentials(): void
    {
        config([
            'database.connections.mhha_acc' => [
                'driver' => 'pgsql',
                'url' => 'postgres://stockuser:mhha_secret_pw@ep-stock-prod.invalid:5432/mhha_acc_db?sslmode=require',
                'charset' => 'utf8',
                'prefix' => '',
                'search_path' => 'public',
                'sslmode' => 'require',
            ],
        ]);
        DB::purge('mhha_acc');

        $this->assertQueryBlockedWithoutLeaks(
            fn () => DB::connection('mhha_acc')->select('SELECT 1'),
            ['ep-stock-prod.invalid', 'mhha_secret_pw', 'stockuser', 'mhha_acc_db', 'postgres://']
        );
    }

    public function test_blocks_non_default_pgsql_connection_while_default_is_sqlite(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'url' => null,
                'host' => 'ep-non-default-pg.invalid',
                'port' => '5432',
                'database' => 'remote_db',
                'username' => 'pguser',
                'password' => 'non_default_secret_pw',
            ],
        ]);
        DB::purge('pgsql');

        $this->assertQueryBlockedWithoutLeaks(
            fn () => DB::connection('pgsql')->select('SELECT 1'),
            ['ep-non-default-pg.invalid', 'non_default_secret_pw', 'pguser', 'remote_db']
        );
    }

    public function test_blocks_unsafe_read_only_host_in_read_write_split_connection(): void
    {
        config([
            'database.connections.split_read_unsafe' => [
                'driver' => 'pgsql',
                'read' => ['host' => ['ep-unsafe-read.invalid']],
                'write' => ['host' => ['127.0.0.1']],
                'port' => '5432',
                'database' => 'split_db',
                'username' => 'splituser',
                'password' => 'read_split_secret_pw',
            ],
        ]);
        DB::purge('split_read_unsafe');

        $this->assertQueryBlockedWithoutLeaks(
            fn () => DB::connection('split_read_unsafe')->select('SELECT 1'),
            ['ep-unsafe-read.invalid', 'read_split_secret_pw', 'splituser', 'split_db']
        );
    }

    public function test_blocks_unsafe_write_only_host_in_read_write_split_connection(): void
    {
        config([
            'database.connections.split_write_unsafe' => [
                'driver' => 'pgsql',
                'read' => ['host' => ['127.0.0.1']],
                'write' => ['host' => ['ep-unsafe-write.invalid']],
                'port' => '5432',
                'database' => 'split_db',
                'username' => 'splituser',
                'password' => 'write_split_secret_pw',
            ],
        ]);
        DB::purge('split_write_unsafe');

        $this->assertQueryBlockedWithoutLeaks(
            fn () => DB::connection('split_write_unsafe')->statement('SELECT 1'),
            ['ep-unsafe-write.invalid', 'write_split_secret_pw', 'splituser', 'split_db']
        );
    }

    public function test_blocks_connection_reconfigured_mid_test_after_purge(): void
    {
        config([
            'database.connections.reconfigured_conn' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);
        DB::purge('reconfigured_conn');

        // Initially safe SQLite mock works.
        $ok = DB::connection('reconfigured_conn')->select('SELECT 1 AS ok');
        $this->assertSame(1, (int) $ok[0]->ok);

        // Reconfigure mid-test to an unsafe remote PostgreSQL URL and purge.
        config([
            'database.connections.reconfigured_conn' => [
                'driver' => 'pgsql',
                'url' => 'postgresql://reconfiguser:reconfig_secret_pw@ep-reconfigured.invalid:5432/prod_after_purge',
            ],
        ]);
        DB::purge('reconfigured_conn');

        $this->assertQueryBlockedWithoutLeaks(
            fn () => DB::connection('reconfigured_conn')->select('SELECT 1'),
            ['ep-reconfigured.invalid', 'reconfig_secret_pw', 'reconfiguser', 'prod_after_purge', 'postgresql://']
        );
    }

    public function test_allows_in_memory_sqlite_mock_on_mhha_acc(): void
    {
        config([
            'database.connections.mhha_acc' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);
        DB::purge('mhha_acc');

        $rows = DB::connection('mhha_acc')->select('SELECT 1 AS ok');

        $this->assertSame(1, (int) $rows[0]->ok);
    }

    public function test_allows_loopback_127_0_0_1_through_connection_factory(): void
    {
        $connector = $this->app->make('db.factory')->createConnector([
            'name' => 'pgsql',
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => '5432',
            'database' => 'botfb_test',
            'username' => 'botfb_test',
            'password' => 'local_only',
        ]);

        $this->assertInstanceOf(PostgresConnector::class, $connector);
    }

    /**
     * @param  list<string>  $forbiddenSubstrings
     */
    private function assertQueryBlockedWithoutLeaks(callable $operation, array $forbiddenSubstrings): void
    {
        try {
            $operation();
            $this->fail('Expected UnsafeTestDatabaseError was not thrown.');
        } catch (Throwable $e) {
            $this->assertInstanceOf(
                UnsafeTestDatabaseError::class,
                $e,
                'Expected UnsafeTestDatabaseError (unwrapped, not QueryException); got '.$e::class.': '.$e->getMessage()
            );
            $this->assertStringStartsWith('Refusing to run tests:', $e->getMessage());

            foreach ($forbiddenSubstrings as $secret) {
                $this->assertStringNotContainsString(
                    $secret,
                    $e->getMessage(),
                    'Final error message must not leak host, URL, database name, or credentials.'
                );
            }
        }
    }
}
