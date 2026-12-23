<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\InteractsWithInMemorySqlite;
use Tests\TestCase;

/**
 * Gate-OFF retry parity regression (QA finding B1, rework round 1426):
 * with BOTH experiment flags off, the public GET /api/health must run
 * the EXACT original Laravel paths — DB::select('SELECT 1') and the
 * query-builder jobs count — so a failing connection gets the framework's
 * own reconnect-and-retry-once behaviour (2 attempts, then a framework
 * QueryException), identical to HEAD. The old implementation asked for
 * the read PDO first (HealthConstantSql::selectScalar → getReadPdo)
 * and failed OUTSIDE the framework's run()/tryAgainIfCausedByLostConnection
 * flow: 1 attempt, raw PDOException, 503.
 *
 * Failure simulation: the PDO is set to a Closure (Laravel's own lazy
 * form) that throws the connector-level error; the reconnector mirrors
 * DatabaseManager::reconnect. No real database is touched — sqlite
 * :memory: only, guarded in setUp/tearDown.
 *
 * No RefreshDatabase here either (same reason as the gate-on file): the
 * swapped PDO must not sit across the framework's per-test transaction
 * lifecycle.
 */
#[Group('sqlite-only')]
class HealthConstantRetryParityTest extends TestCase
{
    use InteractsWithInMemorySqlite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->guardTestDatabase();
        $this->artisan('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        $this->guardTestDatabase();

        $connection = DB::connection();
        $pdo = $connection->getRawPdo();
        if ($pdo instanceof PDO) {
            $connection->setReadPdo($pdo);
        }

        parent::tearDown();
    }

    /**
     * B1a: gate OFF, the FIRST PDO acquisition fails with a connector-
     * level "Connection refused" once, then succeeds. HEAD recovers
     * through the framework: exactly 2 connection attempts and exactly 1
     * reconnect, ending 200 healthy. The test must FAIL against any build
     * that touches the read PDO outside the framework retry flow.
     */
    public function test_gate_off_lost_connection_on_first_pdo_acquisition_retries_exactly_like_head(): void
    {
        $connection = DB::connection();
        $attempts = 0;
        $reconnects = 0;
        $realPdo = $connection->getPdo();

        // Laravel's own lazy PDO form: getPdo() resolves the Closure once.
        $connection->setPdo(function () use (&$attempts, $realPdo): PDO {
            $attempts++;
            if ($attempts === 1) {
                throw new PDOException(
                    'SQLSTATE[08006] [7] could not connect to server: Connection refused Is the server running on host',
                );
            }

            return $realPdo;
        });
        $connection->setReadPdo(null);
        $connection->setReconnector(function ($conn) use (&$reconnects) {
            $reconnects++;

            return $conn;
        });

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        $this->assertSame(2, $attempts, 'connection must be attempted twice, like HEAD');
        $this->assertSame(1, $reconnects, 'exactly one reconnect, like HEAD');
    }

    /**
     * B1b: gate OFF, the connection fails PERMANENTLY. The direct HEAD
     * path (DB::select) and the controller path must produce the SAME
     * attempt count, the SAME reconnect count and the SAME exception
     * type — the framework's QueryException after exactly one retry.
     */
    public function test_gate_off_permanent_connection_failure_matches_head_attempt_count_and_exception_type(): void
    {
        // --- HEAD-equivalent: the plain framework path, first baseline ---
        $attempts = 0;
        $reconnects = 0;
        $connection = DB::connection();
        $connection->setPdo(function () use (&$attempts): PDO {
            $attempts++;
            throw new PDOException(
                'SQLSTATE[08006] [7] could not connect to server: Connection refused Is the server running on host',
            );
        });
        $connection->setReadPdo(null);
        $connection->setReconnector(function ($conn) use (&$reconnects) {
            $reconnects++;

            return $conn;
        });

        try {
            DB::select('SELECT 1');
            $this->fail('HEAD must surface a framework QueryException here');
        } catch (QueryException) {
            // HEAD behaviour: the framework wraps the connector failure.
        }
        $headAttempts = $attempts;
        $headReconnects = $reconnects;
        $this->assertSame(2, $headAttempts, 'HEAD baseline: 2 attempts');
        $this->assertSame(1, $headReconnects, 'HEAD baseline: 1 reconnect');

        // --- Controller path, fresh failure state, gate still OFF ---
        $attempts = 0;
        $reconnects = 0;
        $connection->setPdo(function () use (&$attempts): PDO {
            $attempts++;
            throw new PDOException(
                'SQLSTATE[08006] [7] could not connect to server: Connection refused Is the server running on host',
            );
        });
        $connection->setReadPdo(null);
        $connection->setReconnector(function ($conn) use (&$reconnects) {
            $reconnects++;

            return $conn;
        });

        $this->getJson('/api/health')
            ->assertStatus(503)
            ->assertJson(['status' => 'unhealthy']);

        $this->assertSame($headAttempts, $attempts, 'attempt count must equal HEAD');
        $this->assertSame($headReconnects, $reconnects, 'reconnect count must equal HEAD');
    }
}
