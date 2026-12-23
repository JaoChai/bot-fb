<?php

namespace Tests\Unit\Support;

use App\Support\PostgresPersistentConnection;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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
        $originalEmulate = config('database.connections.pgsql.options')[PDO::ATTR_EMULATE_PREPARES];
        config(['database.connections.pgsql.persistent' => true]);

        $this->assertTrue(PostgresPersistentConnection::injectPersistentOption());

        $options = (array) config('database.connections.pgsql.options');
        $this->assertSame(true, $options[PDO::ATTR_PERSISTENT]);
        // The pre-existing integer key must survive untouched (an
        // array_merge() here would renumber the keys and silently drop it).
        $this->assertSame(
            $originalEmulate,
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

    // ---- Round 4b: cleanup must never throw and never log raw values ----

    /**
     * Controllable fake PDO for the cleanup failure paths. The FAKE-MARKER
     * strings stand in for what a real driver exception message may embed
     * (SQL fragments, column values) — they are NOT real secrets, and every
     * test below proves they never reach the log.
     */
    private function fakePdo(bool $inTransaction, ?string $inTransactionThrow = null, ?string $rollBackThrow = null): PDO
    {
        return new class($inTransaction, $inTransactionThrow, $rollBackThrow) extends PDO
        {
            public int $inTransactionCalls = 0;

            public int $rollBackCalls = 0;

            public function __construct(
                private bool $inTransaction,
                private ?string $inTransactionThrow,
                private ?string $rollBackThrow,
            ) {
                // No parent::__construct(): skip the driver bootstrap.
            }

            public function inTransaction(): bool
            {
                $this->inTransactionCalls++;

                if ($this->inTransactionThrow !== null) {
                    throw new RuntimeException($this->inTransactionThrow);
                }

                return $this->inTransaction;
            }

            public function rollBack(): bool
            {
                $this->rollBackCalls++;

                if ($this->rollBackThrow !== null) {
                    throw new RuntimeException($this->rollBackThrow);
                }

                return true;
            }
        };
    }

    private function bindCleanupPdo(PDO $pdo): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getRawPdo')->andReturn($pdo);
        $manager = Mockery::mock(DatabaseManager::class);
        $manager->shouldReceive('getConnections')->andReturn(['pgsql' => $connection]);
        $this->app->instance('db', $manager);
    }

    public function test_cleanup_survives_in_transaction_failure(): void
    {
        // A dead connection can make inTransaction() throw inside
        // terminating()/shutdown: cleanup must swallow it, never escape.
        $pdo = $this->fakePdo(false, inTransactionThrow: 'FAKE-MARKER inTransaction blew up with FAKE session values');
        $this->bindCleanupPdo($pdo);

        PostgresPersistentConnection::cleanupOpenTransaction();

        $this->assertSame(1, $pdo->inTransactionCalls);
        $this->assertSame(0, $pdo->rollBackCalls, 'an unreadable transaction state must not get a rollback attempt');
    }

    public function test_cleanup_survives_connection_lookup_failure(): void
    {
        // The manager lookup itself (getConnections) sits inside shutdown:
        // if it throws, cleanup must swallow it.
        $manager = Mockery::mock(DatabaseManager::class);
        $manager->shouldReceive('getConnections')->andThrow(new RuntimeException('FAKE-MARKER manager blew up'));
        $this->app->instance('db', $manager);

        PostgresPersistentConnection::cleanupOpenTransaction();

        $this->assertSame($manager, app('db'), 'cleanup must not replace or re-resolve the manager');
    }

    public function test_cleanup_logs_safe_failure_without_raw_message_when_roll_back_fails(): void
    {
        // rollBack() throws with a message that (in real life) can embed SQL
        // values: the log must carry the constant failure message + the
        // exception CLASS only — never the raw message, and the failure must
        // never be reported as a successful rollback.
        $pdo = $this->fakePdo(true, rollBackThrow: 'FAKE-MARKER rollBack blew up with FAKE column values');
        $this->bindCleanupPdo($pdo);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context = []): bool {
                return $message === 'Persistent-connection transaction cleanup FAILED to roll back an open transaction'
                    && ($context['exception_class'] ?? null) === RuntimeException::class
                    && ! array_key_exists('message', $context)
                    && ! str_contains(json_encode($context) ?: '', 'FAKE-MARKER');
            });

        PostgresPersistentConnection::cleanupOpenTransaction();

        $this->assertSame(1, $pdo->rollBackCalls);
    }

    public function test_cleanup_survives_logger_failure_after_successful_rollback(): void
    {
        // Even the logger failing must not let anything escape cleanup
        // during terminating()/shutdown.
        $pdo = $this->fakePdo(true);
        $this->bindCleanupPdo($pdo);

        Log::shouldReceive('warning')->andThrow(new RuntimeException('FAKE-MARKER logger is down'));

        PostgresPersistentConnection::cleanupOpenTransaction();

        $this->assertSame(1, $pdo->rollBackCalls, 'the rollback itself must still have happened');
    }

    public function test_cleanup_survives_logger_failure_after_failed_rollback(): void
    {
        // Double failure (rollback threw AND logger threw): still no escape,
        // and no misleading "rolled back" report anywhere.
        $pdo = $this->fakePdo(true, rollBackThrow: 'FAKE-MARKER rollBack blew up');
        $this->bindCleanupPdo($pdo);

        Log::shouldReceive('warning')->andThrow(new RuntimeException('FAKE-MARKER logger is down'));

        PostgresPersistentConnection::cleanupOpenTransaction();

        $this->assertSame(1, $pdo->rollBackCalls);
    }

    public function test_cleanup_success_log_stays_constant_and_value_free(): void
    {
        // Normal case: the success log keeps its constant message and carries
        // no raw values in context.
        $pdo = $this->fakePdo(true);
        $this->bindCleanupPdo($pdo);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context = []): bool {
                return $message === 'Rolled back an open pgsql transaction left behind by an earlier request (persistent connection cleanup)'
                    && $context === [];
            });

        PostgresPersistentConnection::cleanupOpenTransaction();

        $this->assertSame(1, $pdo->rollBackCalls);
    }
}
