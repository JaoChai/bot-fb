<?php

namespace Tests\Feature;

use App\Support\HealthConstantSql;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class HealthConstantEmulateTest extends TestCase
{
    use RefreshDatabase;

    private ?PDO $realPdo = null;

    protected function tearDown(): void
    {
        // Restore the real PDO on BOTH slots — with RefreshDatabase the
        // framework keeps an open transaction, so getReadPdo() falls back
        // to the write PDO and the spy must occupy both slots while bound.
        if ($this->realPdo !== null) {
            DB::connection()->setPdo($this->realPdo);
            DB::connection()->setReadPdo($this->realPdo);
            $this->realPdo = null;
        }

        parent::tearDown();
    }

    public function test_public_health_keeps_original_json_shape(): void
    {
        // The public endpoint must stay exactly status + timestamp — the
        // experiment adds no keys to any HTTP response.
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy'])
            ->assertJsonCount(2)
            ->assertJsonStructure(['status', 'timestamp']);
    }

    public function test_timing_log_stays_off_by_default(): void
    {
        Log::spy();

        $this->getJson('/api/health')->assertOk();

        // No experiment timing log entry while the gate is closed.
        Log::shouldNotHaveReceived('info', [
            Mockery::on(static fn (string $message): bool => $message === 'health_timing'),
        ]);
    }

    public function test_flags_set_but_non_staging_runtime_keeps_native_path(): void
    {
        // Even with both flags on, a runtime that fails the fail-closed gate
        // (CLI/phpunit here) keeps the original native paths and responses.
        config([
            'database.connections.pgsql.health_emulated_constants' => true,
            'database.connections.pgsql.health_timing' => true,
        ]);

        $runner = new HealthConstantSql;

        $this->assertFalse($runner->emulated());
        $this->assertFalse($runner->timingEnabled());

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy'])
            ->assertJsonCount(2);
    }

    public function test_public_health_keeps_queue_backlog_threshold_through_runner_path(): void
    {
        // The public GET path is the one whose jobs count moved behind the
        // runner: the >1000 degraded threshold and 200/503 must be unchanged.
        config(['queue.default' => 'database']);

        $job = [
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ];
        DB::table('jobs')->insert(array_fill(0, 1000, $job));

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'healthy']);

        DB::table('jobs')->insert($job);

        $this->getJson('/api/health')
            ->assertStatus(503)
            ->assertJson(['status' => 'degraded']);
    }
}
