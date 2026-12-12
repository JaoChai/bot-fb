<?php

namespace Tests\Unit\Support;

use App\Support\PostgresPersistentConnection;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PostgresPersistentConnectionTest extends TestCase
{
    public function test_should_enable_requires_all_five_runtime_signals_together(): void
    {
        // The single enabling combination: a real HTTP PHP-FPM request inside
        // the Cloudflare container (marker forwarded by src/index.ts), on
        // staging, with a pgsql default connection and a strict-boolean
        // DB_PERSISTENT=true flag.
        $this->assertTrue(PostgresPersistentConnection::shouldEnable(
            false, 'fpm-fcgi', 'true', 'staging', 'pgsql', true,
        ));
    }

    public static function provide_disabled_combinations(): array
    {
        // Every combination with ONE signal missing or wrong must stay OFF
        // (fail-closed): production/Railway with the flag set, a Railway-like
        // staging without the Cloudflare container marker, non-FPM SAPIs,
        // CLI processes, non-pgsql connections, and any non-boolean flag.
        return [
            'console process (CLI worker/scheduler/artisan)' => [true, 'fpm-fcgi', 'true', 'staging', 'pgsql', true],
            'sapi cli' => [false, 'cli', 'true', 'staging', 'pgsql', true],
            'sapi cli-server' => [false, 'cli-server', 'true', 'staging', 'pgsql', true],
            'sapi cgi-fcgi' => [false, 'cgi-fcgi', 'true', 'staging', 'pgsql', true],
            'container marker missing (Railway-like staging)' => [false, 'fpm-fcgi', null, 'staging', 'pgsql', true],
            'container marker wrong value' => [false, 'fpm-fcgi', 'TRUE', 'staging', 'pgsql', true],
            'app_env production with flag and marker set' => [false, 'fpm-fcgi', 'true', 'production', 'pgsql', true],
            'app_env local' => [false, 'fpm-fcgi', 'true', 'local', 'pgsql', true],
            'app_env missing' => [false, 'fpm-fcgi', 'true', null, 'pgsql', true],
            'default connection not pgsql' => [false, 'fpm-fcgi', 'true', 'staging', 'sqlite', true],
            'default connection missing' => [false, 'fpm-fcgi', 'true', 'staging', null, true],
            'flag off' => [false, 'fpm-fcgi', 'true', 'staging', 'pgsql', false],
            'flag missing' => [false, 'fpm-fcgi', 'true', 'staging', 'pgsql', null],
            'flag string "true"' => [false, 'fpm-fcgi', 'true', 'staging', 'pgsql', 'true'],
            'flag int 1' => [false, 'fpm-fcgi', 'true', 'staging', 'pgsql', 1],
        ];
    }

    #[DataProvider('provide_disabled_combinations')]
    public function test_any_missing_or_wrong_signal_keeps_the_experiment_off(
        bool $runningInConsole,
        string $sapi,
        ?string $containerMarker,
        ?string $appEnv,
        ?string $defaultConnection,
        mixed $persistentFlag,
    ): void {
        $this->assertFalse(PostgresPersistentConnection::shouldEnable(
            $runningInConsole, $sapi, $containerMarker, $appEnv, $defaultConnection, $persistentFlag,
        ));
    }

    public function test_disabled_process_injects_nothing_and_never_registers_cleanup_hooks(): void
    {
        // This phpunit process boots the REAL AppServiceProvider::register()
        // on a CLI SAPI with APP_ENV=testing: the five-signal gate must keep
        // BOTH the PDO option and the cleanup hooks off.
        $before = (array) config('database.connections.pgsql.options');
        config(['database.connections.pgsql.persistent' => true]);

        $this->assertFalse(PostgresPersistentConnection::configure(false));
        $this->assertFalse(PostgresPersistentConnection::cleanupHooksRegistered());
        $this->assertSame($before, (array) config('database.connections.pgsql.options'));
        $this->assertArrayNotHasKey(PDO::ATTR_PERSISTENT, (array) config('database.connections.pgsql.options'));
    }

    public function test_inject_persistent_option_requires_strict_boolean_flag(): void
    {
        $before = (array) config('database.connections.pgsql.options');

        $this->assertFalse(PostgresPersistentConnection::injectPersistentOption());
        $this->assertSame($before, (array) config('database.connections.pgsql.options'));
        $this->assertArrayNotHasKey(PDO::ATTR_PERSISTENT, (array) config('database.connections.pgsql.options'));
    }

    public function test_inject_persistent_option_preserves_existing_integer_option_keys(): void
    {
        config(['database.connections.pgsql.persistent' => true]);

        $this->assertTrue(PostgresPersistentConnection::injectPersistentOption());

        $options = (array) config('database.connections.pgsql.options');
        $this->assertSame(true, $options[PDO::ATTR_PERSISTENT]);
        // The pre-existing integer key must survive untouched (an
        // array_merge() here would renumber the keys and silently drop it).
        $this->assertSame(
            false,
            $options[PDO::ATTR_EMULATE_PREPARES],
            'ATTR_EMULATE_PREPARES must keep its original value'
        );
        $this->assertSame([PDO::ATTR_EMULATE_PREPARES, PDO::ATTR_PERSISTENT], array_keys($options));
        foreach (array_keys($options) as $optionKey) {
            $this->assertIsInt($optionKey, 'option keys must stay integer PDO constants');
        }
    }

    public function test_cleanup_does_not_boot_the_database_manager(): void
    {
        // /up must stay DB-free: cleanup must never OPEN a pgsql connection.
        // (The db manager itself can already be resolved at boot by other
        // providers — the invariant that matters is established connections:
        // DatabaseManager::getConnections() only lists OPEN connections, so
        // it must stay empty and cleanup must not add to it.)
        PostgresPersistentConnection::cleanupOpenTransaction();

        $this->assertSame([], DB::getConnections());
    }

    public function test_cleanup_rolls_back_a_leftover_open_transaction(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->beginTransaction();
        $this->assertTrue($pdo->inTransaction());

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getRawPdo')->andReturn($pdo);
        $manager = Mockery::mock(DatabaseManager::class);
        $manager->shouldReceive('getConnections')->andReturn(['pgsql' => $connection]);
        $this->app->instance('db', $manager);

        PostgresPersistentConnection::cleanupOpenTransaction();

        $this->assertFalse($pdo->inTransaction(), 'the leftover transaction must be rolled back');
    }

    public function test_cleanup_leaves_healthy_connections_untouched(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $this->assertFalse($pdo->inTransaction());

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getRawPdo')->andReturn($pdo);
        $manager = Mockery::mock(DatabaseManager::class);
        $manager->shouldReceive('getConnections')->andReturn(['pgsql' => $connection]);
        $this->app->instance('db', $manager);

        PostgresPersistentConnection::cleanupOpenTransaction();

        $this->assertFalse($pdo->inTransaction(), 'a healthy connection must not get a rollback');
    }
}
