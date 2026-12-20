<?php

namespace Tests\Unit\Services;

use App\Models\Bot;
use App\Models\User;
use App\Services\ResponseHoursService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Task 1 — ลำดับความสำคัญของ "วันหยุดทีมงาน" ใน ResponseHoursService
 *
 * สัญญา:
 * - วันหยุด (bot_holidays start_date <= today <= end_date ตามโซนของบอท) ชนะทุกอย่าง
 *   แม้ response_hours_enabled = false
 * - พ้น end_date ระบบกลับไปใช้เวลาทำการรายสัปดาห์เดิมเองโดยไม่ต้องกดอะไร
 * - message ว่าง = silent mode (holiday_message เป็น null)
 * - ขอบวันรวมทั้งสองวัน (start_date และ end_date นับวันหยุดทั้งวัน)
 */
class ResponseHoursHolidayTest extends TestCase
{
    use RefreshDatabase;

    private ResponseHoursService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new ResponseHoursService;
    }

    #[Test]
    public function test_active_holiday_blocks_even_when_response_hours_disabled(): void
    {
        $bot = $this->botWithSettings(enabled: false);
        $this->addHoliday($bot->id, '2026-12-31', '2027-01-02');

        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2026-12-31 12:00:00', 'Asia/Bangkok'),
        );

        $this->assertFalse($result['allowed']);
        $this->assertSame('holiday', $result['status']);
        $this->assertSame('วันหยุดทีมงาน กลับมาตอบใหม่ครับ', $result['holiday_message']);
        $this->assertGreaterThan(0, $result['holiday_id']);
        $this->assertSame('วันหยุดปีใหม่', $result['holiday_name']);
    }

    #[Test]
    public function test_active_holiday_overrides_open_weekly_slot(): void
    {
        // 2026-12-31 = วันพฤหัสฯ ที่มี slot เปิด 09:00-18:00 + เปิดสวิตช์เวลาทำการ → วันหยุดยังชนะ
        $bot = $this->botWithSettings(enabled: true, hours: [
            'thu' => [['start' => '09:00', 'end' => '18:00']],
        ]);
        $this->addHoliday($bot->id, '2026-12-31', '2026-12-31');

        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2026-12-31 10:00:00', 'Asia/Bangkok'),
        );

        $this->assertFalse($result['allowed']);
        $this->assertSame('holiday', $result['status']);
    }

    #[Test]
    public function test_single_day_holiday_uses_bot_timezone_boundaries(): void
    {
        $bot = $this->botWithSettings(enabled: false, tz: 'Asia/Bangkok');
        $this->addHoliday($bot->id, '2026-12-31', '2026-12-31');

        // ขอบเปิดวันหยุด: 00:00:01 ของ start_date
        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2026-12-31 00:00:01', 'Asia/Bangkok'),
        );
        $this->assertSame('holiday', $result['status']);

        // ขอบปิดวันหยุด: 23:59:59 ของ end_date
        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Bangkok'),
        );
        $this->assertSame('holiday', $result['status']);

        // 00:00:00 ของวันถัดไป = พ้นวันหยุด กลับสู่กติกาเวลาทำการเดิมทันที
        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2027-01-01 00:00:00', 'Asia/Bangkok'),
        );
        $this->assertNotSame('holiday', $result['status']);
    }

    #[Test]
    public function test_empty_holiday_message_returns_null_for_silent_mode(): void
    {
        $bot = $this->botWithSettings(enabled: false);
        $this->addHoliday($bot->id, '2026-12-31', '2027-01-02', message: '   ');

        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2027-01-01 12:00:00', 'Asia/Bangkok'),
        );

        $this->assertSame('holiday', $result['status']);
        $this->assertArrayHasKey('holiday_message', $result);
        $this->assertNull($result['holiday_message']);
    }

    #[Test]
    public function test_expired_holiday_falls_back_to_weekly_response_hours(): void
    {
        // วันหยุดผ่านไปแล้ว (จบ 2026-12-31) + เวลาทำการเปิด: 2027-01-07 (พฤหัสฯ) 22:00 (นอกสล็อต 09:00-18:00)
        $bot = $this->botWithSettings(enabled: true, hours: [
            'thu' => [['start' => '09:00', 'end' => '18:00']],
        ]);
        $this->addHoliday($bot->id, '2026-12-30', '2026-12-31');

        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2027-01-07 22:00:00', 'Asia/Bangkok'),
        );

        $this->assertFalse($result['allowed']);
        $this->assertSame('outside_hours', $result['status']);

        // และเมื่อกลับเข้า slot ปกติก็เปิดตามเดิม
        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2027-01-07 10:00:00', 'Asia/Bangkok'),
        );
        $this->assertTrue($result['allowed']);
        $this->assertSame('allowed', $result['status']);
    }

    #[Test]
    public function test_utc_clock_boundary_for_single_day_holiday(): void
    {
        // QA REWORK ข้อ 2: ขอบวันด้วยเวลา UTC — โซน Asia/Bangkok (UTC+7)
        // 30 ธ.ค. 17:00:00Z = 31 ธ.ค. 00:00 กรุงเทพฯ (เข้าวันหยุด) · 31 ธ.ค. 17:00:00Z = 1 ม.ค. 00:00 กรุงเทพฯ (พ้น)
        $bot = $this->botWithSettings(enabled: false, tz: 'Asia/Bangkok');
        $this->addHoliday($bot->id, '2026-12-31', '2026-12-31');

        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2026-12-30 17:00:00', 'UTC'),
        );
        $this->assertSame('holiday', $result['status'], '30 ธ.ค. 17:00Z ต้องเป็น 31 ธ.ค. ตามโซนบอท');

        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2026-12-31 17:00:00', 'UTC'),
        );
        $this->assertNotSame('holiday', $result['status'], '31 ธ.ค. 17:00Z ต้องพ้นวันหยุดแล้ว');
    }

    #[Test]
    public function test_holiday_applies_even_without_bot_settings_row(): void
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->active()->line()->create(['user_id' => $user->id]);
        $this->addHoliday($bot->id, '2026-12-31', '2027-01-02');

        $result = $this->service->checkResponseHours(
            $bot,
            CarbonImmutable::parse('2026-12-31 12:00:00', 'Asia/Bangkok'),
        );

        $this->assertFalse($result['allowed']);
        $this->assertSame('holiday', $result['status']);
        $this->assertSame('Asia/Bangkok', $result['timezone']);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function botWithSettings(bool $enabled = false, ?array $hours = null, string $tz = 'Asia/Bangkok'): Bot
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->active()->line()->create(['user_id' => $user->id]);

        DB::table('bot_settings')->insert([
            'bot_id' => $bot->id,
            'follow_up_enabled' => true,
            'follow_up_mode' => 'approve',
            'follow_up_started_at' => '2026-10-17 10:00:00',
            'follow_up_activation_message_id' => 0,
            'follow_up_activated_at' => '2026-10-17 10:00:00',
            'response_hours_enabled' => $enabled,
            'response_hours' => $hours === null ? null : json_encode($hours, JSON_UNESCAPED_UNICODE),
            'response_hours_timezone' => $tz,
            'created_at' => '2026-12-20 10:00:00',
            'updated_at' => '2026-12-20 10:00:00',
        ]);

        return $bot;
    }

    private function addHoliday(int $botId, string $start, string $end, ?string $message = 'วันหยุดทีมงาน กลับมาตอบใหม่ครับ'): void
    {
        DB::table('bot_holidays')->insert([
            'bot_id' => $botId,
            'name' => 'วันหยุดปีใหม่',
            'start_date' => $start,
            'end_date' => $end,
            'message' => $message,
            'created_at' => '2026-12-20 10:00:00',
            'updated_at' => '2026-12-20 10:00:00',
        ]);
    }
}
