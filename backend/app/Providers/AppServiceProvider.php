<?php

namespace App\Providers;

use App\Database\PostgresConnection;
use App\Models\Bot;
use App\Models\Document;
use App\Models\KnowledgeBase;
use App\Models\Order;
use App\Models\QuickReply;
use App\Observers\OrderObserver;
use App\Policies\BotPolicy;
use App\Policies\DocumentPolicy;
use App\Policies\KnowledgeBasePolicy;
use App\Policies\QuickReplyPolicy;
use App\Services\FlowCacheService;
use App\Services\HybridSearchService;
use App\Services\IntentAnalysisService;
use App\Services\JinaRerankerService;
use App\Services\KeywordSearchService;
use App\Services\ModelCapabilityService;
use App\Services\OpenRouterService;
use App\Services\RAGService;
use App\Services\RedisFallbackSwitch;
use App\Services\RedisHealthGate;
use App\Services\SemanticCacheService;
use App\Services\SemanticSearchService;
use App\Services\StockInjectionService;
use App\Services\StreamInitRetryPredisConnector;
use App\Support\PostgresPersistentConnection;
use App\Support\WorkerControlQueueManager;
use Illuminate\Cache\Events\CacheFailedOver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Queue\Console\RestartCommand;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\TimeoutException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Round-4 experiment: reuse one PostgreSQL TCP+TLS connection across
        // HTTP requests (PDO::ATTR_PERSISTENT), opt-in via DB_PERSISTENT=true.
        // Fail-closed five-signal gate (round 4b, PM review): Cloudflare
        // container (CLOUDFLARE_CONTAINER marker from src/index.ts) +
        // APP_ENV=staging + real HTTP PHP-FPM (PHP_SAPI) + pgsql default
        // connection + strict-boolean flag — ALL must hold at once. Any
        // missing or wrong value (production/Railway even with the flag,
        // Railway-like staging without the marker, local, CLI, non-FPM,
        // non-pgsql, mistyped flag) disables BOTH the option and the
        // terminating/shutdown cleanup hooks, which roll back a transaction
        // a crashed request may have left on the reused connection so the
        // next request never inherits it (25P02).
        // config:cache-safe: the flag/env come from the (cached) config
        // baked at container boot; the runtime-only signals (PHP_SAPI,
        // getenv marker) are read live, so a CLI-time config:cache can
        // never bake the wrong SAPI or marker into HTTP decisions.
        if (PostgresPersistentConnection::configure($this->app->runningInConsole())) {
            PostgresPersistentConnection::registerCleanupHooks($this->app);
        }

        // Cache-layer failover visibility (2026-11-09 incident, spec item 5).
        // Wired through an `events` extension instead of boot(): package
        // providers (Telescope) read the DEFAULT cache store during their
        // boot, so with CACHE_STORE=failover the outage streak can START and
        // dispatch its only CacheFailedOver event BEFORE our boot() runs — a
        // listener wired in boot() misses it and the process stays silent.
        // `events` resolves inside the failover driver itself, so this fires
        // before the first possible dispatch. The listener resolves Log
        // lazily at dispatch time. Store name + exception class only, never
        // cache keys or values (no customer data).
        $this->app->extend('events', function ($dispatcher) {
            $dispatcher->listen(CacheFailedOver::class, function (CacheFailedOver $event): void {
                if ($event->storeName === 'redis') {
                    $gate = app(RedisHealthGate::class);
                    // Stalls already spent the timeout budget: do not probe
                    // again. Other failures may be a stale worker socket after
                    // recovery, so confirm with fresh connections first.
                    if ($event->exception instanceof StreamInitException
                        || $event->exception instanceof TimeoutException
                        || ! $gate->probeFresh()) {
                        $gate->markDown();
                        app(RedisFallbackSwitch::class)->apply();
                    }
                }

                Log::warning('Cache store failed over', [
                    'store' => $event->storeName,
                    'exception' => $event->exception::class,
                ]);
            });

            return $dispatcher;
        });

        // Predis retry fires ONLY on connect failures — StreamInitException,
        // the 2026-11-09 incident shape (review round 1 item 3, Lead
        // decision B). PredisConnector::formatRetry() cannot pass a
        // catchable list, and Predis's DEFAULT list also retries
        // TimeoutException/ConnectionException: those fire on READ stalls
        // after a successful connect, so a retry would double the stall
        // latency (2.0s -> ~4.05s measured) and could re-send the lost
        // reply of a non-idempotent command (INCR, queue push eval). The
        // config files keep the scalar `'retry' => [ExponentialBackoff]
        // array form (config:cache safe); the connector swaps in the
        // restricted catchable list when a connection is built.
        $this->app->extend('redis', function ($manager) {
            $manager->extend('predis', fn () => new StreamInitRetryPredisConnector);

            return $manager;
        });

        // Register custom PostgreSQL connection for proper boolean handling
        Connection::resolverFor('pgsql', function ($connection, $database, $prefix, $config) {
            return new PostgresConnection($connection, $database, $prefix, $config);
        });

        // The framework's queue provider is deferred: left to itself it
        // registers its `queue` singleton the first time that service
        // resolves, which would overwrite the worker-control binding below.
        // Force-load it first so the binding registered after it is final.
        $this->app->register(QueueServiceProvider::class);

        // Worker-control cache: the framework builds WorkCommand and
        // RestartCommand from the `cache.store` default store. With prod's
        // CACHE_STORE=redis a Redis outage throws out of Worker::daemon()'s
        // restart-signal read (Worker.php reads it BEFORE the
        // RedisFallbackSwitch Looping hook can engage) and out of
        // queue:restart itself. Scope those two commands to the
        // redis-independent database store — WorkCommand hands its
        // repository to the worker loop via setCache(), so queue:restart,
        // pause state and the worker loop agree and none of them touch
        // Redis. The global cache repository contract stays on the default
        // store (CACHE_STORE): business caches — ShouldBeUnique locks,
        // rate limits, aggregation — do not move.
        $this->app->extend(WorkCommand::class, function ($command, $app) {
            return new WorkCommand($app['queue.worker'], $app['cache']->store(WorkerControlQueueManager::CONTROL_CACHE_STORE));
        });
        $this->app->extend(RestartCommand::class, function ($command, $app) {
            return new RestartCommand($app['cache']->store(WorkerControlQueueManager::CONTROL_CACHE_STORE));
        });

        // Pause/resume state rides the same control store (see
        // WorkerControlQueueManager) so queue:pause/queue:resume and the
        // worker's pause checks agree even while Redis is down.
        $this->app->singleton('queue', fn ($app) => new WorkerControlQueueManager($app));

        // Register HybridSearchService with JinaRerankerService dependency
        $this->app->singleton(HybridSearchService::class, function ($app) {
            return new HybridSearchService(
                $app->make(SemanticSearchService::class),
                $app->make(KeywordSearchService::class),
                $app->make(JinaRerankerService::class)
            );
        });

        // Register RAGService with all dependencies
        $this->app->singleton(RAGService::class, function ($app) {
            return new RAGService(
                $app->make(SemanticSearchService::class),
                $app->make(HybridSearchService::class),
                $app->make(OpenRouterService::class),
                $app->make(IntentAnalysisService::class),
                $app->make(FlowCacheService::class),
                $app->make(SemanticCacheService::class),
                null, // CRAGService
                $app->make(StockInjectionService::class)
            );
        });

        // Register ModelCapabilityService for dynamic model capability detection
        $this->app->singleton(ModelCapabilityService::class);

    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {

        // Force HTTPS in production to prevent redirect loops
        // when behind Cloudflare/Railway reverse proxies
        if (app()->environment('production')) {
            URL::forceScheme('https');
        }

        // Hard guard against destructive DB commands (db:wipe, migrate:fresh,
        // migrate:refresh) in production — independent of any tooling denylist.
        DB::prohibitDestructiveCommands(app()->isProduction());

        Gate::policy(Bot::class, BotPolicy::class);
        Gate::policy(KnowledgeBase::class, KnowledgeBasePolicy::class);
        Gate::policy(Document::class, DocumentPolicy::class);
        Gate::policy(QuickReply::class, QuickReplyPolicy::class);

        Order::observe(OrderObserver::class);

        RedisFallbackSwitch::registerWorkerHook();

        $this->configureRateLimiting();
        $this->configureQueryLogging();
    }

    /**
     * Configure slow query logging for performance monitoring.
     * Only enabled in local/development environment.
     */
    protected function configureQueryLogging(): void
    {
        // Only log slow queries in local environment
        if (! app()->environment('local')) {
            return;
        }

        $slowQueryThreshold = (int) config('app.slow_query_threshold', 100); // ms

        DB::listen(function ($query) use ($slowQueryThreshold) {
            if ($query->time >= $slowQueryThreshold) {
                Log::channel('single')->warning('Slow query detected', [
                    'sql' => $query->sql,
                    'bindings' => $query->bindings,
                    'time_ms' => $query->time,
                    'connection' => $query->connectionName,
                ]);
            }
        });
    }

    /**
     * Configure the rate limiters for the application.
     */
    protected function configureRateLimiting(): void
    {
        // Default API rate limit: 300 requests per minute (increased from 60)
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(300)->by(
                $request->user()?->id ?: $request->ip()
            )->response(function (Request $request, array $headers) {
                return response()->json([
                    'message' => 'Too many requests. Please try again later.',
                    'retry_after' => $headers['Retry-After'] ?? 60,
                ], 429, $headers);
            });
        });

        // Strict rate limit for authentication: 5 attempts per minute
        RateLimiter::for('auth', function (Request $request) {
            return Limit::perMinute(5)->by(
                $request->input('email').'|'.$request->ip()
            )->response(function (Request $request, array $headers) {
                return response()->json([
                    'message' => 'Too many login attempts. Please try again later.',
                    'retry_after' => $headers['Retry-After'] ?? 60,
                ], 429, $headers);
            });
        });

        // Webhook rate limit: 1000 requests per minute per IP
        RateLimiter::for('webhook', function (Request $request) {
            return Limit::perMinute(1000)->by($request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'Webhook rate limit exceeded.',
                        'retry_after' => $headers['Retry-After'] ?? 60,
                    ], 429, $headers);
                });
        });

        // Bot test endpoint: 10 requests per minute
        RateLimiter::for('bot-test', function (Request $request) {
            return Limit::perMinute(10)->by(
                $request->user()?->id ?: $request->ip()
            )->response(function (Request $request, array $headers) {
                return response()->json([
                    'message' => 'Too many test requests. Please wait before testing again.',
                    'retry_after' => $headers['Retry-After'] ?? 60,
                ], 429, $headers);
            });
        });

        // Upload rate limit: 20 uploads per hour
        RateLimiter::for('uploads', function (Request $request) {
            return Limit::perHour(20)->by(
                $request->user()?->id ?: $request->ip()
            )->response(function (Request $request, array $headers) {
                return response()->json([
                    'message' => 'Upload limit reached. Please try again later.',
                    'retry_after' => $headers['Retry-After'] ?? 3600,
                ], 429, $headers);
            });
        });

    }
}
