<?php

namespace Tests\Unit\Support;

use App\Support\HealthConstantSql;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HealthConstantSqlTest extends TestCase
{
    use RefreshDatabase;

    public function test_should_enable_requires_all_runtime_signals_together(): void
    {
        // The single enabling combination: a real HTTP PHP-FPM request inside
        // the Cloudflare container (marker forwarded by src/index.ts), on
        // staging, with a pgsql default connection and a strict-boolean flag.
        $this->assertTrue(HealthConstantSql::shouldEnable(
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
        mixed $flag,
    ): void {
        $this->assertFalse(HealthConstantSql::shouldEnable(
            $runningInConsole, $sapi, $containerMarker, $appEnv, $defaultConnection, $flag,
        ));
    }

    public function test_public_api_takes_no_free_form_sql_or_connection_parameters(): void
    {
        // Review finding: the public API must not accept free-form SQL or a
        // connection override — the two constant statements belong to the
        // runner alone.
        $this->assertSame(0, (new \ReflectionMethod(HealthConstantSql::class, 'selectScalar'))->getNumberOfParameters());
        $this->assertSame(0, (new \ReflectionMethod(HealthConstantSql::class, 'countJobs'))->getNumberOfParameters());
    }

    public function test_testing_process_reads_both_gates_off(): void
    {
        // This phpunit process is a CLI SAPI under APP_ENV=testing with a
        // sqlite default connection: both experiment gates must read OFF
        // from the REAL runtime signals, with no flag configured.
        $runner = new HealthConstantSql;

        $this->assertFalse($runner->emulated());
        $this->assertFalse($runner->timingEnabled());
    }

    public function test_select_scalar_uses_plain_db_select_when_gate_is_closed(): void
    {
        // Gate closed (this CLI process): identical result shape to the
        // original Laravel path the controller used before the experiment.
        $runner = new HealthConstantSql;

        $this->assertEquals(DB::select('SELECT 1'), $runner->selectScalar());
    }

    public function test_count_jobs_matches_query_builder_when_gate_is_closed(): void
    {
        $this->seedJobs(3);

        $runner = new HealthConstantSql;

        $this->assertSame(3, $runner->countJobs());
        $this->assertSame((int) DB::table('jobs')->count(), $runner->countJobs());
    }

    public function test_timing_payload_uses_constant_labels_and_numbers_only(): void
    {
        $checks = [
            'database' => ['status' => 'up', 'latency_ms' => 1.23],
            'cache' => ['status' => 'up', 'latency_ms' => 0.45],
            'queue' => ['status' => 'up', 'pending_jobs' => 2],
        ];

        $runner = new HealthConstantSql;
        $payload = $runner->timingPayload($checks, 0.5);

        $this->assertSame(
            ['mode', 'pdo_acquire_ms', 'select1_ms', 'second_stmt_ms', 'cache_ms', 'app_total_ms'],
            array_keys($payload),
        );
        // Nothing measured on this fresh instance (timing gate closed): the
        // statement stages must read NULL, never 0.
        $this->assertNull($payload['pdo_acquire_ms']);
        $this->assertNull($payload['select1_ms']);
        $this->assertNull($payload['second_stmt_ms']);
        $this->assertSame(0.45, $payload['cache_ms']);
        $this->assertSame(500.0, $payload['app_total_ms']);
        $this->assertSame('native', $payload['mode']);
    }

    public function test_log_timing_stays_silent_when_gate_is_closed(): void
    {
        Log::spy();

        (new HealthConstantSql)->logTiming([], 0.01);

        Log::shouldNotHaveReceived('info');
    }

    /**
     * Insert test queue rows on the sqlite test connection.
     */
    private function seedJobs(int $count): void
    {
        if ($count === 0) {
            return;
        }

        $job = [
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ];

        DB::table('jobs')->insert(array_fill(0, $count, $job));
    }
}
