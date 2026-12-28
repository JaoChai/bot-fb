<?php

namespace Tests\Feature\FollowUp;

use App\Jobs\ProcessCustomerFollowUps;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\User;
use App\Services\FollowUp\FollowUpSalesProjector;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * งบคำสั่งฐานข้อมูลต่อห้องของ FollowUpSalesProjector::refresh() (การ์ดแก้ ENAM)
 *
 * สัญญา:
 * - refresh ห้องเดียวยิงคำสั่งฐานข้อมูลไม่เกิน 5 คำสั่ง (เดิม 8) — 182 ห้อง × 8
 *   คำสั่งแบบรอทีละคำสั่งทำให้รอบสแกนเกิน timeout 120 วิ เมื่อ container อยู่ไกลฐาน
 * - ค่าใน follow_up_sales_signals ต้องเท่าเดิมทุกคอลัมน์ ทั้งทาง insert ครั้งแรก
 *   ทาง update รอบถัดไป และทางห้องที่มีออเดอร์ (ขอบเขต ">" เข้มงวด)
 * - timeout ของ ProcessCustomerFollowUps ต้องต่ำกว่า DB_QUEUE_RETRY_AFTER (360 วิ)
 */
class ProjectorQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-11-16 10:00:00';

    private Bot $bot;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->owner()->create();
        $this->bot = Bot::factory()->active()->line()->create(['user_id' => $user->id]);
    }

    #[Test]
    public function test_refresh_stays_within_query_budget_and_values_match_on_first_insert(): void
    {
        $room = Conversation::factory()->line()->create([
            'bot_id' => $this->bot->id,
            'external_customer_id' => 'QB1',
        ]);
        $this->addMessage($room->id, 'user', '2026-11-15 08:55:00', 'สนใจสินค้าครับ');
        $this->addMessage($room->id, 'bot', '2026-11-15 09:00:00', '[แจ้งเตือน Support] ทีมงานรับเรื่องไว้แล้ว รบกวนรอสักครู่นะครับ');
        $this->addMessage($room->id, 'user', '2026-11-15 08:59:00', 'ประเมินราคาให้หน่อยครับ');

        DB::enableQueryLog();
        FollowUpSalesProjector::refresh($room, $this->now());
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(5, $queries, 'refresh ห้องเดียวต้องใช้คำสั่งฐานไม่เกิน 5');

        $row = DB::table('follow_up_sales_signals')->where('conversation_id', $room->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(1, DB::table('follow_up_sales_signals')->count());
        $this->assertSame(2, (int) $row->customer_message_count);
        $this->assertTrue((bool) $row->payment_step);
        $this->assertFalse((bool) $row->transfer_summary_sent);
        $this->assertFalse((bool) $row->sensitive_account_data);
        $this->assertNull($row->latest_order_id);
        $this->assertSame('2026-11-16 10:00:00', (string) $row->projected_at);
        $this->assertSame(1, (int) $row->projection_version);
    }

    #[Test]
    public function test_second_refresh_updates_the_same_row_within_budget(): void
    {
        $room = Conversation::factory()->line()->create([
            'bot_id' => $this->bot->id,
            'external_customer_id' => 'QB2',
        ]);
        $this->addMessage($room->id, 'user', '2026-11-15 08:55:00', 'สนใจสินค้าครับ');

        FollowUpSalesProjector::refresh($room, $this->at('2026-11-16 09:00:00'));
        $first = DB::table('follow_up_sales_signals')->where('conversation_id', $room->id)->first();

        $newId = $this->addMessage($room->id, 'user', '2026-11-15 09:02:00', 'ตกลงใจแล้วครับ');

        DB::enableQueryLog();
        FollowUpSalesProjector::refresh($room, $this->now());
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(5, $queries, 'refresh รอบ update ก็ต้องไม่เกิน 5 คำสั่ง');

        $this->assertSame(1, DB::table('follow_up_sales_signals')->count());
        $row = DB::table('follow_up_sales_signals')->where('conversation_id', $room->id)->first();
        $this->assertSame($first->conversation_id, $row->conversation_id);
        $this->assertSame($newId, (int) $row->last_message_id);
        $this->assertSame($newId, (int) $row->last_user_message_id);
        $this->assertSame(2, (int) $row->customer_message_count);
    }

    #[Test]
    public function test_refresh_with_order_counts_only_messages_after_the_order_boundary(): void
    {
        $room = Conversation::factory()->line()->create([
            'bot_id' => $this->bot->id,
            'external_customer_id' => 'QB3',
        ]);
        $this->addMessage($room->id, 'user', '2026-11-15 08:55:00', 'สนใจสินค้าครับ');
        $this->addMessage($room->id, 'user', '2026-11-15 09:00:00', 'ประเมินราคาให้หน่อยครับ');
        $orderId = $this->addOrder($room->id, '2026-11-15 09:30:00');
        $this->addMessage($room->id, 'user', '2026-11-15 09:40:00', 'โอนแล้วนะครับ');

        FollowUpSalesProjector::refresh($room, $this->now());

        $row = DB::table('follow_up_sales_signals')->where('conversation_id', $room->id)->first();
        $this->assertSame($orderId, (int) $row->latest_order_id);
        $this->assertSame('2026-11-15 09:30:00', (string) $row->sales_started_at);
        $this->assertSame(1, (int) $row->customer_message_count);
    }

    #[Test]
    public function test_scan_timeout_is_240_and_stays_below_database_queue_retry_after(): void
    {
        $job = new ProcessCustomerFollowUps;

        $this->assertSame(240, $job->timeout);

        $retryAfter = (int) env('DB_QUEUE_RETRY_AFTER', 360);
        $this->assertLessThan($retryAfter, $job->timeout, 'timeout ต้องต่ำกว่า DB_QUEUE_RETRY_AFTER กัน job ถูกยิงซ้ำ');
    }

    private function addMessage(int $conversationId, string $sender, string $at, string $content): int
    {
        return DB::table('messages')->insertGetId([
            'conversation_id' => $conversationId,
            'sender' => $sender,
            'content' => $content,
            'type' => 'text',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function addOrder(int $conversationId, string $at): int
    {
        return DB::table('orders')->insertGetId([
            'bot_id' => $this->bot->id,
            'conversation_id' => $conversationId,
            'total_amount' => 100,
            'status' => 'completed',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function now(): CarbonImmutable
    {
        return $this->at(self::NOW);
    }

    private function at(string $localBangkok): CarbonImmutable
    {
        return CarbonImmutable::parse($localBangkok, 'Asia/Bangkok')->startOfSecond();
    }
}
