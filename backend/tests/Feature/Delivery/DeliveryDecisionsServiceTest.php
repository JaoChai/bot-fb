<?php

namespace Tests\Feature\Delivery;

use App\Models\AccountDelivery;
use App\Models\AccountDeliveryItem;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\SlipVerification;
use App\Models\User;
use App\Services\Delivery\AccountDeliveryService;
use App\Services\Delivery\DeliveryDecisionsService;
use App\Services\Delivery\StockPoolService;
use App\Services\LINEService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Support\InteractsWithStockPool;
use Tests\TestCase;

/**
 * ด่าน Decision ของระบบส่งของแทนคน — POST /api/v1/decisions ครั้งเดียวแบบ fail-closed
 * (veto-only: สั่งให้หยุดได้ สั่งให้ส่งเองไม่ได้) ตามแผน §1.2 ค
 */
class DeliveryDecisionsServiceTest extends TestCase
{
    use InteractsWithStockPool;
    use RefreshDatabase;

    private Bot $bot;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.openrouter.api_key' => 'test-openrouter-key']);
        config(['delivery.auto_send.decisions_model' => 'google/gemini-decision-2']);

        $user = User::factory()->owner()->create();
        $this->bot = Bot::factory()->create(['user_id' => $user->id, 'channel_type' => 'line']);
        $this->conversation = Conversation::factory()->line()->create(['bot_id' => $this->bot->id]);

