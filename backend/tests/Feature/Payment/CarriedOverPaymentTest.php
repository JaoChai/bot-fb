<?php

namespace Tests\Feature\Payment;

use App\Jobs\ReserveAccountStock;
use App\Models\Bot;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Message;
use App\Models\ProductStock;
use App\Models\SlipVerification;
use App\Models\User;
use App\Services\Payment\ManualPaymentConfirmService;
use App\Services\Payment\SlipVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A7: ใบสรุปยอดที่ยังไม่จ่ายต้องหาเจอข้ามการล้างบริบท เพดาน 15 ข้อความ และวันหยุดยาว
 * A8: ใบที่จ่ายแล้ว/ยอดไม่ตรง/สลิปซ้ำ ห้ามถูกจับคู่
 */
class CarriedOverPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Bot $bot;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bot = $this->makeBot();
        $profile = CustomerProfile::factory()->create(['channel_type' => 'line']);
        $this->conversation = Conversation::factory()->create([
            'bot_id' => $this->bot->id,
            'customer_profile_id' => $profile->id,
            'channel_type' => 'line',
            'external_customer_id' => 'U-TEST-CARRIED-1',
            'is_handover' => false,
        ]);
    }

    // ─── A7: หาเจอข้ามคืน ────────────────────────────────────

    public function test_summary_survives_context_clear(): void
    {
        $this->seedSummary('Item A 1', 1100);
        $this->conversation->update(['context_cleared_at' => now()]);

        $result = $this->verifySlip(1100, 'TR-CARRIED-1');

        $this->assertTrue($result->passed, 'unpaid summary must be found across a context clear');
        $this->assertSame(1100.0, $result->expectedAmount);
    }

    public function test_summary_survives_more_than_15_messages(): void
    {
        $this->seedSummary('Item A 1', 1100);
        $this->conversation->update(['context_cleared_at' => now()]);
        for ($i = 1; $i <= 20; $i++) {
            $this->conversation->messages()->create(['sender' => 'user', 'type' => 'text', 'content' => ' filler '.$i]);
            $this->conversation->messages()->create(['sender' => 'bot', 'type' => 'text', 'content' => ' filler reply '.$i]);
        }

        $result = $this->verifySlip(1100, 'TR-CARRIED-2');

        $this->assertTrue($result->passed, 'unpaid summary must be found beyond the 15-message window');
    }

    public function test_summary_survives_four_day_holiday(): void
    {
        $this->seedSummary('Item A 1', 1100);
        $this->conversation->update(['context_cleared_at' => now()->addHour()]);
        $this->travel(5)->days();

        $result = $this->verifySlip(1100, 'TR-CARRIED-3');

        $this->assertTrue($result->passed, 'unpaid summary must be found across a multi-day holiday');
    }

    public function test_unreadable_slip_after_context_clear_alerts_team(): void
    {
        $this->seedSummary('Item A 1', 1100);
        $this->conversation->update(['context_cleared_at' => now()]);

        // EasySlip อ่านรูปไม่ออก (400) — ต้องถือเป็นสลิปที่ต้องให้ทีมตรวจมือ (บันทึกแถว unreadable)
        // ไม่ใช่มองเป็นรูปธรรมดาแล้วเงียบ; การ์ด Telegram ของเส้นทาง webhook ถูกทดสอบใน A3
        Http::fake([
            'api.easyslip.com/*' => Http::response(
                ['success' => false, 'error' => ['code' => 'INVALID_SLIP_IMAGE', 'message' => 'unreadable']], 400
            ),
        ]);

        $result = app(SlipVerificationService::class)->verify(
            $this->bot,
            $this->conversation,
            $this->conversation->messages()->create([
                'sender' => 'user', 'type' => 'image', 'content' => '[รูปภาพ]',
                'media_url' => 'https://pub-xxx.r2.dev/line/1/unreadable.jpg',
            ]),
            'https://pub-xxx.r2.dev/line/1/unreadable.jpg',
            [],
        );

        $this->assertTrue($result->isSlip, 'an unreadable slip with a pending summary must be treated as a slip');
        $this->assertSame('unreadable', $result->failReason);
        $this->assertSame(1, SlipVerification::where('conversation_id', $this->conversation->id)
            ->where('status', 'unreadable')->count(), 'a unreadable-slip row must be recorded for the team');
    }

    public function test_older_summary_with_equal_amount_wins_over_newer_different_one(): void
    {
        $this->seedSummary('Item Old', 1100, now()->subHours(3));
        $this->seedSummary('Item New', 2000, now()->subHour());
        $this->conversation->update(['context_cleared_at' => now()]);

        $result = $this->verifySlip(1100, 'TR-CARRIED-4');

        $this->assertTrue($result->passed, 'the summary whose amount equals the slip must win');
        $this->assertSame(1100.0, $result->expectedAmount);
        $this->assertStringContainsString('Item Old', (string) $result->orderSummary);
    }

    public function test_manual_confirm_finds_carried_over_summary(): void
    {
        Bus::fake([ReserveAccountStock::class]);
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        $this->seedSummary('Item A 1', 1100);
        $this->conversation->update(['context_cleared_at' => now()]);

        ['message' => $botMessage] = app(ManualPaymentConfirmService::class)
            ->confirm($this->bot, $this->conversation, null, $this->bot->user_id);

        $this->assertStringContainsString('เงินเข้าแล้ว 1,100 บาท', $botMessage->content);
    }

    // ─── A8: กันจับคู่ผิด (ต้องผ่านทั้งก่อนและหลังแก้) ──────────

    public function test_paid_summary_is_never_rematched(): void
    {
        // แบบ 1: จ่ายแล้วมีข้อความ "เงินเข้าแล้ว" ทับใบสรุป
        $this->seedSummary('Item A 1', 1100);
        $this->conversation->messages()->create([
            'sender' => 'bot', 'type' => 'text',
            'content' => "เงินเข้าแล้ว 1,100 บาท ✅\nออเดอร์: Item A 1\nส่งใน 5-10 นาที ขอบคุณครับ\n[ยืนยันชำระเงิน]",
        ]);
        $this->conversation->update(['context_cleared_at' => now()]);

        $result = $this->verifySlip(1100, 'TR-CARRIED-5');
        $this->assertFalse($result->passed, 'a summary covered by a success message must not be rematched');
        $this->assertSame('no_pending_order', $result->failReason);

        // แบบ 2: จ่ายแล้วมีแค่แถว slip passed (ไม่มีข้อความ)
        // (scoped delete — PG truncate cascade โยนตาราง conversations หาย)
        SlipVerification::query()->delete();
        DB::table('messages')->where('conversation_id', $this->conversation->id)->delete();
        $this->seedSummary('Item A 1', 1100, now()->subHours(2));
        SlipVerification::create([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'message_id' => null,
            'trans_ref' => 'TR-OLD-PAID',
            'amount' => 1100,
            'status' => 'passed',
        ]);

        $result = $this->verifySlip(1100, 'TR-CARRIED-6');
        $this->assertFalse($result->passed, 'a summary paid before the latest slip row must not be rematched');
        $this->assertSame('no_pending_order', $result->failReason);
    }

    public function test_different_amount_is_not_matched(): void
    {
        $this->seedSummary('Item B 1', 2000);
        $this->conversation->update(['context_cleared_at' => now()]);

        $result = $this->verifySlip(1100, 'TR-CARRIED-7');

        $this->assertFalse($result->passed, 'a summary with a different amount must not be matched');
        $this->assertSame('no_pending_order', $result->failReason);
    }

    public function test_used_trans_ref_stays_duplicate(): void
    {
        $this->seedSummary('Item A 1', 1100);
        SlipVerification::create([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'message_id' => null,
            'trans_ref' => 'TR-CARRIED-8',
            'amount' => 1100,
            'status' => 'passed',
        ]);

        $result = $this->verifySlip(1100, 'TR-CARRIED-8');

        $this->assertFalse($result->passed, 'a used trans_ref must stay duplicate');
        $this->assertSame('duplicate', $result->failReason);
    }

    public function test_summary_older_than_seven_days_is_ignored(): void
    {
        $this->seedSummary('Item A 1', 1100, now()->subDays(8));
        $this->conversation->update(['context_cleared_at' => now()->subDays(7)]);

        $result = $this->verifySlip(1100, 'TR-CARRIED-9');

        $this->assertFalse($result->passed, 'a summary older than 7 days must be ignored');
        $this->assertSame('no_pending_order', $result->failReason);
    }

    // ─── fixtures ────────────────────────────────────────────

    private function makeBot(): Bot
    {
        $user = User::factory()->owner()->create();
        $user->getOrCreateSettings()->update(['easyslip_api_token' => 'tok-123']);

        $bot = Bot::factory()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'channel_type' => 'line',
            'channel_access_token' => 'line-token',
        ]);
        BotSetting::create([
            'bot_id' => $bot->id,
            'slip_verification_enabled' => true,
            'slip_receiver_account' => '223-3-24880-3',
            'response_hours_enabled' => false,
        ]);

        return $bot;
    }

    private function seedSummary(string $item, float $amount, $createdAt = null): Message
    {
        $formatted = number_format($amount);
        $message = $this->conversation->messages()->create([
            'sender' => 'bot',
            'type' => 'text',
            'content' => "สรุปรายการ\n1. {$item} = {$formatted} บาท\nรวมยอดโอน: {$formatted} บาท\nบัญชี 223-3-24880-3",
        ]);

        if ($createdAt !== null) {
            // created_at ไม่อยู่ใน fillable ต้อง forceFill จึงย้อนเวลาได้
            $message->forceFill(['created_at' => $createdAt])->save();
            $message->refresh();
        }

        return $message;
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

    private function addSlip(int $botId, int $conversationId, string $status, string $at): int
    {
        return DB::table('slip_verifications')->insertGetId([
            'bot_id' => $botId,
            'conversation_id' => $conversationId,
            'status' => $status,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function verifySlip(float $amount, string $transRef, ?array $history = null, ?string $reconstructorJson = null)
    {
        $openRouterResponse = $reconstructorJson !== null
            ? ['choices' => [['message' => ['content' => $reconstructorJson]]]]
            : ['choices' => []];

        Http::fake([
            'api.easyslip.com/*' => Http::response([
                'success' => true,
                'data' => [
                    'amountInSlip' => $amount,
                    'rawSlip' => [
                        'transRef' => $transRef,
                        'amount' => ['amount' => $amount],
                        'receiver' => ['bank' => ['id' => '004'], 'account' => ['bank' => ['account' => 'xxx-x-x4880-x']]],
                    ],
                ],
                'message' => 'success',
            ]),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response($openRouterResponse),
        ]);

        // ส่งประวัติจริงแบบที่ webhook ส่ง (ไม่ใช่ []) — ตัดประวัติตาม context_cleared_at
        $history ??= $this->historyFromDatabase();

        return app(SlipVerificationService::class)->verify(
            $this->bot,
            $this->conversation,
            $this->conversation->messages()->create([
                'sender' => 'user', 'type' => 'image', 'content' => '[รูปภาพ]',
                'media_url' => 'https://pub-xxx.r2.dev/line/1/slip.jpg',
            ]),
            'https://pub-xxx.r2.dev/line/1/slip.jpg',
            $history,
        );
    }

    /**
     * ประวัติ text ล่าสุดแบบเดียวกับ webhook (recentTextHistory) — ตัดตาม context_cleared_at
     *
     * @return list<array{sender: string, content: string, metadata: mixed}>
     */
    private function historyFromDatabase(int $limit = 15): array
    {
        $query = $this->conversation->messages()
            ->whereIn('sender', ['user', 'bot'])
            ->where('type', 'text');

        if ($this->conversation->context_cleared_at !== null) {
            $query->where('created_at', '>', $this->conversation->context_cleared_at);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')
            ->limit($limit)->get()
            ->reverse()->values()
            ->map(fn ($m) => ['sender' => $m->sender, 'content' => (string) $m->content, 'metadata' => $m->metadata])
            ->all();
    }

    // -------------------------------------------------------------------------
    // R1-1 — ใบที่จ่ายแล้วแต่ job ค้าง (แถว passed ไม่มีข้อความ "เงินเข้าแล้ว")
    // ต้องไม่ถูกจับซ้ำจากประวัติ / confirm-message / reconstructor
    // -------------------------------------------------------------------------

    public function test_orphan_paid_summary_is_not_rematched_from_history(): void
    {
        $this->seedSummary('Item A 1', 1100, now()->subMinutes(10)->format('Y-m-d H:i:s'));
        $this->addSlip($this->bot->id, $this->conversation->id, 'passed', now()->subMinutes(5)->format('Y-m-d H:i:s'));

        $result = $this->verifySlip(1100, 'TR-R1-H1');

        $this->assertSame('no_pending_order', $result->failReason,
            'an orphan paid row must stop automatic matching');
    }

    public function test_orphan_paid_order_is_not_rebuilt_from_confirm_message(): void
    {
        $this->addMessage($this->conversation->id, 'bot', '2026-11-15 09:00:00',
            'ยืนยันคำสั่งซื้อ'."\n".'1. G3D 2 ตัว รวม 1,100 บาท'."\n".'ถูกต้องไหมครับ พิมพ์ยืนยันได้เลย');
        $this->addSlip($this->bot->id, $this->conversation->id, 'passed', '2026-11-15 09:05:00');

        $result = $this->verifySlip(1100, 'TR-R1-H2');

        $this->assertSame('no_pending_order', $result->failReason,
            'an orphan paid row must stop the step-2 confirm rebuild');
    }

    public function test_orphan_paid_order_is_not_rebuilt_by_reconstructor(): void
    {
        ProductStock::create([
            'name' => 'Nolimit ส่วนตัว', 'slug' => 'nolimit-personal', 'aliases' => [],
            'in_stock' => true, 'display_order' => 1,
            'stock_code' => 'NLMP', 'delivery_method' => 'stock', 'price' => 1100,
        ]);
        config(['services.openrouter.api_key' => 'dummy-key']);
        $this->bot->update(['utility_model' => 'dummy/model']);
        $this->addMessage($this->conversation->id, 'user', '2026-11-15 09:00:00', 'ขอ Nolimit ส่วนตัว 2 ตัวครับ');
        $this->addMessage($this->conversation->id, 'bot', '2026-11-15 09:01:00', 'รับทราบครับ Nolimit ส่วนตัว 2 ตัวครับ');
        $this->addSlip($this->bot->id, $this->conversation->id, 'passed', '2026-11-15 09:05:00');

        $result = $this->verifySlip(2200, 'TR-R1-H3', null, '{"items":[{"slug":"nolimit-personal","qty":2}]}');

        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'openrouter.ai'),
            'an orphan paid row must stop the reconstructor before any model call');
        $this->assertSame('no_pending_order', $result->failReason);
    }

    public function test_new_summary_in_same_second_as_acknowledged_payment_is_found(): void
    {
        // ตรึงเวลา: ฉากนี้เกิด 2026-12-23 09:00 (วันที่เขียนเทสต์) หน้าต่าง
        // 7 วันของใบสรุปค้างวัดจาก now() — ถ้าไม่ตรึงเวลา เทสต์จะหมดอายุ
        // เมื่อเวลาจริงผ่าน 2026-12-30 09:00 (CI แดงบนโค้ดฐาน ไม่เกี่ยวกับ PR)
        // Laravel คืนเวลาจริงเองใน tearDown
        $this->travelTo('2026-12-23 09:00:00');

        // ทุกอย่างเกิดวินาทีเดียวกัน (อยู่ในหน้าต่าง 7 วัน) + ล้างบริบทที่วินาทีเดียวกัน
        $this->seedSummary('Item A 1', 1100, '2026-12-23 09:00:00');
        $this->addSlip($this->bot->id, $this->conversation->id, 'passed', '2026-12-23 09:00:00');
        $this->addMessage($this->conversation->id, 'bot', '2026-12-23 09:00:00',
            'เงินเข้าแล้ว 1,100 บาท ส่งใน 5-10 นาที');
        $this->seedSummary('Item B 2', 2500, '2026-12-23 09:00:00');
        $this->conversation->update(['context_cleared_at' => '2026-12-23 09:00:00']);
        $this->conversation->refresh();

        $result = $this->verifySlip(2500, 'TR-R1-H4');

        $this->assertTrue($result->passed,
            'a new summary created in the same second as an acknowledged payment must still be found');
        $this->assertSame(2500.0, $result->expectedAmount);
    }

    public function test_new_summary_after_orphan_payment_is_matched(): void
    {
        $this->seedSummary('Item A 1', 1100);
        $this->addSlip($this->bot->id, $this->conversation->id, 'passed', now()->subMinutes(5)->format('Y-m-d H:i:s'));
        // ใบสรุปใหม่หลังแถวค้าง = ออเดอร์ใหม่จริง ต้องจับได้
        $this->seedSummary('Item B 2', 2500, now()->subMinutes(2)->format('Y-m-d H:i:s'));

        $result = $this->verifySlip(2500, 'TR-R1-G1');

        $this->assertTrue($result->passed, 'a newer summary after the orphan row must still be matched');
        $this->assertSame(2500.0, $result->expectedAmount);
    }

    public function test_acknowledged_payment_keeps_earlier_chat_for_reconstructor(): void
    {
        ProductStock::create([
            'name' => 'Nolimit ส่วนตัว', 'slug' => 'nolimit-personal', 'aliases' => [],
            'in_stock' => true, 'display_order' => 1,
            'stock_code' => 'NLMP', 'delivery_method' => 'stock', 'price' => 1100,
        ]);
        config(['services.openrouter.api_key' => 'dummy-key']);
        $this->bot->update(['utility_model' => 'dummy/model']);
        $this->addMessage($this->conversation->id, 'user', '2026-11-15 09:00:00', 'ขอ Nolimit ส่วนตัว 2 ตัวครับ');
        $this->addSlip($this->bot->id, $this->conversation->id, 'passed', '2026-11-15 09:05:00');
        // มีข้อความ "เงินเข้าแล้ว" รองรับ = ปกติ → ประวัติเดิมต้องยังเห็นบทสนทนาก่อนจ่าย
        $this->addMessage($this->conversation->id, 'bot', '2026-11-15 09:06:00',
            'เงินเข้าแล้ว 2,200 บาท ส่งใน 5-10 นาที');

        $result = $this->verifySlip(2200, 'TR-R1-G2', null, '{"items":[{"slug":"nolimit-personal","qty":2}]}');

        $this->assertTrue($result->passed, 'an acknowledged payment must keep the earlier chat usable');
        Http::assertSent(function ($req) {
            $raw = (string) $req->body();
            $decoded = json_decode($raw, true);
            $body = is_array($decoded) ? (string) json_encode($decoded, JSON_UNESCAPED_UNICODE) : $raw;

            return str_contains($req->url(), 'openrouter.ai')
                && str_contains($body, 'ขอ Nolimit');
        });
    }
}
