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
 * Opt-in and fail-closed:
 * - The switch is `database.connections.pgsql.persistent`, set from
 *   DB_PERSISTENT in config/database.php. Default is false everywhere
 *   (Railway, production, CLI, tests) — a missing or mistyped value can
 *   never enable it.
 * - configure(true) (any CLI process: queue workers, scheduler, artisan)
 *   ALWAYS returns false: workers already keep their PDO handle for their
 *   whole lifetime, and a persistent handle would survive queue restarts.
 * - config:cache safety: the flag is read from the (cached) config here,
 *   never from PHP_SAPI or env at runtime, so a CLI-time config:cache does
 *   not bake the wrong value in for HTTP.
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
     * Inject PDO::ATTR_PERSISTENT into the pgsql connection options for
     * HTTP (PHP-FPM) requests when the config flag is on. Returns whether
     * the persistent option was injected.
     */
    public static function configure(bool $runningInConsole): bool
    {
        if ($runningInConsole) {
            return false;
        }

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
     * Roll back a pgsql transaction a previous request may have left open
     * on the reused connection. Safe to call from anywhere, any number of
     * times: it never resolves the database manager and only inspects
     * ALREADY-established connections (getConnections() never connects).
     */
    public static function cleanupOpenTransaction(): void
    {
        if (! app()->bound('db') || ! app()->resolved('db')) {
            return;
        }

        $connection = DB::getConnections()['pgsql'] ?? null;
        if ($connection === null) {
            return;
        }

        try {
            $pdo = $connection->getRawPdo();
        } catch (Throwable) {
            return; // connection already gone — the server rolls back on disconnect
        }

        if (! $pdo instanceof PDO || ! $pdo->inTransaction()) {
            return;
        }

        try {
            $pdo->rollBack();
            Log::warning('Rolled back an open pgsql transaction left behind by an earlier request (persistent connection cleanup)');
        } catch (Throwable $e) {
            // Never let cleanup break shutdown: class + message only, no
            // SQL or values (no customer data, no secrets).
            Log::warning('Persistent-connection transaction cleanup failed', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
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
