<?php

namespace Tests\Unit\Support;

use App\Support\HealthConstantSql;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The timing log's SINK: when HEALTH_TIMING is enabled, logTiming() must
 * emit exactly ONE compact JSON line straight to the container's stderr
 * (php://stderr) through the writeTimingLine() seam — never through the
 * Laravel Log facade.
 *
 * Why: the Cloudflare container forwards ONLY stdout/stderr to Container
 * Logs (php-fpm catch_workers_output=yes -> supervisord stderr -> container
 * logs). On staging LOG_CHANNEL is deliberately unset, so the framework's
 * default channel resolves to stack -> single -> the in-container
 * storage/logs/laravel.log file, which the outside can never read
 * (staging round 1625 saw 0 timing samples because of exactly this).
 * The line carries ONLY the fixed labels (mode + the five timing fields,
 * numbers or null) — no shared context, request data, SQL or anything else.
 *
 * The gate stays exactly as reviewed: same fail-closed shouldEnable()
 * decision, own flag, off by default everywhere.
 */
class HealthConstantTimingStderrTest extends TestCase
{
    public function test_gate_on_log_timing_emits_exactly_one_fixed_label_line(): void
    {
        Log::spy();
        $runner = $this->makeRunner(timing: true, emulated: false);

        // A rich checks array proves nothing but the cache latency is picked
        // up: database/queue details must never reach the line.
        $checks = [
            'database' => ['status' => 'up', 'latency_ms' => 9.99],
            'cache' => ['status' => 'up', 'latency_ms' => 0.45],
            'queue' => ['status' => 'up', 'pending_jobs' => 1000, 'recent_failures' => 0],
        ];

        $runner->logTiming($checks, 0.5);

        $this->assertCount(1, $runner->lines, 'exactly one stderr line per request');

        $decoded = json_decode($runner->lines[0], true);

        $this->assertIsArray($decoded);
        $this->assertSame(
            ['mode', 'pdo_acquire_ms', 'select1_ms', 'second_stmt_ms', 'cache_ms', 'app_total_ms'],
            array_keys($decoded),
            'fixed labels only: mode + the five timing fields',
        );
        $this->assertSame('native', $decoded['mode']);
        $this->assertNull($decoded['pdo_acquire_ms']);
        $this->assertNull($decoded['select1_ms']);
        $this->assertNull($decoded['second_stmt_ms']);
        $this->assertSame(0.45, $decoded['cache_ms']);
        // JSON round-trip may encode a whole float as an int; the wire
        // contract is a NUMBER, not a specific int/float type.
        $this->assertSame(500.0, (float) $decoded['app_total_ms']);

        // The framework log channel must stay untouched by logTiming().
        Log::shouldNotHaveReceived('info');
    }

    public function test_gate_on_log_timing_mode_label_follows_the_emulated_flag(): void
    {
        Log::spy();
        $runner = $this->makeRunner(timing: true, emulated: true);

        $runner->logTiming(['cache' => ['latency_ms' => null]], 0.25);

        $this->assertCount(1, $runner->lines);
        $decoded = json_decode($runner->lines[0], true);
        $this->assertSame('emulated', $decoded['mode']);
        $this->assertNull($decoded['cache_ms'], 'missing cache latency stays null, never 0');
        Log::shouldNotHaveReceived('info');
    }

    public function test_gate_on_log_timing_swallows_a_failing_stderr_write(): void
    {
        $runner = $this->makeRunner(timing: true, emulated: false, throwOnWrite: true);

        // A broken sink must never change health behavior — the call simply
        // returns and the endpoint keeps its original response.
        $runner->logTiming([], 0.01);

        $this->assertTrue(true, 'no exception escaped logTiming');
    }

    public function test_gate_closed_log_timing_writes_no_line_and_no_log(): void
    {
        Log::spy();
        $runner = $this->makeRunner(timing: false, emulated: false);

        $runner->logTiming(['cache' => ['latency_ms' => 1.0]], 0.01);

        $this->assertSame([], $runner->lines, 'gate closed: nothing on stderr');
        Log::shouldNotHaveReceived('info');
    }

    public function test_write_timing_line_targets_the_real_php_stderr(): void
    {
        // Destination proof OUT of process: spawn a plain PHP subprocess and
        // call the seam for real. Its stderr (fd 2) must receive exactly the
        // given line — this is the same stream the FPM
        // catch_workers_output + supervisord chain forwards out of the
        // Cloudflare container. In-process captures above can't prove this.
        $backend = str_replace('\\', '/', dirname(__DIR__, 3));
        $script = "<?php\n"
            ."require '{$backend}/vendor/autoload.php';\n"
            ."use App\\Support\\HealthConstantSql;\n"
            ."\$method = new ReflectionMethod(HealthConstantSql::class, 'writeTimingLine');\n"
            ."\$method->setAccessible(true);\n"
            ."\$method->invoke(new HealthConstantSql, '{\"probe\":1}');\n";

        $pipes = [];
        $process = proc_open([PHP_BINARY], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process, 'subprocess must start');

        fwrite($pipes[0], $script);
        fclose($pipes[0]);

        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $this->assertSame(0, $exit, 'subprocess must exit cleanly');
        $this->assertSame('', $stdout, 'nothing on stdout');
        $this->assertSame(
            '{"probe":1}'.PHP_EOL,
            $stderr,
            'the seam writes exactly one line to php://stderr (fd 2)',
        );
    }

    /**
     * The gate test double: overrides ONLY the gate decision and the write
     * seam (in-process, same shape as the reviewed doubles) — nothing an
     * HTTP caller could ever reach.
     */
    private function makeRunner(bool $timing, bool $emulated, bool $throwOnWrite = false): object
    {
        return new class($timing, $emulated, $throwOnWrite) extends HealthConstantSql
        {
            /** @var array<int, string> lines the seam was asked to write */
            public array $lines = [];

            public function __construct(
                private readonly bool $timingOn,
                private readonly bool $emulatedOn,
                private readonly bool $throwOnWrite,
            ) {}

            public function gateFlag(string $key): bool
            {
                return $key === 'timing' ? $this->timingOn : $this->emulatedOn;
            }

            public function writeTimingLine(string $line): void
            {
                if ($this->throwOnWrite) {
                    throw new \RuntimeException('stderr write failed');
                }

                $this->lines[] = $line;
            }
        };
    }
}
