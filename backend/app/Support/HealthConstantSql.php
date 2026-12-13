<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * Round-5 experiment (Cloudflare staging only): per-statement prepared-
 * statement emulation for the two CONSTANT probes of the PUBLIC
 * GET /api/health path — SELECT 1 (checkDatabase) and the total jobs
 * count (checkQueue, database queue) — plus an experiment-only timing log.
 *
 * Why: PostgreSQL's native prepare/execute protocol costs extra network
 * round trips per statement (prepare/execute/destroy — measured in the
 * Docker bench, seq 1176). A constant statement has no parameters, so
 * PDO's per-statement EMULATE_PREPARES option prepares it client-side
 * and sends it once. PDO only supports the option PER prepare() call:
 * the connection-wide default is NEVER read or written here, so every
 * other query on the connection stays native.
 *
 * Scope: ONLY the public health path routes through this runner. The
 * authenticated /api/health/detailed checks and everything else keep
 * their original query paths untouched (review fix — the runner must
 * never apply to detailed or any other route).
 *
 * Fail-closed gate (same shape as PostgresPersistentConnection): the
 * emulation AND the timing log turn on ONLY when ALL of these hold at
 * once — real HTTP PHP-FPM request (PHP_SAPI), inside the Cloudflare
 * container (CLOUDFLARE_CONTAINER === 'true' marker), staging
 * (config('app.env')), pgsql default connection, and a strict-boolean
 * flag (config('database.connections.pgsql.health_emulated_constants')
 * / 'health_timing'). Any missing or wrong value keeps the plain Laravel
 * paths. Flags default OFF in config/database.php; production, Railway,
 * local and CLI processes can never enable them by accident.
 *
 * Semantics preserved: the same SQL texts (SELECT 1; the jobs count built
 * by Laravel's grammar via wrapTable — prefix included — same shape as
 * the query builder's), the same READ side (getReadPdo, matching
 * Connection::select), failures wrapped into the framework QueryException
 * exactly like Connection::runQueryCallback, and lost connections retried
 * ONCE through the framework's OWN text-based lost-connection detector
 * (DetectsLostConnections / LostConnectionDetector — not a hand-rolled
 * SQLSTATE list) exactly like Connection::tryAgainIfCausedByLostConnection,
 * including its no-retry-inside-a-transaction guard — so the retry counts,
 * exception types, circuit breaker, >1000 backlog threshold and the
 * 200/503 contract stay identical to HEAD. The statement runs at most
 * twice: original + one lost-connection retry.
 *
 * Scope (QA rework B1): when BOTH flags are off, the controller calls
 * DB::select / DB::table('jobs')->count() directly — the runner is never
 * reached, so the connection failure path is byte-for-byte HEAD's. The
 * runner only runs when the gate is on; its FIRST attempt includes the
 * PDO acquisition INSIDE the retry flow (never acquired outside it, and
 * never more than two attempts in total).
 *
 * The timing log (HEALTH_TIMING) exists only to compare before/after on
 * staging: constant labels + numbers, never in any HTTP response, written
 * as one line to the container's stderr, and a failing write is swallowed
 * so it cannot change health behavior.
 * pdo_acquire_ms is the time to obtain the READ PDO on the first touch
 * of the request — the connection setup (TCP, TLS, auth) happens inside
 * that touch and is NOT separable from it; it is never claimed as
 * TLS-only. Statements that fail or are skipped are logged as NULL,
 * never as 0. Not final: the test double subclasses it to override ONLY
 * the gate seam (in-process) — no request-facing bypass exists.
 */
class HealthConstantSql
{
    use DetectsLostConnections;

    /** Experiment timing of the current request (NULL = not measured). */
    private ?float $pdoAcquireMs = null;

    private ?float $selectProbeMs = null;

    private ?float $countProbeMs = null;

    /**
     * The fail-closed decision core. Pure (no config/env reads) so the
     * full truth table is unit-testable; gateFlag() feeds it the real
     * runtime facts.
     */
    public static function shouldEnable(
        bool $runningInConsole,
        string $sapi,
        ?string $containerMarker,
        ?string $appEnv,
        ?string $defaultConnection,
        mixed $flag,
    ): bool {
        if ($runningInConsole) {
            return false; // queue workers, scheduler, artisan
        }

        if ($sapi !== 'fpm-fcgi') {
            return false; // real HTTP PHP-FPM requests only
        }

        if ($containerMarker !== 'true') {
            return false; // Cloudflare container only (src/index.ts marker)
        }

        if ($appEnv !== 'staging') {
            return false; // staging only; production/Railway never
        }

        if ($defaultConnection !== 'pgsql') {
            return false;
        }

        if ($flag !== true) {
            return false; // strict boolean; missing/mistyped = off
        }

        return true;
    }

