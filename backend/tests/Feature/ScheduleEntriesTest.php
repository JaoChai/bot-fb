<?php

namespace Tests\Feature;

use App\Jobs\ProcessLeadRecovery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ProcessLeadRecovery is a no-op job that only dispatches work, yet it was
 * scheduled hourly and one queue hop per hour is pure waste (2026-12-22 plan,
 * phase 1 item 5). The schedule line is REMOVED while the class itself stays:
 * jobs already in the queue when a deploy happens must still run. Every other
 * scheduled entry is pinned below so the removal cannot silently shift one.
 */
class ScheduleEntriesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The full schedule minus lead-recovery, as "name@cron" — captured from
     * `php artisan schedule:list` at chore/dev-hygiene-phase1 (2026-12-22).
     *
     * @return list<string>
     */
    private function expectedEntries(): array
    {
        return [
            'activity-logs-cleanup@30 3 * * 0',
            'cache-table-cleanup@30 2 * * *',
            'cache:prune-stale-tags@0 2 * * *',
            'conversations:auto-enable-bots@* * * * *',
            'customer-follow-up-reconcile@*/5 * * * *',
            'customer-follow-up-scan@*/15 * * * *',
            'db:ping@*/4 * * * *',
            'delivery:reconcile@0 * * * *',
            'delivery:remind@*/30 * * * *',
            'health:check-realtime@* * * * *',
            'idempotency:clean@0 * * * *',
            'outage:send-recovery-notices@*/5 * * * *',
            'profiles:refresh-line-pictures@0 4 * * *',
            'queue:prune-failed --hours=168@30 3 * * *',
            'rag:cleanup-cache@0 */4 * * *',
            'replies:prune-timings@40 3 * * *',
            'stock:sync-pool@*/5 * * * *',
        ];
    }

    private function actualEntries(): array
    {
        // Boots the console kernel, which loads routes/console.php.
        $this->artisan('schedule:list')->assertExitCode(0);

        $this->assertNotEmpty(app(Schedule::class)->events(), 'routes/console.php must define scheduled tasks');

        return collect(app(Schedule::class)->events())
            ->map(function ($event): string {
                // named job events carry their name in description; command
                // events carry "<php> "artisan" signature" in command — extract
                // the signature so the pin is identical on Windows and Linux
                if (is_string($event->description ?? null) && $event->description !== '') {
                    $label = $event->description;
                } else {
                    preg_match('/artisan"\s+(.*)$/', (string) $event->command, $m);
                    $label = $m[1] ?? (string) $event->command;
                }

                return $label.'@'.$event->expression;
            })
            ->sort()
            ->values()
            ->all();
    }

    public function test_lead_recovery_is_no_longer_scheduled(): void
    {
        $this->assertNotContains('lead-recovery@0 * * * *', $this->actualEntries());
    }

    public function test_all_other_scheduled_entries_are_unchanged(): void
    {
        $this->assertSame($this->expectedEntries(), $this->actualEntries());
    }

    public function test_process_lead_recovery_class_survives_for_queued_jobs(): void
    {
        // Jobs already queued at deploy time must not fail: only the schedule
        // line goes away, the class stays.
        $this->assertTrue(class_exists(ProcessLeadRecovery::class));
        $this->assertTrue(is_a(new ProcessLeadRecovery, ShouldQueue::class));
    }
}
