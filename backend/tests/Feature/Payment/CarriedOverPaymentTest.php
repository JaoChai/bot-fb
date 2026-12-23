<?php

namespace Tests\Feature\Payment;

use App\Jobs\ReserveAccountStock;
use App\Models\Bot;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Message;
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

    private function verifySlip(float $amount, string $transRef)
    {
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
            'openrouter.ai/*' => Http::response(['choices' => []]),
        ]);

        return app(SlipVerificationService::class)->verify(
            $this->bot,
            $this->conversation,
            $this->conversation->messages()->create([
                'sender' => 'user', 'type' => 'image', 'content' => '[รูปภาพ]',
                'media_url' => 'https://pub-xxx.r2.dev/line/1/slip.jpg',
            ]),
            'https://pub-xxx.r2.dev/line/1/slip.jpg',
            [],
        );
    }
}