    /**
     * The single gate seam, fed by the real runtime signals. Tests may
     * override THIS method alone (in-process binding only — an HTTP caller
     * can never reach it) to prove the gate-on behaviour through the real
     * controller; no request-facing bypass exists.
     */
    protected function gateFlag(string $key): bool
    {
        $configKey = $key === 'timing' ? 'health_timing' : 'health_emulated_constants';

        return self::shouldEnable(
            app()->runningInConsole(),
            PHP_SAPI,
            self::containerMarker(),
            config('app.env'),
            config('database.default'),
            config('database.connections.pgsql.'.$configKey),
        );
    }

    /**
     * Whether the two constant health probes may use per-statement
     * emulation in THIS process.
     */
    public function emulated(): bool
    {
        return $this->gateFlag('emulated');
    }

    /**
     * Whether the experiment timing log may fire in THIS process — same
     * gate, its own flag, so before/after timing works with emulation
     * still off (native baseline on staging).
     */
    public function timingEnabled(): bool
    {
        return $this->gateFlag('timing');
    }

    /**
     * Whether THIS request's public health path routes through the runner
     * at all (emulation on, or timing on). When false the controller must
     * run the plain HEAD paths — DB::select / the query-builder count —
     * without asking for the read PDO first, so connection failures keep
     * HEAD's exact retry semantics (QA rework B1).
     */
    public function handlesRequest(): bool
    {
        return $this->emulated() || $this->timingEnabled();
    }

    /**
     * Run the constant SELECT 1 probe on the public health path: per-
     * statement emulation when the experiment is on, native prepare when
     * only timing is on. When timing is enabled, records PDO acquisition
     * (first touch — includes connection setup, not separable from TLS)
     * and the statement time separately, inside the retry flow.
     */
    public function selectScalar(): array
    {
        $this->pdoAcquireMs = null;
        $this->selectProbeMs = null;

        /** @var array<int, object> $rows */
        $rows = $this->runConstantProbe(
            sql: 'SELECT 1',
            emulated: $this->emulated(),
            timed: $this->timingEnabled(),
            fetchRows: true,
            measureAcquire: true,
        );

        return $rows;
    }

    /**
     * Run the total jobs count on the default connection's public health
     * path: per-statement emulation when the experiment is on, native
     * prepare when only timing is on. The SQL text comes from Laravel's
     * own grammar (wrapTable — so the configured prefix is preserved) so
     * the statement the server sees stays identical to the query
     * builder's.
     */
    public function countJobs(): int
    {
        $this->countProbeMs = null;
        $sql = sprintf(
            'select count(*) as %s from %s',
            DB::connection()->getQueryGrammar()->wrap('aggregate'),
            DB::connection()->getQueryGrammar()->wrapTable('jobs'),
        );

        return (int) $this->runConstantProbe(
            sql: $sql,
            emulated: $this->emulated(),
            timed: $this->timingEnabled(),
            fetchRows: false,
            measureAcquire: false,
        );
    }

    /**
     * The experiment timing payload: constant labels + numbers only —
     * no SQL text, no host/credential values, never customer data.
     * pdo_acquire_ms = obtaining the READ PDO on the first touch of the
     * request (connection setup happens inside it — TLS is NOT separable
     * app-side). NULL = that stage failed or was skipped, never 0.
     */
    public function timingPayload(array $checks, float $elapsedSeconds): array
    {
        return [
            'mode' => $this->emulated() ? 'emulated' : 'native',
            'pdo_acquire_ms' => $this->pdoAcquireMs,
            'select1_ms' => $this->selectProbeMs,
            'second_stmt_ms' => $this->countProbeMs,
            'cache_ms' => $checks['cache']['latency_ms'] ?? null,
            'app_total_ms' => round($elapsedSeconds * 1000, 2),
        ];
    }

    /**
     * Emit the experiment timing log once per public health request when
     * HEALTH_TIMING is enabled by the fail-closed gate. Best-effort: a
     * failing write is swallowed — this must never change health
     * behavior, status codes or responses.
     */
    public function logTiming(array $checks, float $elapsedSeconds): void
    {
        if (! $this->timingEnabled()) {
            return;
        }

        try {
            $this->writeTimingLine((string) json_encode($this->timingPayload($checks, $elapsedSeconds)));
        } catch (Throwable) {
            // swallow: experiment-only observability, never health-affecting
        }
    }

