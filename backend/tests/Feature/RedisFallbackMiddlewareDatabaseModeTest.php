<?php

namespace Tests\Feature;

use App\Http\Middleware\RedisFallbackMiddleware;
use App\Services\RedisHealthGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

/**
 * Regression guard for the Cloudflare no-Redis baseline: when queue, cache and
 * session all run on the `database` driver, no request path may touch Redis —
 * not QueueRouter (queue.default === 'database' short-circuits) and not
 * RedisFallbackMiddleware (nothing is redis-backed any more).
 */
class RedisFallbackMiddlewareDatabaseModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_never_touches_redis_in_database_mode(): void
    {
        config([
            'queue.default' => 'database',
            'cache.default' => 'database',
            'session.driver' => 'database',
        ]);

        $gate = Mockery::mock(RedisHealthGate::class);
        $gate->shouldNotReceive('isRedisUp');
        $this->app->instance(RedisHealthGate::class, $gate);

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'healthy');
    }

    public function test_middleware_swaps_nothing_in_database_mode(): void
    {
        config([
            'cache.default' => 'database',
            'session.driver' => 'database',
        ]);

        $gate = Mockery::mock(RedisHealthGate::class);
        $gate->shouldNotReceive('isRedisUp');
        $this->app->instance(RedisHealthGate::class, $gate);

        // Direct middleware invocation: with no redis-backed driver, apply()
        // must short-circuit before consulting the gate.
        $middleware = new RedisFallbackMiddleware($gate);
        $result = $middleware->handle(
            Request::create('/'),
            fn ($request) => response('ok'),
        );

        $this->assertSame('ok', $result->getContent());
        $this->assertSame('database', config('cache.default'));
        $this->assertSame('database', config('session.driver'));
    }
}
