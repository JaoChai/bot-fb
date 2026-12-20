<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotHoliday;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Task 4 — CRUD API วันหยุดทีมงาน (`/api/bots/{bot}/holidays`)
 *
 * สัญญา API ตามแผนข้อ 4:
 * - GET  200 { data: [...], meta: { timezone, today } } เรียง start_date ASC, id ASC
 * - POST 201 { data: resource } · PUT 200 · DELETE 204
 * - 422: end_date < start_date, รูปแบบวันที่ผิด, message > 1000, ช่วงวันหยุดทับซ้อนในบอทเดียวกัน
 * - 401: ไม่ล็อกอิน · 403: แอดมินที่ถูก assign (ไม่ใช่เจ้าของ) และ owner คนอื่น · 404: holiday ของบอทอื่น
 * - วันเดียว (start == end) ทำได้ · แก้ตัวเองไม่ชนตัวเอง · บอทคนละตัวซ้อนวันเดียวกันได้
 */
class BotHolidayApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Bot $bot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->bot = Bot::factory()->active()->line()->create(['user_id' => $this->owner->id]);
    }

    #[Test]
    public function test_owner_can_create_list_update_and_delete_holidays(): void
    {
        $today = now('Asia/Bangkok')->format('Y-m-d');

        $create = $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'name' => 'วันหยุดปีใหม่',
            'start_date' => now('Asia/Bangkok')->addDays(5)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(7)->format('Y-m-d'),
            'message' => 'ทีมงานหยุด กลับมาตอบหลังวันหยุดครับ',
        ]);
        $create->assertCreated()->assertJsonPath('data.status', 'upcoming')->assertJsonPath('data.name', 'วันหยุดปีใหม่');

        $holidayId = $create->json('data.id');

        $list = $this->actingAs($this->owner)->getJson("/api/bots/{$this->bot->id}/holidays");
        $list->assertOk()
            ->assertJsonPath('meta.timezone', 'Asia/Bangkok')
            ->assertJsonPath('meta.today', $today)
            ->assertJsonCount(1, 'data');

        $update = $this->actingAs($this->owner)->putJson("/api/bots/{$this->bot->id}/holidays/{$holidayId}", [
            'name' => 'วันหยุดปีใหม่ (แก้แล้ว)',
            'start_date' => now('Asia/Bangkok')->addDays(5)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(9)->format('Y-m-d'),
            'message' => null,
        ]);
        $update->assertOk()->assertJsonPath('data.name', 'วันหยุดปีใหม่ (แก้แล้ว)')->assertJsonPath('data.message', null);

        // cascade: notification ของวันหยุดต้องถูกลบตาม
        DB::table('bot_holiday_notifications')->insert([
            'bot_holiday_id' => $holidayId,
            'bot_id' => $this->bot->id,
            'channel_type' => 'line',
            'external_customer_id' => 'U_cascade_check',
            'conversation_id' => null,
            'notified_at' => now(),
        ]);

        $delete = $this->actingAs($this->owner)->deleteJson("/api/bots/{$this->bot->id}/holidays/{$holidayId}");
        $delete->assertStatus(204);
        $this->assertSame(0, DB::table('bot_holidays')->where('id', $holidayId)->count());
        $this->assertSame(0, DB::table('bot_holiday_notifications')->where('bot_holiday_id', $holidayId)->count());
    }

    #[Test]
    public function test_single_day_holiday_is_allowed(): void
    {
        $create = $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => now('Asia/Bangkok')->addDays(2)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(2)->format('Y-m-d'),
        ]);

        $create->assertCreated();
        $this->assertSame(
            $create->json('data.start_date'),
            $create->json('data.end_date'),
        );
    }

    #[Test]
    public function test_validation_rejects_invalid_ranges_formats_and_long_messages(): void
    {
        $end = now('Asia/Bangkok')->addDays(2)->format('Y-m-d');
        $start = now('Asia/Bangkok')->addDays(1)->format('Y-m-d');

        // end < start
        $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => $end, 'end_date' => $start,
        ])->assertStatus(422)->assertJsonValidationErrors(['end_date']);

        // รูปแบบวันที่ผิด
        $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => '31/12/2026', 'end_date' => '2027-01-02',
        ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

        // message เกิน 1000
        $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => $start, 'end_date' => $end, 'message' => str_repeat('ก', 1001),
        ])->assertStatus(422)->assertJsonValidationErrors(['message']);

        // name เกิน 120
        $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => $start, 'end_date' => $end, 'name' => str_repeat('ก', 121),
        ])->assertStatus(422)->assertJsonValidationErrors(['name']);
    }

    #[Test]
    public function test_overlapping_ranges_on_same_bot_are_rejected_with_422(): void
    {
        $baseStart = now('Asia/Bangkok')->addDays(10)->format('Y-m-d');
        $baseEnd = now('Asia/Bangkok')->addDays(14)->format('Y-m-d');

        $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => $baseStart, 'end_date' => $baseEnd,
        ])->assertCreated();

        // ทับบางส่วน (ขยายหัว-ท้าย)
        $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => now('Asia/Bangkok')->addDays(13)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(16)->format('Y-m-d'),
        ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

        // ครอบทั้งช่วงเดิม
        $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => now('Asia/Bangkok')->addDays(9)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(15)->format('Y-m-d'),
        ])->assertStatus(422);

        // ทับแค่วันขอบ (start == existing.end_date)
        $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => $baseEnd, 'end_date' => now('Asia/Bangkok')->addDays(20)->format('Y-m-d'),
        ])->assertStatus(422);

        // ไม่ทับเลย → สร้างได้
        $this->actingAs($this->owner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => now('Asia/Bangkok')->addDays(21)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(22)->format('Y-m-d'),
        ])->assertCreated();
    }

    #[Test]
    public function test_update_does_not_collide_with_itself_and_same_dates_on_other_bot_is_allowed(): void
    {
        $holiday = BotHoliday::create([
            'bot_id' => $this->bot->id,
            'name' => 'เดิม',
            'start_date' => now('Asia/Bangkok')->addDays(3)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(5)->format('Y-m-d'),
            'message' => null,
        ]);

        // แก้ตัวเองด้วยวันชุดเดิม → ต้องไม่ชนตัวเอง
        $this->actingAs($this->owner)->putJson("/api/bots/{$this->bot->id}/holidays/{$holiday->id}", [
            'start_date' => $holiday->start_date->toDateString(),
            'end_date' => $holiday->end_date->toDateString(),
        ])->assertOk();

        // บอทคนละตัวใช้วันเดียวกันได้
        $otherOwner = User::factory()->owner()->create();
        $otherBot = Bot::factory()->active()->line()->create(['user_id' => $otherOwner->id]);

        $this->actingAs($otherOwner)->postJson("/api/bots/{$otherBot->id}/holidays", [
            'start_date' => $holiday->start_date->toDateString(),
            'end_date' => $holiday->end_date->toDateString(),
        ])->assertCreated();
    }

    #[Test]
    public function test_status_badges_computed_from_bot_timezone(): void
    {
        $today = now('Asia/Bangkok')->format('Y-m-d');

        BotHoliday::create([
            'bot_id' => $this->bot->id, 'name' => 'ผ่านมาแล้ว',
            'start_date' => now('Asia/Bangkok')->subDays(10)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->subDays(5)->format('Y-m-d'), 'message' => null,
        ]);
        BotHoliday::create([
            'bot_id' => $this->bot->id, 'name' => 'กำลังหยุด',
            'start_date' => $today, 'end_date' => now('Asia/Bangkok')->addDays(2)->format('Y-m-d'), 'message' => null,
        ]);
        BotHoliday::create([
            'bot_id' => $this->bot->id, 'name' => 'กำลังจะมา',
            'start_date' => now('Asia/Bangkok')->addDays(5)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(6)->format('Y-m-d'), 'message' => null,
        ]);

        $list = $this->actingAs($this->owner)->getJson("/api/bots/{$this->bot->id}/holidays")->assertOk();

        $statuses = collect($list->json('data'))->pluck('status', 'name')->all();
        $this->assertSame('past', $statuses['ผ่านมาแล้ว']);
        $this->assertSame('active', $statuses['กำลังหยุด']);
        $this->assertSame('upcoming', $statuses['กำลังจะมา']);
    }

    #[Test]
    public function test_unauthenticated_request_is_rejected_with_401(): void
    {
        $this->getJson("/api/bots/{$this->bot->id}/holidays")->assertStatus(401);
        $this->postJson("/api/bots/{$this->bot->id}/holidays", ['start_date' => '2027-01-01', 'end_date' => '2027-01-01'])->assertStatus(401);
    }

    #[Test]
    public function test_assigned_admin_is_rejected_with_403_on_all_methods(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->assignedBots()->attach($this->bot->id, ['assigned_by' => $this->owner->id]);

        $holiday = BotHoliday::create([
            'bot_id' => $this->bot->id, 'name' => 'เดิม',
            'start_date' => now('Asia/Bangkok')->addDays(3)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(4)->format('Y-m-d'), 'message' => null,
        ]);

        $this->actingAs($admin)->getJson("/api/bots/{$this->bot->id}/holidays")->assertStatus(403);
        $this->actingAs($admin)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => '2027-03-01', 'end_date' => '2027-03-02',
        ])->assertStatus(403);
        $this->actingAs($admin)->putJson("/api/bots/{$this->bot->id}/holidays/{$holiday->id}", [
            'start_date' => '2027-03-01', 'end_date' => '2027-03-02',
        ])->assertStatus(403);
        $this->actingAs($admin)->deleteJson("/api/bots/{$this->bot->id}/holidays/{$holiday->id}")->assertStatus(403);
    }

    #[Test]
    public function test_another_owner_is_rejected_with_403(): void
    {
        $otherOwner = User::factory()->owner()->create();

        $this->actingAs($otherOwner)->getJson("/api/bots/{$this->bot->id}/holidays")->assertStatus(403);
        $this->actingAs($otherOwner)->postJson("/api/bots/{$this->bot->id}/holidays", [
            'start_date' => '2027-03-01', 'end_date' => '2027-03-02',
        ])->assertStatus(403);
    }

    #[Test]
    public function test_cross_bot_holiday_id_returns_404_for_owner_of_another_bot(): void
    {
        $otherOwner = User::factory()->owner()->create();
        $otherBot = Bot::factory()->active()->line()->create(['user_id' => $otherOwner->id]);

        $holiday = BotHoliday::create([
            'bot_id' => $otherBot->id, 'name' => 'ของบอทอื่น',
            'start_date' => '2027-03-01', 'end_date' => '2027-03-02', 'message' => null,
        ]);

        $this->actingAs($this->owner)->putJson("/api/bots/{$this->bot->id}/holidays/{$holiday->id}", [
            'start_date' => '2027-03-05', 'end_date' => '2027-03-06',
        ])->assertStatus(404);
        $this->actingAs($this->owner)->deleteJson("/api/bots/{$this->bot->id}/holidays/{$holiday->id}")->assertStatus(404);
    }
}