    /**
     * The experiment-only sink: ONE compact JSON line straight to the
     * container's stderr (php://stderr). The Cloudflare container forwards
     * ONLY stdout/stderr out (php-fpm catch_workers_output=yes ->
     * supervisord stderr -> Container Logs), while the framework Log
     * facade's default channel — with LOG_CHANNEL unset on staging —
     * resolves to stack -> single and writes into the in-container
     * storage/logs/laravel.log, which the outside can never read
     * (staging round 1625: 0 timing samples). Deliberately NOT a Log
     * call and no env change: LOG_CHANNEL/LOG_STACK/LOG_LEVEL and every
     * other channel stay untouched system-wide. Test seam: tests may
     * override THIS method alone (in-process) to capture the line.
     */
    protected function writeTimingLine(string $line): void
    {
        @file_put_contents('php://stderr', $line.PHP_EOL);
    }

    /**
     * Execute ONE constant statement with the connection's READ PDO and
     * mirror Connection::run()'s retry flow exactly (QA rework B1+B2):
     *
     *  - reconnectIfMissingConnection() runs FIRST, outside the retry
     *    try — identical to run(); a failing reconnector surfaces raw,
     *    exactly like HEAD;
     *  - one attempt = acquire the READ PDO + prepare + execute; PDO
     *    acquisition therefore happens INSIDE the retry flow (never a
     *    separate pre-acquisition, never a third attempt);
     *  - no retry inside a transaction (handleQueryException's guard);
     *  - lost connections are detected with the framework's OWN text-
     *    based detector (DetectsLostConnections — includes "SSL SYSCALL
     *    error: EOF detected", "Connection refused", "server has gone
     *    away" …), reconnected once, and retried once; a second failure
     *    is wrapped into the framework QueryException;
     *  - non-lost failures are wrapped immediately, no retry.
     */
    private function runConstantProbe(string $sql, bool $emulated, bool $timed, bool $fetchRows, bool $measureAcquire): mixed
    {
        $connection = DB::connection();
        $options = $emulated ? [PDO::ATTR_EMULATE_PREPARES => true] : [];

        $attempt = function (bool $firstAttempt) use ($connection, $sql, $options, $timed, $fetchRows, $measureAcquire): mixed {
            if ($timed && $measureAcquire && $firstAttempt) {
                // Review 1510: pdo_acquire_ms is ONLY the FIRST read-PDO
                // acquisition of SELECT 1 (the real request-first touch).
                // The count probe and any retry never overwrite it, and if
                // the first acquisition itself fails the value stays NULL.
                $acquireStart = microtime(true);
                $pdo = $connection->getReadPdo();
                $this->pdoAcquireMs = round((microtime(true) - $acquireStart) * 1000, 2);
            } else {
                $pdo = $connection->getReadPdo();
            }

            $statementStart = microtime(true);
            $statement = $pdo->prepare($sql, $options);
            $statement->execute();

            if ($fetchRows) {
                $result = $statement->fetchAll(PDO::FETCH_OBJ);
            } else {
                $result = (int) $statement->fetchColumn();
            }

            // Release the statement BEFORE stopping the clock: native
            // statements cost a destroy/round-trip on release (bench seq
            // 1176) and that cost belongs to the statement time.
            $statement = null;
            unset($statement);

            if ($timed) {
                $ms = round((microtime(true) - $statementStart) * 1000, 2);
                if ($fetchRows) {
                    $this->selectProbeMs = $ms;
                } else {
                    $this->countProbeMs = $ms;
                }
            }

            return $result;
        };

        // Mirrors Connection::run(): the first reconnection happens
        // outside the retry try — a failing reconnector surfaces raw.
        $connection->reconnectIfMissingConnection();

        try {
            return $attempt(true);
        } catch (\Exception $e) {
            // Mirrors Connection::handleQueryException (never retry inside
            // a transaction) and Connection::tryAgainIfCausedByLostConnection
            // (the framework's own detector, one reconnect, one retry):
            // everything that must NOT retry falls straight into the same
            // framework QueryException wrap below.
            if ($connection->transactionLevel() >= 1 || ! $this->causedByLostConnection($e)) {
                throw $this->wrapQueryException($connection, $sql, $e);
            }

            $connection->reconnect();

            try {
                return $attempt(false);
            } catch (\Exception $retried) {
                throw $this->wrapQueryException($connection, $sql, $retried);
            }
        }
    }

    /**
     * Wrap a driver failure into the framework QueryException with the
     * constant SQL text, mirroring Connection::runQueryCallback (no
     * bindings: constant statements).
     */
    private static function wrapQueryException(Connection $connection, string $sql, \Exception $e): QueryException
    {
        return new QueryException($connection->getNameWithReadWriteType(), $sql, [], $e);
    }

    /**
     * The marker src/index.ts (containerEnv) forwards into the container
     * process env; read live so config:cache cannot bake it in.
     */
    private static function containerMarker(): ?string
    {
        $value = getenv('CLOUDFLARE_CONTAINER');

        return $value === false || $value === '' ? null : $value;
    }
}
