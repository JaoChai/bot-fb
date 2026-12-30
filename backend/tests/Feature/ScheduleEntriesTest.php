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
     * line:quota-check added 2026-12-30 (LINE push quota watchdog,
     * fix/line-reply-first-quota-alert).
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
            'line:quota-check@*/30 * * * *',
            'outage:send-recovery-notices@*/5 * * * *',
            'payment:resend-claim-alerts@*/5 * * * *',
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
                // events carry "<php> <artisan> signature" in command — extract
                // the signature so the pin is identical on Windows and Linux
                if (is_string($event->description ?? null) && $event->description !== '') {
                    $label = $event->description;
                } else {
                    $label = self::artisanSignature((string) $event->command);
                }

                return $label.'@'.$event->expression;
            })
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Event::$command embeds the PHP binary with OS quoting: Windows uses
     * double quotes ("C:\...\php.exe" "artisan" signature) and Linux single
     * quotes ('/usr/bin/php8.4' 'artisan' signature) — CI run 50940041856
     * failed exactly because the extraction only understood the Windows form.
     */
    public static function artisanSignature(string $command): string
    {
        // match the artisan marker with either quoting style (Windows "artisan",
        // Linux 'artisan') then take the rest
        preg_match("/artisan['\"]\\s+(.*)$/", $command, $m);

        return $m[1] ?? $command;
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

    public function test_command_label_extraction_matches_windows_and_linux_formats(): void
    {
        // both quoting styles as Event::$command actually arrives on each OS
        $this->assertSame(
            'cache:prune-stale-tags',
            self::artisanSignature('"C:\\Program Files\\php\\php.exe" "artisan" cache:prune-stale-tags'),
            'Windows quoting: double quotes around php and artisan',
        );
        $this->assertSame(
            'cache:prune-stale-tags',
            self::artisanSignature("'/usr/bin/php8.4' 'artisan' cache:prune-stale-tags"),
            'Linux quoting: single quotes around php and artisan (CI run 50940041856)',
        );
        $this->assertSame(
            'queue:prune-failed --hours=168',
            self::artisanSignature("'/usr/bin/php8.4' 'artisan' queue:prune-failed --hours=168"),
            'Linux quoting keeps command arguments intact',
        );
    }
}
