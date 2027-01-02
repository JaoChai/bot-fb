<?php

namespace Tests\Unit\Console;

use App\Models\Bot;
use App\Services\LINEService;
use App\Services\Payment\TelegramAlertBotService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

/**
 * ช่องเงียบข้อ 2 ของใบสั่ง 2027-01-02: ผลเช็กโควตา LINE ต้องไม่หาย
 *
 * - อ่านยอดไม่สำเร็จ / ส่งเตือนไม่สำเร็จ → ต้องเห็นเป็น warning ใน output ของ
 *   container ที่ LOG_LEVEL=warning (เดิมการอ่านไม่สำเร็จเป็นแค่ Log::info ซึ่ง
 *   LOG_LEVEL=warning กลืนทิ้ง)
 * - อ่านยอดสำเร็จ → หนึ่งบรรทัดต่อบอทต่อรอบ บอกเลขบอท ใช้ไป ทั้งหมด และเปอร์เซ็นต์
 *   ไม่มีคีย์หรือข้อมูลลูกค้า (บรรทัดไปถึง output ผ่าน
 *   Schedule::command(...)->sendOutputTo('/dev/stderr') — พิสูจน์ใน container
 *   ตามเกณฑ์ข้อ 8)
 * - เงื่อนไขเตือนเดิม (80% / เต็ม ครั้งเดียวต่อเดือน) ไม่เปลี่ยน
 */
class CheckLineQuotaOutputTest extends TestCase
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

    /**
     * @return array{ok: bool, reason: ?string, type: ?string, value: ?int, total_usage: ?int}
     */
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

    /**
     * เกณฑ์ข้อ 7: อ่านยอดสำเร็จ → หนึ่งบรรทัดต่อบอทต่อรอบ บอกเลขบอท ใช้ไป
     * ทั้งหมด และเปอร์เซ็นต์ — และไม่มีคีย์/ข้อมูลลูกค้าปนออกมา
     */
    public function test_successful_read_emits_one_summary_line_per_bot(): void
    {
        $bot1 = Bot::factory()->active()->line()->create(['channel_access_token' => 'secret-token-one']);
        $bot2 = Bot::factory()->active()->line()->create(['channel_access_token' => 'secret-token-two']);

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')
            ->andReturnUsing(fn (Bot $bot) => $bot->id === $bot1->id
                ? $this->quotaOk(10000, 8500)
                : $this->quotaOk(20000, 10000));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(false);

        Artisan::call('line:quota-check');
        $output = Artisan::output();

        $this->assertStringContainsString(
            'bot='.$bot1->id.' used=8500/10000 (85.0%)', $output,
            'each bot with a successful read gets one summary line');
        $this->assertStringContainsString(
            'bot='.$bot2->id.' used=10000/20000 (50.0%)', $output,
            'each bot with a successful read gets one summary line');
        $this->assertStringNotContainsString('secret-token-one', $output);
        $this->assertStringNotContainsString('secret-token-two', $output);
    }

    /**
     * เกณฑ์ข้อ 7: บรรทัดสรุปต้องออกทุก รอบ ไม่ใช่เฉพาะรอบที่เตือน —
     * บอทที่ต่ำกว่า 80% ยังต้องเห็นยอดใช้ไป
     */
    public function test_summary_line_is_emitted_even_below_the_alert_levels(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->once()->with(Mockery::type(Bot::class))
            ->andReturn($this->quotaOk(10000, 1000));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldNotReceive('notifyLineQuota');

        Artisan::call('line:quota-check');

        $this->assertStringContainsString(
            'bot='.$bot->id.' used=1000/10000 (10.0%)', Artisan::output());
    }

    /**
     * เกณฑ์ข้อ 6: อ่านยอดไม่สำเร็จ ต้องเห็นเป็น warning (เดิม Log::info ซึ่ง
     * LOG_LEVEL=warning กลืนทิ้ง) และห้ามมีการเตือนปลอม
     */
    public function test_quota_read_failure_is_logged_as_warning(): void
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

        Log::spy();

        Artisan::call('line:quota-check');

        $this->assertStringNotContainsString('line:quota-check bot=', Artisan::output(),
            'a failed read must not produce a summary line');
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($bot): bool {
            return str_contains($message, 'quota read failed')
                && ($context['bot_id'] ?? null) === $bot->id
                && ($context['reason'] ?? null) === 'quota_unreachable';
        });
        Log::shouldNotHaveReceived('info')->withArgs(fn (string $message): bool => str_contains($message, 'quota read failed'));
    }

    /**
     * เกณฑ์ข้อ 6 (ของเดิม): ส่งเตือนไม่สำเร็จ ต้องเห็นเป็น warning — เทสต์นี้
     * ต้องผ่านทั้งก่อนและหลังแก้ (เดิมใช้ Log::warning อยู่แล้ว)
     */
    public function test_alert_send_failure_is_logged_as_warning(): void
    {
        $bot = Bot::factory()->active()->line()->create();

        $line = $this->mock(LINEService::class);
        $line->shouldReceive('followUpQuota')->once()->with(Mockery::type(Bot::class))
            ->andReturn($this->quotaOk(10000, 10000));

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->once()->andReturn(true);
        $telegram->shouldReceive('notifyLineQuota')->once()
            ->with(Mockery::on(fn (Bot $b) => $b->id === $bot->id), 'full', 10000, 10000)
            ->andReturn(false);

        Log::spy();

        Artisan::call('line:quota-check');

        $this->assertFalse(
            Cache::has('line_quota_alert:'.$bot->id.':full:10000:'.now()->format('Y-m')),
            'a failed send must release the monthly slot so the next run retries');
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($bot): bool {
            return str_contains($message, 'NOT sent')
                && ($context['bot_id'] ?? null) === $bot->id;
        });
    }

    /**
     * เกณฑ์ข้อ 8 (ส่วนที่พิสูจน์ได้บนเครื่อง): รายการตั้งเวลาต้องส่ง output ของ
     * งานลูกไปที่ /dev/stderr ของตัว scheduler (ซึ่งอยู่ใต้ supervisor →
     * log ของ container) และต้องไม่รันเบื้องหลัง — คำสั่งเบื้องหลังของ Laravel
     * ครอบงานด้วย `> /dev/null 2>&1 &` ทำให้ /dev/stderr ภายในกลายเป็น
     * /dev/null output หาย (พิสูจน์ด้วยรันใน container ตามเกณฑ์ข้อ 8)
     */
    public function test_schedule_entry_sends_output_to_the_container_log(): void
    {
        $this->artisan('schedule:list')->assertExitCode(0);

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'line:quota-check'));

        $this->assertNotNull($event, 'line:quota-check must stay scheduled');
        $this->assertSame('/dev/stderr', $event->output,
            'the command output must be redirected to the scheduler stderr (container log)');
        $this->assertFalse($event->runInBackground,
            'background mode wraps the command in "> /dev/null 2>&1 &" which swallows /dev/stderr');
    }
}