        Message::create([
            'conversation_id' => $this->conversation->id, 'sender' => 'user', 'type' => 'text',
            'content' => 'อยากได้บัญชี Nolimit 1 ชิ้นครับ',
        ]);
        Message::create([
            'conversation_id' => $this->conversation->id, 'sender' => 'bot', 'type' => 'text',
            'content' => 'ยอดรวม 1100 บาท ครับ',
        ]);
    }

    /** งาน+สลิปใหม่ต่อเรียก (unique(slip_verification_id) ต่องาน — 1 สลิป = 1 งาน) */
    private function makeDelivery(): AccountDelivery
    {
        $slip = SlipVerification::create([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'trans_ref' => 'TXN-'.Str::random(8),
            'amount' => 1100,
            'status' => 'passed',
            'order_source' => 'summary',
        ]);

        $delivery = AccountDelivery::create([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'slip_verification_id' => $slip->id,
            'status' => AccountDelivery::STATUS_RESERVED,
            'amount' => 1100,
        ]);
        $delivery->items()->create([
            'product_name' => 'Nolimit ส่วนตัว',
            'kind' => AccountDeliveryItem::KIND_STOCK,
            'qty' => 1,
            'status' => AccountDeliveryItem::ST_RESERVED,
            'stock_item_id' => 4501,
        ]);

        return $delivery->fresh()->load('items', 'slipVerification', 'bot', 'conversation');
    }

    private function fakeApproving(): void
    {
        Http::fake([
            'openrouter.ai/api/v1/decisions' => Http::response([
                'answers' => [
                    'order_matches_chat' => ['type' => 'noul', 'noul' => 0.94],
                    'has_anomaly_or_hold_signal' => ['type' => 'noul', 'noul' => 0.05],
                    'multiple_orders_ambiguous' => ['type' => 'noul', 'noul' => 0.03],
                ],
                'model' => 'google/gemini-decision-2',
            ]),
        ]);
    }

    private function evaluate(AccountDelivery $delivery): array
    {
        return app(DeliveryDecisionsService::class)->evaluate($delivery);
    }

    // ── ทางผ่าน ─────────────────────────────────────────────────────────────

    public function test_approves_when_all_three_noul_scores_pass_thresholds_and_payload_has_no_credentials(): void
    {
        $this->fakeApproving();
        $delivery = $this->makeDelivery();

        $result = $this->evaluate($delivery);

        $this->assertTrue($result['approved']);
        $this->assertSame('ok', $result['reason']);
        $this->assertSame(0.94, $result['scores']['match']);
        $this->assertSame(0.05, $result['scores']['risk']);
        $this->assertSame(0.03, $result['scores']['ambiguous']);
        $this->assertSame('google/gemini-decision-2', $result['model']);
        $this->assertIsInt($result['latency_ms']);
        $this->assertGreaterThanOrEqual(0, $result['latency_ms']);

        // ตรวจ payload จริงที่ออกนอกระบบ (เกณฑ์ข้อ 8): ไม่มีข้อมูลลับ/บัญชีสินค้า/รูปสลิป
        Http::assertSentCount(1);
        $recorded = Http::recorded();
        [$request] = $recorded[0];
        $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('detail', $body);
        $this->assertStringNotContainsString('stock_item_id', $body);
        $this->assertStringNotContainsString('raw_response', $body);
        $this->assertStringNotContainsString('image_url', $body);
        $this->assertStringNotContainsString('4501', $body);           // stock_item_id ของสินค้า
        $this->assertStringNotContainsString('test-openrouter-key', $body);
        $this->assertDoesNotMatchRegularExpression('/[0-9]{10,}/', $body);   // เบอร์/เลขบัญชี
        $this->assertDoesNotMatchRegularExpression('/[\w.+-]+@[\w-]+\.[a-z]{2,}/i', $body); // อีเมล
        $this->assertDoesNotMatchRegularExpression('#https?://#i', $body);  // URL ใด ๆ

        // เนื้อหาที่ต้องมี: ข้อมูลการจ่ายแบบปิดบังแล้ว + แชทที่ผ่าน redactor
        $this->assertStringContainsString('payment_facts', $body);
        $this->assertStringContainsString('Nolimit ส่วนตัว', $body);
        $this->assertStringContainsString('1100', $body);
        $this->assertStringContainsString('C: อยากได้บัญชี Nolimit 1 ชิ้นครับ', $body);
        $this->assertStringContainsString('B: ยอดรวม 1100 บาท ครับ', $body);
    }

    public function test_payload_strips_stock_numbers_from_delivery_history_messages(): void
    {
        // จุดแก้ 2 ของใบสั่ง: recordConversationMessage เก็บ "✅ ส่งบัญชี ... แล้ว (#เลข)"
        // ลงประวัติแชท — ลูกค้าที่เคยซื้อจะมีบรรทัดนี้ใน recent_conversation
        // เลขสต็อกไม่มีประโยชน์ต่อโมเดลและผิดเกณฑ์ข้อ 8 เดิม จึงต้องถูกตัดออกเฉพาะ payload
        $this->setUpStockPool();
        $this->seedAvailable(10, 'NLMP', 'uid10|pass10|mail|2fa');
        app(StockPoolService::class)->reserveOne('NLMP', '1');

        $slip = SlipVerification::create([
            'bot_id' => $this->bot->id, 'conversation_id' => $this->conversation->id,
            'trans_ref' => 'TXN-'.Str::random(8), 'amount' => 1100,
            'status' => 'passed', 'order_source' => 'summary',
        ]);
        $delivery = AccountDelivery::create([
            'bot_id' => $this->bot->id, 'conversation_id' => $this->conversation->id,
            'slip_verification_id' => $slip->id, 'status' => AccountDelivery::STATUS_RESERVED,
            'amount' => 1100,
        ]);
        $delivery->items()->create([
            'product_name' => 'Nolimit ส่วนตัว', 'stock_code' => 'NLMP',
            'kind' => AccountDeliveryItem::KIND_STOCK, 'qty' => 1,
            'stock_item_id' => 10, 'status' => AccountDeliveryItem::ST_RESERVED,
        ]);

        // รัน deliver() จริงเพื่อให้ข้อความในแชทมาจาก recordConversationMessage เอง
        $this->mock(LINEService::class, function (MockInterface $mock) {
            $mock->shouldReceive('generateRetryKey')->andReturn('rk');
            $mock->shouldReceive('replyWithFallback')->once()->andReturn(['method' => 'push', 'success' => true]);
        });
        app(AccountDeliveryService::class)->deliver($delivery, 'บูม');

        // ข้อความในแชทต้องเก็บเลขไว้ (ห้ามแก้ข้อความในแชท) — ที่ตัดมีแต่ฝั่ง payload
        $msg = $this->conversation->messages()->latest('id')->first();
        $this->assertStringContainsString('(#10)', (string) $msg->content);

        $this->fakeApproving();
        $result = $this->evaluate($delivery->fresh()->load('items', 'slipVerification', 'conversation'));
        $this->assertTrue($result['approved']);

        // อ่าน payload จริง: เลขสต็อกหลุดออกไปไม่ได้ แต่ชื่อสินค้าต้องยังอยู่
        Http::assertSentCount(1);
        [$request] = Http::recorded()[0];
        $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Nolimit ส่วนตัว', $body);
        $this->assertStringNotContainsString('#10', $body);
        $this->assertStringNotContainsString('(#', $body);
    }

    // ── เกณฑ์คะแนน (veto-only) ─────────────────────────────────────────────

    public function test_rejects_on_low_match_or_high_risk_or_ambiguous_scores(): void
    {
        $cases = [
            ['match' => 0.5, 'risk' => 0.05, 'ambiguous' => 0.03, 'reason' => 'decision_low_match'],
            ['match' => 0.94, 'risk' => 0.9, 'ambiguous' => 0.03, 'reason' => 'decision_risk_flag'],
            ['match' => 0.94, 'risk' => 0.05, 'ambiguous' => 0.9, 'reason' => 'decision_ambiguous'],
            // ขอบล่าง: match ต้อง >= 0.85, risk/ambiguous ต้อง < 0.25
            ['match' => 0.84, 'risk' => 0.05, 'ambiguous' => 0.03, 'reason' => 'decision_low_match'],
            ['match' => 0.94, 'risk' => 0.25, 'ambiguous' => 0.03, 'reason' => 'decision_risk_flag'],
            ['match' => 0.94, 'risk' => 0.05, 'ambiguous' => 0.25, 'reason' => 'decision_ambiguous'],
        ];

        // Http::fake ของ Laravel เวอร์ชันนี้ "ซ้อน" คอลแบ็ก (ตัวที่เพิ่มก่อนและจับ URL
        // ตรงก่อนชนะ) — ห้ามเรียกซ้ำในลูป ใช้ตัวแปรอ้างอิงสลับคำตอบแทน
        $case = null;
        Http::fake([
            'openrouter.ai/api/v1/decisions' => function () use (&$case) {
                return Http::response([
                    'answers' => [
                        'order_matches_chat' => ['type' => 'noul', 'noul' => $case['match']],
                        'has_anomaly_or_hold_signal' => ['type' => 'noul', 'noul' => $case['risk']],
                        'multiple_orders_ambiguous' => ['type' => 'noul', 'noul' => $case['ambiguous']],
                    ],
                ]);
            },
        ]);

        foreach ($cases as $case) {
            $result = $this->evaluate($this->makeDelivery());

            $this->assertFalse($result['approved'], "คะแนน {$case['match']}/{$case['risk']}/{$case['ambiguous']} ต้องไม่ผ่าน");
            $this->assertSame($case['reason'], $result['reason']);
        }
    }

    public function test_exact_thresholds_pass(): void
    {
        // match = 0.85 (>= ผ่าน), risk = 0.24, ambiguous = 0.24 (< 0.25 ผ่าน)
        Http::fake([
            'openrouter.ai/api/v1/decisions' => Http::response([
                'answers' => [
                    'order_matches_chat' => ['type' => 'noul', 'noul' => 0.85],
                    'has_anomaly_or_hold_signal' => ['type' => 'noul', 'noul' => 0.24],
                    'multiple_orders_ambiguous' => ['type' => 'noul', 'noul' => 0.24],
                ],
            ]),
        ]);

        $result = $this->evaluate($this->makeDelivery());

        $this->assertTrue($result['approved']);
    }

    // ── fail-closed: แชทมีข้อมูลลับ → หยุดก่อนยิง ──────────────────────────

    public function test_fails_closed_when_chat_contains_account_data_without_calling_http(): void
    {
        Http::fake();
        Message::create([
            'conversation_id' => $this->conversation->id, 'sender' => 'user', 'type' => 'text',
            'content' => 'รหัสผ่าน: Secret123456',
        ]);

        $result = $this->evaluate($this->makeDelivery());

        $this->assertFalse($result['approved']);
        $this->assertSame('decision_unsafe_context', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_fails_closed_when_conversation_has_no_text_messages(): void
    {
        Http::fake();
        Message::query()->delete();

        $result = $this->evaluate($this->makeDelivery());

        $this->assertFalse($result['approved']);
        $this->assertSame('decision_unsafe_context', $result['reason']);
        Http::assertNothingSent();
    }

    // ── fail-closed: ตอบพัง/ช้า/เพี้ยน — ไม่ส่งซ้ำ (1 request) ───────────────

    public function test_fails_closed_on_timeout_http_500_invalid_json_string_score_out_of_range_or_refusal(): void
    {
        $cases = [
            'timeout' => [fn () => throw new ConnectionException('timed out'), 'decision_connection'],
            'http_500' => [fn () => Http::response('server error', 500), 'decision_http_error'],
            'invalid_json' => [fn () => Http::response('not-json', 200), 'decision_invalid_response'],
            'string_score' => [fn () => Http::response(['answers' => [
                'order_matches_chat' => ['type' => 'noul', 'noul' => '0.94'],
                'has_anomaly_or_hold_signal' => ['type' => 'noul', 'noul' => 0.05],
                'multiple_orders_ambiguous' => ['type' => 'noul', 'noul' => 0.03],
            ]]), 'decision_invalid_response'],
            'out_of_range' => [fn () => Http::response(['answers' => [
                'order_matches_chat' => ['type' => 'noul', 'noul' => 1.5],
                'has_anomaly_or_hold_signal' => ['type' => 'noul', 'noul' => 0.05],
                'multiple_orders_ambiguous' => ['type' => 'noul', 'noul' => 0.03],
            ]]), 'decision_invalid_response'],
            'refusal' => [fn () => Http::response(['answers' => [
                'order_matches_chat' => ['type' => 'refusal'],
                'has_anomaly_or_hold_signal' => ['type' => 'noul', 'noul' => 0.05],
                'multiple_orders_ambiguous' => ['type' => 'noul', 'noul' => 0.03],
            ]]), 'decision_invalid_response'],
            'missing_answer' => [fn () => Http::response(['answers' => []]), 'decision_invalid_response'],
        ];

        // Http::fake ซ้อนคอลแบ็ก (ตัวแรก Winner) — ยิงครั้งเดียวแล้วสลับคำตอบแทนด้วยตัวแปรอ้างอิง
        $fake = null;
        Http::fake([
            'openrouter.ai/api/v1/decisions' => function () use (&$fake) {
                return $fake();
            },
        ]);

        foreach ($cases as $name => [$fake, $reason]) {
            $result = $this->evaluate($this->makeDelivery());

            $this->assertFalse($result['approved'], "เคส {$name} ต้องไม่ผ่าน");
            $this->assertSame($reason, $result['reason'], "เคส {$name} reason ต้องเป็น {$reason}");
            $this->assertNull($result['scores']['match']);
        }
    }

    public function test_failure_log_has_only_delivery_id_and_reason(): void
    {
        Http::fake(['openrouter.ai/api/v1/decisions' => fn () => Http::response('server error', 500)]);
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'Delivery: decisions call failed'
                    && count($context) === 2
                    && isset($context['delivery_id'])
                    && isset($context['reason']);
            });

        $this->evaluate($this->makeDelivery());
    }

    // ── fail-closed: ยังไม่ได้ตั้งค่า ────────────────────────────────────────

    public function test_fails_closed_when_openrouter_key_missing_or_non_decisions_model(): void
    {
        Http::fake();

        config(['services.openrouter.api_key' => '']);
        $result = $this->evaluate($this->makeDelivery());
        $this->assertFalse($result['approved']);
        $this->assertSame('decision_not_configured', $result['reason']);

        config(['services.openrouter.api_key' => 'test-openrouter-key']);
        config(['delivery.auto_send.decisions_model' => 'google/gemini-2.5-flash']);
        $result = $this->evaluate($this->makeDelivery());
        $this->assertFalse($result['approved']);
        $this->assertSame('decision_not_configured', $result['reason']);

        Http::assertNothingSent();
    }
}
