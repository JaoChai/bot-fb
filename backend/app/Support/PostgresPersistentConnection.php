<?php

namespace App\Support;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

/**
 * Round-4 experiment (Cloudflare staging only): reuse one PostgreSQL
 * TCP+TLS connection across HTTP requests via PDO::ATTR_PERSISTENT.
 *
 * Fail-closed five-signal gate (round 4b, PM review): the experiment —
 * the injected PDO option AND the terminating/shutdown cleanup hooks —
 * turns on ONLY when ALL of these hold at once:
 *  - real HTTP PHP-FPM request       (PHP_SAPI === 'fpm-fcgi')
 *  - inside the Cloudflare container (CLOUDFLARE_CONTAINER === 'true',
 *    the marker src/index.ts forwards into the container env)
 *  - staging                         (config('app.env') === 'staging')
 *  - pgsql default connection        (config('database.default') === 'pgsql')
 *  - strict-boolean flag             (config('database.connections.pgsql.persistent') === true)
 *
 * Any missing or wrong value — production or Railway (even with the flag
 * set), a Railway-like staging without the marker, local, CLI, non-FPM,
 * non-pgsql, a string/int flag — keeps everything OFF, hooks included.
 *
 * config:cache safety: the flag/app.env/default connection are read from
 * the (cached) config baked at container boot; PHP_SAPI and the container
 * marker are read LIVE at runtime, so a CLI-time config:cache can never
 * bake the wrong SAPI or marker into HTTP decisions.
 *
 * Because a reused connection can outlive a request that died mid-
 * transaction (uncaught exception, abrupt exit), the cleanup hooks roll
 * back any open pgsql transaction when the request terminates — so the
 * next request never inherits an aborted transaction (25P02) or
 * uncommitted rows. The hooks stay passive on request paths that never
 * touched the DB (e.g. /up): they only look at ALREADY-open connections.
 */
class PostgresPersistentConnection
{
    private static bool $cleanupHooksRegistered = false;

    /**
     * The fail-closed decision core. Pure (no config/env reads) so the
     * full truth table is unit-testable; configure() feeds it the real
     * runtime facts.
     */
    public static function shouldEnable(
        bool $runningInConsole,
        string $sapi,
        ?string $containerMarker,
        ?string $appEnv,
        ?string $defaultConnection,
        mixed $persistentFlag,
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

        if ($persistentFlag !== true) {
            return false; // strict boolean; missing/mistyped = off
        }

        return true;
    }

    /**
     * Evaluate the five signals against THIS process and inject
     * PDO::ATTR_PERSISTENT into the pgsql connection options when the
     * experiment is on. Returns whether the option was injected.
     */
    public static function configure(bool $runningInConsole): bool
    {
        if (! self::shouldEnable(
            $runningInConsole,
            PHP_SAPI,
            self::containerMarker(),
            config('app.env'),
            config('database.default'),
            config('database.connections.pgsql.persistent'),
        )) {
            return false;
        }

        return self::injectPersistentOption();
    }

    /**
     * Inject PDO::ATTR_PERSISTENT (guarded again by the strict-boolean
     * flag). Exposed separately so the write-back behavior (integer-key
     * preservation) stays unit-testable without an FPM process.
     */
    public static function injectPersistentOption(): bool
    {
        if (config('database.connections.pgsql.persistent', false) !== true) {
            return false;
        }

        // Write the option back with an integer key. Deliberately NOT
        // array_merge(): merging would renumber the integer keys and
        // silently drop PDO::ATTR_EMULATE_PREPARES.
        $options = (array) config('database.connections.pgsql.options', []);
        $options[PDO::ATTR_PERSISTENT] = true;
        config(['database.connections.pgsql.options' => $options]);

        return true;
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

    /**
     * Whether the cleanup hooks are installed in this process: they may
     * only be registered where configure() returned true (see
     * AppServiceProvider::register). Test/wiring observability — no
     * secrets, safe to probe from fixtures.
     */
    public static function cleanupHooksRegistered(): bool
    {
        return self::$cleanupHooksRegistered;
    }

    /**
     * Roll back a pgsql transaction a previous request may have left open
     * on the reused connection. Safe to call from anywhere, any number of
     * times: it never resolves the database manager and only inspects
     * ALREADY-established connections (getConnections() never connects).
     *
     * Also the last line of defense during terminating()/shutdown: NOTHING
     * in here may throw (connection reads, driver state checks, the
     * rollback itself, even the logger) and NOTHING raw may reach the log
     * (driver messages can embed SQL fragments and values) — logging goes
     * through logSafe(): constant messages + exception CLASS only, and a
     * failed rollback is reported as a failure, never as success.
     */
    public static function cleanupOpenTransaction(): void
    {
        if (! app()->bound('db') || ! app()->resolved('db')) {
            return;
        }

        try {
            $connection = DB::getConnections()['pgsql'] ?? null;
        } catch (Throwable) {
            return; // manager lookup failed inside shutdown — swallow
        }

        if ($connection === null) {
            return;
        }

        try {
            $pdo = $connection->getRawPdo();
        } catch (Throwable) {
            return; // connection already gone — the server rolls back on disconnect
        }

        if (! $pdo instanceof PDO) {
            return;
        }

        try {
            $transactionOpen = $pdo->inTransaction();
        } catch (Throwable) {
            return; // driver state unreadable (e.g. dead connection) — no rollback attempt, server rolls back on disconnect
        }

        if (! $transactionOpen) {
            return;
        }

        try {
            $pdo->rollBack();
        } catch (Throwable $e) {
            // A failed rollback must never read as success, and the driver
            // message (which can embed SQL values) must never reach the log:
            // constant message + exception CLASS only.
            self::logSafe('Persistent-connection transaction cleanup FAILED to roll back an open transaction', $e::class);

            return;
        }

        self::logSafe('Rolled back an open pgsql transaction left behind by an earlier request (persistent connection cleanup)');
    }

    /**
     * Cleanup logging that must NEVER throw and NEVER carry raw exception
     * messages, traces, SQL or values: constant message, optional exception
     * class. A failing logger is swallowed — observability here is
     * best-effort and must not break terminating()/shutdown.
     */
    private static function logSafe(string $message, ?string $exceptionClass = null): void
    {
        try {
            Log::warning($message, $exceptionClass === null ? [] : ['exception_class' => $exceptionClass]);
        } catch (Throwable) {
            // swallow: logging is best-effort inside cleanup
        }
    }

    /**
     * Register the cleanup once per process: on graceful terminate AND on
     * register_shutdown_function, which still runs after fatal errors and
     * abrupt exit() calls that skip terminating().
     */
    public static function registerCleanupHooks(Application $app): void
    {
        if (self::$cleanupHooksRegistered) {
            return;
        }
        self::$cleanupHooksRegistered = true;

        $app->terminating(function (): void {
            self::cleanupOpenTransaction();
        });

        if (! $app->runningUnitTests()) {
            register_shutdown_function(function (): void {
                self::cleanupOpenTransaction();
            });
        }
    }
}
