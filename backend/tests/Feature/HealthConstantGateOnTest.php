<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\HealthConstantSql;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\InteractsWithInMemorySqlite;
use Tests\TestCase;

/**
 * Proves the round-5 experiment's behaviour THROUGH THE CONTROLLER with the
 * gate turned ON — via a test double that overrides only the fail-closed
 * gate decision (emulated/timingEnabled) and the stderr write seam (to
 * capture the timing line). Nothing here can be triggered by
 * an outside HTTP caller: the double is bound in-process by the test.
 *
 * This file intentionally does NOT use RefreshDatabase: the default sqlite
 * connection's PDO is swapped for a recording spy in several tests, and the
 * spy must not sit across the framework's per-test transaction lifecycle.
 * Tables are created directly on the in-memory connection instead.
 */
#[Group('sqlite-only')]
class HealthConstantGateOnTest extends TestCase
{
    use InteractsWithInMemorySqlite;

    private object $spy;

    protected function setUp(): void
    {
        parent::setUp();

        // Fresh FULL schema per app instance on this sqlite :memory: PDO.
        // Deliberately NO RefreshDatabase in this file: the PDO spy must
        // not sit across the framework's per-test transaction lifecycle
        // (RefreshDatabase keeps the in-memory PDO in static state and
        // a swapped PDO broke every later test with a hung transaction).
        $this->guardTestDatabase();
        $this->artisan('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        $this->guardTestDatabase();

        DB::connection()->setReadPdo(DB::connection()->getPdo());

        parent::tearDown();
    }

    public function test_public_path_with_gate_on_runs_both_probes_through_read_pdo_with_per_statement_emulation(): void
    {
        $this->bindEmulatedRunner();

        // The read PDO is where Laravel's own selects run — the experiment
        // must follow the same path (fix for the getPdo review finding).
        $spy = $this->swapReadPdoWithSpy('always_ok');

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        // Statement 1: prepared on the READ PDO with the per-statement
        // emulation option (connection-wide attribute is never touched).
        $this->assertCount(1, $spy->prepared, 'SELECT 1 must be prepared exactly once on the read PDO');
        [$sql, $options] = $spy->prepared[0];
        $this->assertSame('SELECT 1', $sql);
        $this->assertSame(true, $options[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertSame([], $spy->setAttributeCalls, 'connection-wide emulation default must never be written');
    }

    public function test_gate_on_jobs_count_uses_grammar_wrap_table_with_prefix(): void
    {
        // prefix must come from the grammar's wrapTable (review finding) —
        // a plain wrap('jobs') would drop it.
        config(['database.connections.sqlite.prefix' => 'pfx_']);
        DB::purge();
        DB::connection()->statement('create table pfx_jobs (id integer primary key)');
        // Builder sees "jobs" and the grammar applies the prefix once.
        DB::connection()->table('jobs')->insert([['id' => 1], ['id' => 2]]);

        config(['queue.default' => 'database']);
        $this->bindEmulatedRunner();
        $spy = $this->swapReadPdoWithSpy('always_ok');

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        $countPrepared = array_filter(
            $spy->prepared,
            fn (array $entry): bool => str_contains($entry[0], 'count(*)'),
        );
        $this->assertNotEmpty($countPrepared, 'jobs count must be prepared on the read PDO');
        [$sql, $options] = array_values($countPrepared)[0];
        $this->assertStringContainsString('"pfx_jobs"', $sql, 'jobs count must keep the table prefix');
        $this->assertStringContainsString('count(*) as "aggregate"', $sql);
        $this->assertSame(true, $options[PDO::ATTR_EMULATE_PREPARES]);
    }

    public function test_gate_on_lost_connection_reconnects_once_and_retries_emulated_statement(): void
    {
        $this->bindEmulatedRunner();

        // First attempt dies with a lost-connection PDOException; the
        // reconnector swaps in a fresh spy so the retried statement stays
        // observable — mirroring Connection::tryAgainIfCausedByLostConnection.
        $spy = $this->swapReadPdoWithSpy('lost_first');
        $connection = DB::connection();
        $connection->setReconnector(function ($conn) use ($spy): object {
            // Mirror the manager's reconnector: build a FRESH real PDO (on
            // production this is a brand-new connection; here sqlite memory).
            $newReal = new PDO('sqlite::memory:');
            $conn->setPdo($newReal);
            $fresh = $spy->freshSibling($newReal);
            $conn->setReadPdo($fresh);

            return $conn;
        });

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        $this->assertSame('lost', $spy->prepared[0][2]['thrown'], 'first attempt must fail on the spy');
        $this->assertSame(true, $spy->prepared[0][1][PDO::ATTR_EMULATE_PREPARES]);
        $this->assertCount(1, $spy->siblingPrepared, 'retried statement must run on the reconnected read PDO');
        $this->assertSame('SELECT 1', $spy->siblingPrepared[0][0]);
        $this->assertSame(true, $spy->siblingPrepared[0][1][PDO::ATTR_EMULATE_PREPARES]);
    }

    public function test_gate_on_detailed_path_never_routes_through_the_runner(): void
    {
        // Scope fix (review): only the PUBLIC GET /api/health may use the
        // experiment — /api/health/detailed must keep the original queries.
        // Observed through the read-PDO spy: the public statement carries
        // the per-statement emulation option, the detailed one does not.
        $this->bindEmulatedRunner();

        // Create the user BEFORE the spy occupies the PDO slots.
        $user = User::factory()->create();
        $spy = $this->swapReadPdoWithSpy('always_ok');

        $this->getJson('/api/health')->assertOk();

        $this->actingAs($user)->getJson('/api/health/detailed')
            ->assertOk()
            ->assertJsonPath('status', 'healthy');

        $this->assertGreaterThanOrEqual(2, count($spy->prepared), 'public + detailed statements must both appear');
        $publicOptions = $spy->prepared[0][1];
        $detailedOptions = $spy->prepared[1][1];
        $this->assertSame(true, $publicOptions[PDO::ATTR_EMULATE_PREPARES] ?? false, 'public path must emulate');
        $this->assertNotSame(true, $detailedOptions[PDO::ATTR_EMULATE_PREPARES] ?? false, 'detailed path must stay native');
    }

    public function test_gate_on_emulated_prepare_ssl_syscall_eof_reconnects_once_like_laravel(): void
    {
        // QA finding B2: "SSL SYSCALL error: EOF detected" is a lost
        // connection by Laravel's TEXT-based detector — the emulated path
        // must reconnect once and retry, exactly like DB::select.
        $this->bindEmulatedRunner();

        $spy = $this->swapReadPdoWithSpy('ssl_eof');
        $connection = DB::connection();
        $connection->setReconnector(function ($conn) use ($spy): object {
            $newReal = new PDO('sqlite::memory:');
            $conn->setPdo($newReal);
            $fresh = $spy->freshSibling($newReal);
            $conn->setReadPdo($fresh);

            return $conn;
        });

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        $this->assertSame('ssl_eof', $spy->prepared[0][2]['thrown'], 'first prepare must die with the SSL SYSCALL error');
        $this->assertSame(1, $spy->attempts, 'exactly one failed attempt, like DB::select');
        $this->assertCount(1, $spy->siblingPrepared, 'retried exactly once on the reconnected read PDO');
        $this->assertSame('SELECT 1', $spy->siblingPrepared[0][0]);
    }

    public function test_gate_on_lost_connection_inside_a_transaction_is_not_retried_like_head(): void
    {
        // Connection::handleQueryException throws immediately when
        // transactions >= 1 — the runner must mirror that (no reconnect,
        // no third attempt) — QA: never retry inside a transaction.
        $this->bindEmulatedRunner();

        $connection = DB::connection();
        $realPdo = $connection->getPdo();
        $connection->beginTransaction();

        $spy = $this->swapReadPdoWithSpy('lost_first');
        // Inside a transaction getReadPdo() returns the WRITE PDO — both
        // slots must carry the spy for the failure to be observable.
        // NOTE: Connection::setPdo() resets the transaction counter to 0
        // (Laravel 13), so the simulated in-transaction state is restored
        // right after the swap — production never swaps mid-transaction.
        $connection->setPdo($spy);
        $transactions = new \ReflectionProperty($connection, 'transactions');
        $transactions->setAccessible(true);
        $transactions->setValue($connection, 1);

        $reconnects = 0;
        $connection->setReconnector(function ($conn) use (&$reconnects): object {
            $reconnects++;

            return $conn;
        });

        try {
            $this->getJson('/api/health')
                ->assertStatus(503)
                ->assertJson(['status' => 'unhealthy']);

            $this->assertSame('lost', $spy->prepared[0][2]['thrown']);
            $this->assertSame(1, $spy->attempts, 'lost failure inside a transaction must not retry');
            $this->assertSame(0, $reconnects, 'no reconnect inside a transaction — matches HEAD');
        } finally {
            $transactions->setValue($connection, 0);
            $connection->setPdo($realPdo);
            $connection->setReadPdo($realPdo);
            $realPdo->rollBack();
        }
    }

    public function test_gate_on_native_timing_still_reconnects_once_on_lost_connection(): void
    {
        // Native + timing (emulate OFF) — the timing-only double keeps
        // pdo_acquire_ms separated, and a lost connection must still get
        // the framework's one reconnect + retry, same attempt count as HEAD.
        $timingOnly = new class extends HealthConstantSql
        {
            /** Decoded timing payloads captured through the write seam. */
            public array $payloads = [];

            public function gateFlag(string $key): bool
            {
                return $key === 'timing';
            }

            public function writeTimingLine(string $line): void
            {
                $this->payloads[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        };
        $this->app->instance(HealthConstantSql::class, $timingOnly);
        Log::spy();

        $spy = $this->swapReadPdoWithSpy('lost_first');
        $connection = DB::connection();
        $connection->setReconnector(function ($conn) use ($spy): object {
            $newReal = new PDO('sqlite::memory:');
            $conn->setPdo($newReal);
            $fresh = $spy->freshSibling($newReal);
            $conn->setReadPdo($fresh);

            return $conn;
        });

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        $this->assertSame(1, $spy->attempts, 'one failed native attempt');
        $this->assertArrayNotHasKey(PDO::ATTR_EMULATE_PREPARES, $spy->prepared[0][1], 'native mode must not emulate');
        $this->assertCount(1, $spy->siblingPrepared, 'retry on the reconnected read PDO');
        $this->assertArrayNotHasKey(PDO::ATTR_EMULATE_PREPARES, $spy->siblingPrepared[0][1], 'retry stays native too');

        $this->assertCount(1, $timingOnly->payloads, 'exactly one timing line');
        $payload = $timingOnly->payloads[0];
        $this->assertSame('native', $payload['mode']);
        $this->assertNotNull($payload['pdo_acquire_ms']);
        $this->assertNotNull($payload['select1_ms']);
        Log::shouldNotHaveReceived('info');
    }

    public function test_gate_on_native_timing_keeps_first_pdo_acquire_ms_of_select_1(): void
    {
        // PM review (round 1510): pdo_acquire_ms must stay the FIRST read-
        // PDO acquisition of SELECT 1 — the count probe (and any retry)
        // must NOT overwrite it. The pdo Closure delays every acquisition
        // after the first by 100 ms, so an overwritten value lands above
        // 100 ms and fails this assertion.
        $timingOnly = new class extends HealthConstantSql
        {
            /** Decoded timing payloads captured through the write seam. */
            public array $payloads = [];

            public function gateFlag(string $key): bool
            {
                return $key === 'timing';
            }

            public function writeTimingLine(string $line): void
            {
                $this->payloads[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        };
        $this->app->instance(HealthConstantSql::class, $timingOnly);
        $timing = $timingOnly;

        // The FIRST acquisition is delayed 100 ms (a deliberately large
        // simulated value); later acquisitions return instantly. If the
        // count probe (or a retry) overwrites pdo_acquire_ms, the payload
        // drops far below 100 ms and this test fails.
        $spy = $this->swapReadPdoWithSpy('always_ok');
        $connection = DB::connection();
        $acquisitions = 0;
        $connection->setReadPdo(function () use (&$acquisitions, $spy): PDO {
            $acquisitions++;
            if ($acquisitions === 1) {
                usleep(100_000);
            }

            return $spy;
        });

        // The overwrite only happens when the DATABASE queue is really
        // checked (the count probe runs) — force it for this request.
        config(['queue.default' => 'database']);

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        $this->assertCount(1, $timing->payloads, 'exactly one timing log');
        $this->assertSame('native', $timing->payloads[0]['mode']);
        $this->assertNotNull($timing->payloads[0]['select1_ms']);
        $this->assertGreaterThanOrEqual(100.0, $timing->payloads[0]['pdo_acquire_ms'], 'must keep the FIRST (delayed) acquisition value');
    }

    public function test_gate_on_emulated_timing_keeps_first_pdo_acquire_ms_of_select_1(): void
    {
        // Same overwrite protection in the emulated mode (review round 1510).
        $timing = $this->bindEmulatedRunner();

        // Same first-value protection in the emulated mode (review 1510).
        $spy = $this->swapReadPdoWithSpy('always_ok');
        $connection = DB::connection();
        $acquisitions = 0;
        $connection->setReadPdo(function () use (&$acquisitions, $spy): PDO {
            $acquisitions++;
            if ($acquisitions === 1) {
                usleep(100_000);
            }

            return $spy;
        });

        // The overwrite only happens when the DATABASE queue is really
        // checked (the count probe runs) — force it for this request.
        config(['queue.default' => 'database']);

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        $this->assertCount(1, $timing->payloads, 'exactly one timing log');
        $this->assertSame('emulated', $timing->payloads[0]['mode']);
        $this->assertGreaterThanOrEqual(100.0, $timing->payloads[0]['pdo_acquire_ms'], 'must keep the FIRST (delayed) acquisition value');
    }

    public function test_gate_on_timing_pdo_acquire_ms_stays_null_when_first_acquisition_fails(): void
    {
        // "PDO acquisition" means the FIRST attempt: when it fails (and the
        // framework reconnects), the value stays NULL — it must NOT be
        // filled with the retry's or the count probe's acquisition time.
        $timing = $this->bindEmulatedRunner();

        $connection = DB::connection();
        $realPdo = $connection->getPdo();
        $acquisitions = 0;
        $connection->setPdo(function () use (&$acquisitions, $realPdo): PDO {
            $acquisitions++;
            if ($acquisitions === 1) {
                throw new PDOException(
                    'SQLSTATE[08006] [7] could not connect to server: Connection refused Is the server running on host',
                );
            }

            return $realPdo;
        });
        $connection->setReadPdo(null);
        $connection->setReconnector(function ($conn): object {
            return $conn;
        });

        $response = $this->getJson('/api/health');
        $response->assertOk()
            ->assertJson(['status' => 'healthy']);

        $this->assertCount(1, $timing->payloads, 'exactly one timing log');
        $this->assertNull($timing->payloads[0]['pdo_acquire_ms'], 'first acquisition failed: must stay NULL');
        $this->assertNotNull($timing->payloads[0]['select1_ms']);
    }

    public function test_gate_on_native_timing_statement_ms_includes_statement_release(): void
    {
        // Native statements cost a destroy/round-trip when the PDOStatement
        // is released (bench seq 1176) — the statement clock must stop
        // AFTER the statement is released, not before (review round 1510).
        // The wrapper statement sleeps 20 ms on release, so a clock that
        // stops before release reports < 20 ms and fails.
        $timingOnly = new class extends HealthConstantSql
        {
            /** Decoded timing payloads captured through the write seam. */
            public array $payloads = [];

            public function gateFlag(string $key): bool
            {
                return $key === 'timing';
            }

            public function writeTimingLine(string $line): void
            {
                $this->payloads[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        };
        $this->app->instance(HealthConstantSql::class, $timingOnly);
        $timing = $timingOnly;

        $spy = $this->swapReadPdoWithSpy('destroy_delay_native');

        // Force the DATABASE queue so the count probe runs too — both
        // statements must release inside the statement clock.
        config(['queue.default' => 'database']);

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        $this->assertCount(1, $timing->payloads, 'exactly one timing log');
        $this->assertSame('native', $timing->payloads[0]['mode']);
        $this->assertGreaterThanOrEqual(20.0, $timing->payloads[0]['select1_ms'], 'statement clock must include the release cost');
        $this->assertSame(2, $spy->releasedStatements, 'both statements must be released once');
    }

    public function test_gate_on_timing_log_separates_pdo_acquire_from_statement_times(): void
    {
        $double = $this->bindEmulatedRunner();
        Log::spy();

        $this->getJson('/api/health')->assertOk();

        $this->assertCount(1, $double->payloads, 'exactly one timing line');
        $payload = $double->payloads[0];
        // The reviewed naming: PDO acquisition (includes connection
        // setup as it happens — never claimed as TLS-only) separated
        // from each measured statement, for BOTH modes.
        $this->assertSame('emulated', $payload['mode']);
        $this->assertArrayHasKey('pdo_acquire_ms', $payload);
        $this->assertArrayHasKey('select1_ms', $payload);
        $this->assertArrayHasKey('second_stmt_ms', $payload);
        $this->assertArrayHasKey('cache_ms', $payload);
        $this->assertArrayHasKey('app_total_ms', $payload);
        $this->assertNotNull($payload['pdo_acquire_ms']);
        $this->assertNotNull($payload['select1_ms']);
        Log::shouldNotHaveReceived('info');
    }

    public function test_gate_on_logger_failure_does_not_change_the_response(): void
    {
        // The sink itself failing (stderr unavailable) must not change the
        // response either — logTiming() swallows it.
        $this->bindEmulatedRunner(throwOnWrite: true);

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy'])
            ->assertJsonCount(2);
    }

    public function test_gate_on_db_failure_degrades_and_reports_null_not_zero_timing(): void
    {
        $double = $this->bindEmulatedRunner();
        Log::spy();

        // A non-lost statement failure: endpoint must degrade exactly like
        // the original path, and the timing log must carry NULL for the
        // statement that never completed (never 0).
        $spy = $this->swapReadPdoWithSpy('always_fail');

        $this->getJson('/api/health')
            ->assertStatus(503)
            ->assertJson(['status' => 'unhealthy']);

        $this->assertCount(1, $double->payloads, 'exactly one timing line');
        $payload = $double->payloads[0];
        $this->assertNull($payload['select1_ms']);
        $this->assertArrayHasKey('pdo_acquire_ms', $payload);
        Log::shouldNotHaveReceived('info');
        $this->assertSame(1, $spy->attempts, 'non-lost failures must not retry');
    }

    /**
     * Bind an in-process double whose ONLY differences from production are
     * the fail-closed gate decision and the timing-line sink — via the
     * gate and write seams the fixed runner exposes (cannot clash with
     * current signatures; HTTP callers can never cause this binding).
     */
    private function bindEmulatedRunner(bool $throwOnWrite = false): object
    {
        $double = new class($throwOnWrite) extends HealthConstantSql
        {
            /** Decoded timing payloads captured through the write seam. */
            public array $payloads = [];

            public function __construct(private readonly bool $throwOnWrite = false) {}

            public function gateFlag(string $key): bool
            {
                return true;
            }

            public function writeTimingLine(string $line): void
            {
                if ($this->throwOnWrite) {
                    throw new \RuntimeException('stderr write failed');
                }

                $this->payloads[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        };

        $this->app->instance(HealthConstantSql::class, $double);

        return $double;
    }

    /**
     * Swap the default connection's READ PDO with a recording spy that
     * delegates to the real one and can simulate a lost connection.
     */
    private function swapReadPdoWithSpy(string $mode): object
    {
        $connection = DB::connection();
        $real = $connection->getReadPdo();

        $spy = new class($real, $mode) extends PDO
        {
            public array $prepared = [];

            public array $setAttributeCalls = [];

            public array $siblingPrepared = [];

            public int $attempts = 0;

            public int $releasedStatements = 0;

            public ?object $sibling = null;

            public function __construct(private readonly PDO $real, private readonly string $mode) {}

            public function prepare($query, $options = []): \PDOStatement|false
            {
                $this->attempts++;
                $record = [$query, $options, ['thrown' => null]];
                $this->prepared[] = $record;

                // Review round 1510: native statements cost a destroy on
                // release — wrap the real statement so the release is slow
                // and observable in the statement clock.
                if ($this->mode === 'destroy_delay_native' && ! isset($options[PDO::ATTR_EMULATE_PREPARES])) {
                    $realStatement = $this->real->prepare($query, $options);

                    if ($realStatement instanceof \PDOStatement) {
                        return new class($realStatement, $this) extends \PDOStatement
                        {
                            public function __construct(private readonly \PDOStatement $real, private readonly object $owner) {}

                            public function execute(?array $params = null): bool
                            {
                                return $this->real->execute($params);
                            }

                            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                            {
                                return $this->real->fetchAll($mode, ...$args);
                            }

                            public function fetchColumn(int $column = 0): mixed
                            {
                                return $this->real->fetchColumn($column);
                            }

                            public function __destruct()
                            {
                                usleep(20_000); // 20 ms release cost
                                $this->owner->releasedStatements++;
                            }
                        };
                    }
                }

                if ($this->mode === 'lost_first' && $this->attempts === 1) {
                    $this->prepared[count($this->prepared) - 1][2]['thrown'] = 'lost';

                    throw new PDOException('SQLSTATE[08003] server has gone away', 8003);
                }

                // QA finding B2: Laravel retries this message via its text-
                // based DetectsLostConnections — the SQLSTATE-only check did not.
                if ($this->mode === 'ssl_eof' && $this->attempts === 1) {
                    $this->prepared[count($this->prepared) - 1][2]['thrown'] = 'ssl_eof';

                    throw new PDOException('SQLSTATE[HY000]: General error: 7 SSL SYSCALL error: EOF detected');
                }

                if ($this->mode === 'always_fail') {
                    throw new PDOException('SQLSTATE[42601] probe failure', 42601);
                }

                return $this->real->prepare($query, $options);
            }

            public function setAttribute($attribute, $value): bool
            {
                $this->setAttributeCalls[] = [$attribute, $value];

                return true; // deliberately NOT applied to the connection-wide default
            }

            public function getAttribute($attribute): mixed
            {
                return $this->real->getAttribute($attribute);
            }

            /**
             * A spy bound to the PDO created by the reconnector, so the
             * retried statement stays observable.
             */
            public function freshSibling(PDO $real): object
            {
                $sibling = new class($real, 'always_ok') extends PDO
                {
                    public array $prepared = [];

                    public function __construct(private readonly PDO $real) {}

                    public function prepare($query, $options = []): \PDOStatement|false
                    {
                        $this->prepared[] = [$query, $options];

                        return $this->real->prepare($query, $options);
                    }

                    public function setAttribute($attribute, $value): bool
                    {
                        return true;
                    }

                    public function getAttribute($attribute): mixed
                    {
                        return $this->real->getAttribute($attribute);
                    }
                };
                $this->sibling = $sibling;
                $this->siblingPrepared = &$sibling->prepared;

                return $sibling;
            }
        };

        $connection->setReadPdo($spy);

        return $spy;
    }
}
