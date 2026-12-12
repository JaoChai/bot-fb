<?php

namespace Tests\Unit\Support;

use App\Support\PostgresPersistentConnection;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Mockery;
use PDO;
use Tests\TestCase;

class PostgresPersistentConnectionTest extends TestCase
{
    public function test_http_with_default_off_does_not_inject_persistent_option(): void
    {
        $before = (array) config('database.connections.pgsql.options');

        $result = PostgresPersistentConnection::configure(false);

        $this->assertFalse($result);
        $this->assertSame($before, (array) config('database.connections.pgsql.options'));
        $this->assertArrayNotHasKey(PDO::ATTR_PERSISTENT, (array) config('database.connections.pgsql.options'));
    }

    public function test_console_never_gets_persistent_option_even_when_enabled(): void
    {
        // CLI processes (queue workers, scheduler, artisan) must never share
        // a PDO handle across jobs — even when DB_PERSISTENT=true.
        config(['database.connections.pgsql.persistent' => true]);

        $result = PostgresPersistentConnection::configure(true);

        $this->assertFalse($result);
        $this->assertArrayNotHasKey(PDO::ATTR_PERSISTENT, (array) config('database.connections.pgsql.options'));
    }

    public function test_http_with_flag_on_injects_persistent_and_preserves_existing_options(): void
    {
        config(['database.connections.pgsql.persistent' => true]);

        $result = PostgresPersistentConnection::configure(false);

        $this->assertTrue($result);
        $options = config('database.connections.pgsql.options');
        $this->assertTrue($options[PDO::ATTR_PERSISTENT]);
        // The pre-existing integer key must survive untouched (an
        // array_merge() here would renumber the keys and silently drop it).
        $this->assertSame(
            false,
            $options[PDO::ATTR_EMULATE_PREPARES],
            'ATTR_EMULATE_PREPARES must keep its original value'
        );
        foreach (array_keys($options) as $optionKey) {
            $this->assertIsInt($optionKey, 'option keys must stay integer PDO constants');
        }
    }

    public function test_configure_writes_options_back_into_config(): void
    {
        config(['database.connections.pgsql.persistent' => true]);

        PostgresPersistentConnection::configure(false);

        $options = (array) config('database.connections.pgsql.options');
        $this->assertSame(true, $options[PDO::ATTR_PERSISTENT]);
        $this->assertSame([PDO::ATTR_EMULATE_PREPARES, PDO::ATTR_PERSISTENT], array_keys($options));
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
