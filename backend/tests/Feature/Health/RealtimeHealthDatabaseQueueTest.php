<?php

namespace Tests\Feature\Health;

use App\Console\Commands\CheckRealtimeHealth;
use App\Services\Health\RealtimeHealthProbe;
use App\Services\Health\RealtimeHealthSnapshotStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * No-Redis baseline: with QUEUE_CONNECTION=database the four per-queue
 * size() samples would repeat the same ready-count query on the jobs table.
 * sampleBacklog() must skip them and report only the ready backlog
 * (available_at <= now, delayed jobs excluded) without counting twice.
 */
class RealtimeHealthDatabaseQueueTest extends TestCase
{
    use RefreshDatabase;

    private RealtimeHealthSnapshotStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new RealtimeHealthSnapshotStore;
        @unlink($this->store->path());
    }

    protected function tearDown(): void
    {
        @unlink($this->store->path());

        parent::tearDown();
    }

    private function bindLiveProbe(): void
    {
        $this->app->instance(RealtimeHealthProbe::class, new class extends RealtimeHealthProbe
        {
            public function check(): array
            {
                return ['live' => true, 'error_class' => null, 'latency_ms' => 4];
            }
        });
    }

    public function test_sample_backlog_skips_queue_size_loop_in_database_mode(): void
    {
        config(['queue.default' => 'database', 'broadcasting.default' => 'reverb']);

        $ready = fn () => [
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ];
        DB::table('jobs')->insert(array_fill(0, 2, $ready()));
        DB::table('jobs')->insert(array_merge($ready(), [
            'available_at' => now()->addMinutes(10)->timestamp, // delayed: must NOT count
        ]));

        $this->bindLiveProbe();
        Queue::spy();

        $this->artisan(CheckRealtimeHealth::class)->assertExitCode(0);

        // The size() loop must never resolve a queue connection in database mode.
        Queue::shouldNotHaveReceived('connection');

        $snapshot = $this->store->read();
        $this->assertNotNull($snapshot);
        $this->assertSame(['database' => ['ready' => 2]], $snapshot['queue']['backlog']);

        $this->getJson('/api/health/realtime')
            ->assertOk()
            ->assertJsonPath('status', 'healthy')
            ->assertJsonPath('checks.queue.ok', true)
            ->assertJsonPath('checks.queue.depth', 2);
    }
}
