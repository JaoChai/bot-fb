<?php

namespace Tests\Unit\Console;

use App\Models\Bot;
use App\Services\LINEService;
use App\Services\Payment\TelegramAlertBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * line:quota-check — scheduled watchdog for the LINE push monthly quota
 * (2026-12-30 incident: quota exhausted silently, the bot 429'd for hours).
 *
 * - alert once per level (80% / full) per bot per month, showing used/total
 * - a failed quota read must NEVER produce a false alert
 * - disabled and non-LINE bots are skipped
 */
class CheckLineQuotaCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function quotaOk(int $value, int $totalUsage): array
    {
        return [
            'ok' => true,
            'reason' => null,
            'type' => 'limited',
            'value' => $value,
            'total_usage' => $totalUsage,
        ];
    }

    public function test_alerts_at_eighty_percent(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->once()->with(Mockery::type(Bot::class))->andReturn($this->quotaOk(10000, 8500));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->once()->andReturn(true);
        $telegram->shouldReceive('notifyLineQuota')->once()
            ->with(Mockery::on(fn (Bot $b) => $b->id === $bot->id), '80', 8500, 10000)
            ->andReturn(true);

        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_alerts_when_full(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->once()->with(Mockery::type(Bot::class))->andReturn($this->quotaOk(10000, 10000));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->once()->andReturn(true);
        $telegram->shouldReceive('notifyLineQuota')->once()
            ->with(Mockery::on(fn (Bot $b) => $b->id === $bot->id), 'full', 10000, 10000)
            ->andReturn(true);

        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_over_one_hundred_percent_is_full(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->once()->with(Mockery::type(Bot::class))->andReturn($this->quotaOk(10000, 10500));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->once()->andReturn(true);
        $telegram->shouldReceive('notifyLineQuota')->once()
            ->with(Mockery::on(fn (Bot $b) => $b->id === $bot->id), 'full', 10500, 10000)
            ->andReturn(true);

        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_below_eighty_percent_does_not_alert(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->once()->with(Mockery::type(Bot::class))->andReturn($this->quotaOk(10000, 7999));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldNotReceive('notifyLineQuota');

        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_alerts_once_per_level_per_month(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->twice()->with(Mockery::type(Bot::class))->andReturn($this->quotaOk(10000, 8500));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        // Two runs in the same month → one alert for the 80 level.
        $telegram->shouldReceive('notifyLineQuota')->once()
            ->with(Mockery::on(fn (Bot $b) => $b->id === $bot->id), '80', 8500, 10000)
            ->andReturn(true);

        $this->artisan('line:quota-check')->assertSuccessful();
        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_full_level_alerts_separately_from_eighty(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->twice()->with(Mockery::type(Bot::class))
            ->andReturn($this->quotaOk(10000, 8500), $this->quotaOk(10000, 10000));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        $telegram->shouldReceive('notifyLineQuota')->once()->with(Mockery::on(fn (Bot $b) => $b->id === $bot->id), '80', 8500, 10000)->andReturn(true);
        $telegram->shouldReceive('notifyLineQuota')->once()->with(Mockery::on(fn (Bot $b) => $b->id === $bot->id), 'full', 10000, 10000)->andReturn(true);

        $this->artisan('line:quota-check')->assertSuccessful();
        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_quota_read_failure_never_alerts(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->once()->with(Mockery::type(Bot::class))->andReturn([
            'ok' => false,
            'reason' => 'quota_unreachable',
            'type' => null,
            'value' => null,
            'total_usage' => null,
        ]);

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldNotReceive('notifyLineQuota');

        // A failed read must not crash the command nor raise a false alert.
        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_unlimited_quota_does_not_alert(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->once()->with(Mockery::type(Bot::class))->andReturn([
            'ok' => true,
            'reason' => null,
            'type' => 'none',
            'value' => null,
            'total_usage' => 123,
        ]);

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldNotReceive('notifyLineQuota');

        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_disabled_and_non_line_bots_are_skipped(): void
    {
        Bot::factory()->inactive()->line()->create();
        Bot::factory()->active()->facebook()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldNotReceive('followUpQuota');

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldNotReceive('notifyLineQuota');

        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_no_alert_target_does_not_consume_the_month_slot(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->twice()->with(Mockery::type(Bot::class))->andReturn($this->quotaOk(10000, 10000));

        $telegram = $this->mock(TelegramAlertBotService::class);
        // Run 1: no Telegram target. Run 2: target configured → the alert
        // must still fire (the skipped run must not burn the monthly slot).
        $telegram->shouldReceive('hasAlertTarget')->andReturn(false, true);
        $telegram->shouldReceive('notifyLineQuota')->once()
            ->with(Mockery::on(fn (Bot $b) => $b->id === $bot->id), 'full', 10000, 10000)
            ->andReturn(true);

        $this->artisan('line:quota-check')->assertSuccessful();
        $this->artisan('line:quota-check')->assertSuccessful();
    }

    // -------------------------------------------------------------------------
    // Criterion 6: the month slot is reserved ONLY after the alert actually
    // went out — a Telegram failure must not silence the quota alert for the
    // rest of the month, and a mid-month quota-limit change re-arms it.
    // -------------------------------------------------------------------------

    public function test_telegram_failure_does_not_burn_the_month_slot(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->twice()->with(Mockery::type(Bot::class))->andReturn($this->quotaOk(10000, 10000));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        // Run 1: Telegram send fails → the slot must NOT be reserved.
        // Run 2: the alert fires again (and this time goes out).
        $telegram->shouldReceive('notifyLineQuota')->twice()
            ->with(Mockery::on(fn (Bot $b) => $b->id === $bot->id), 'full', 10000, 10000)
            ->andReturn(false, true);

        $this->artisan('line:quota-check')->assertSuccessful();
        $this->artisan('line:quota-check')->assertSuccessful();
    }

    public function test_quota_limit_change_midmonth_rearms_the_alert(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->twice()->with(Mockery::type(Bot::class))
            ->andReturn($this->quotaOk(10000, 8500), $this->quotaOk(20000, 17000));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        // Run 1: limit 10000 @ 85% → alert, slot reserved FOR THAT LIMIT.
        // Run 2: limit raised to 20000 @ 85% → the key carries the limit,
        // so the alert fires again against the new quota.
        $telegram->shouldReceive('notifyLineQuota')->once()
            ->with(Mockery::type(Bot::class), '80', 8500, 10000)->andReturn(true);
        $telegram->shouldReceive('notifyLineQuota')->once()
            ->with(Mockery::type(Bot::class), '80', 17000, 20000)->andReturn(true);

        $this->artisan('line:quota-check')->assertSuccessful();
        $this->artisan('line:quota-check')->assertSuccessful();
    }
}
