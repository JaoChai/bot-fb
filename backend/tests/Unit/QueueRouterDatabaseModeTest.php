<?php

namespace Tests\Unit;

use App\Services\RedisHealthGate;
use App\Support\QueueRouter;
use Mockery;
use Tests\TestCase;

class QueueRouterDatabaseModeTest extends TestCase
{
    public function test_connection_skips_redis_health_gate_when_default_queue_is_database(): void
    {
        // Cloudflare staging runs with QUEUE_CONNECTION=database and no Redis at
        // all: consulting the gate would pay a connect timeout on every dispatch.
        config(['queue.default' => 'database']);

        $gate = Mockery::mock(RedisHealthGate::class);
        $gate->shouldNotReceive('isRedisUp');
        $this->app->instance(RedisHealthGate::class, $gate);

        $this->assertNull(QueueRouter::connection());
        $this->assertSame('database', QueueRouter::asyncConnection());
    }

    public function test_connection_still_consults_gate_when_default_queue_is_redis(): void
    {
        // Backward compatibility: the Railway baseline (QUEUE_CONNECTION=redis)
        // must keep using the health gate exactly as before.
        config(['queue.default' => 'redis']);

        $gate = Mockery::mock(RedisHealthGate::class);
        $gate->shouldReceive('isRedisUp')->andReturnTrue();
        $this->app->instance(RedisHealthGate::class, $gate);

        $this->assertNull(QueueRouter::connection());
    }

    public function test_connection_still_consults_gate_when_default_queue_is_sync(): void
    {
        // The guard must be `=== 'database'`, not `!== 'redis'`, so the test
        // baseline (QUEUE_CONNECTION=sync) keeps its current behaviour.
        config(['queue.default' => 'sync']);

        $gate = Mockery::mock(RedisHealthGate::class);
        $gate->shouldReceive('isRedisUp')->andReturnTrue();
        $this->app->instance(RedisHealthGate::class, $gate);

        $this->assertNull(QueueRouter::connection());
    }
}
