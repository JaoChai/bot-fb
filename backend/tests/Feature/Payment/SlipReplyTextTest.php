<?php

namespace Tests\Feature\Payment;

use App\Jobs\ReserveAccountStock;
use App\Models\Bot;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Services\FlowPluginService;
use App\Services\OpenRouterService;
use App\Services\Payment\ManualPaymentConfirmService;
use App\Services\Payment\PaymentMessageDetector;
use App\Services\Payment\SlipReplyText;
use App\Services\Payment\SlipRetryService;
use App\Services\PaymentFlexService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * A2 + ส่วน A3: ข้อความสลิปตอนร้านปิด (นอกเวลา/วันปิด/วันหยุด) ต้องไม่พูดว่า
 * "ส่งใน 5-10 นาที" แต่ยังต้องถูกทุกด่านหลังบ้านอ่านได้เหมือนข้อความปกติ —
 * detector, Flex, order backfill และ flow plugin (การ์ดออเดอร์)
 */
class SlipReplyTextTest extends TestCase
{
    use RefreshDatabase;

    private Bot $closedBot;

    private Bot $openBot;

    private Conversation $closedConversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->closedBot = $this->makeBot(closed: true);
        $this->openBot = $this->makeBot(closed: false);

        $profile = CustomerProfile::factory()->create(['channel_type' => 'line']);
        $this->closedConversation = Conversation::factory()->create([
            'bot_id' => $this->closedBot->id,
            'customer_profile_id' => $profile->id,
            'channel_type' => 'line',
            'external_customer_id' => 'U-TEST-CLOSED-1',
            'is_handover' => false,
        ]);
    }

    public function test_closed_success_text_is_recognised_by_all_consumers(): void
    {
        $text = $this->closedSuccessText();

        // 1) SlipReplyText สร้างข้อความปิดร้านแทนที่ slip_success_message ที่บอทตั้งเอง
        $built = app(SlipReplyText::class)->success($this->closedBot, 1000.0, 'Item A 1');
        $this->assertStringContainsString('ร้านปิด', $built);
        $this->assertStringNotContainsString('5-10', $built);
        $this->assertStringContainsString('เงินเข้าแล้ว 1,000 บาท', $built);
        $this->assertStringContainsString('[ยืนยันชำระเงิน]', $built);

        // 2) detector จำและอ่านข้อความปิดร้านได้
        $detector = new PaymentMessageDetector;
        $this->assertTrue($detector->isVerifySuccessMessage($text));
        $data = $detector->parseVerifyData($text);
        $this->assertNotNull($data);
        $this->assertSame('1,000', $data['amount']);
        $this->assertStringContainsString('ร้านปิด', (string) $data['delivery']);
        $this->assertStringNotContainsString('5-10', (string) $data['delivery']);

        // 3) Flex ยังสร้างได้ และใน Flex ต้องมีคำว่าร้านปิด ไม่มี 5-10
        $converted = app(PaymentFlexService::class)->tryConvertToFlex($text, $this->closedConversation);
        $this->assertIsArray($converted);
        $json = (string) json_encode($converted, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('ร้านปิด', $json);
        $this->assertStringNotContainsString('5-10', $json);

        // 4) backfill สร้างออเดอร์จากข้อความปิดร้านได้
        $this->closedConversation->messages()->create([
            'sender' => 'bot',
            'type' => 'text',
            'content' => $text,
        ]);
        $this->artisan('orders:backfill-from-messages', ['--bot-id' => $this->closedBot->id])
            ->assertExitCode(0);
        $this->assertSame(
            1,
            Order::where('conversation_id', $this->closedConversation->id)->count(),
            'backfill must create exactly one order from the closed-hours success message',
        );

        // 5) flow plugin: ผ่าน keyword pre-filter และ AI ตัดสิน triggered → สร้างออเดอร์ได้
        Http::fake(['*' => Http::response(['ok' => true])]);
        [$bot, $conv, $botMsg] = $this->seedClosedPluginFixture();
        $this->fakeEvaluator('{"triggered": true, "variables": {"amount": "1,000"}}');
        app(FlowPluginService::class)->executePlugins($bot, $conv, $botMsg);
        $this->assertSame(
            1,
            Order::where('conversation_id', $conv->id)->count(),
            'the closed-hours text must still trigger the payment plugin and create an order',
        );
    }

    public function test_retry_passing_while_closed_uses_closed_text(): void
    {
        Bus::fake([ReserveAccountStock::class]);
        $this->fakeEasySlipPass();
        [$bot, $conv, $slipMessage] = $this->seedSlipScenario($this->closedBot);

        app(SlipRetryService::class)->retry($bot, $conv, $slipMessage, $slipMessage->media_url, 1);

        Http::assertSent(function ($request) {
            $body = $this->readableBody($request);

            return str_contains($request->url(), 'api.line.me')
                && str_contains($body, 'ร้านปิด')
                && ! str_contains($body, '5-10');
        });
    }

    public function test_retry_passing_after_opening_uses_normal_text(): void
    {
        Bus::fake([ReserveAccountStock::class]);
        $this->fakeEasySlipPass();
        [$bot, $conv, $slipMessage] = $this->seedSlipScenario($this->openBot);

        app(SlipRetryService::class)->retry($bot, $conv, $slipMessage, $slipMessage->media_url, 1);

        Http::assertSent(function ($request) {
            $body = $this->readableBody($request);

            return str_contains($request->url(), 'api.line.me')
                && str_contains($body, '5-10')
                && ! str_contains($body, 'ร้านปิด');
        });
    }

    public function test_retry_failing_while_closed_uses_closed_fail_text(): void
    {
        Bus::fake([ReserveAccountStock::class]);
        Http::fake([
            'api.easyslip.com/*' => Http::response(
                ['success' => false, 'error' => ['code' => 'SLIP_FAKE', 'message' => 'fake']], 404
            ),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        [$bot, $conv, $slipMessage] = $this->seedSlipScenario($this->closedBot);

        app(SlipRetryService::class)->retry($bot, $conv, $slipMessage, $slipMessage->media_url, 1);

        Http::assertSent(function ($request) {
            $body = $this->readableBody($request);

            return str_contains($request->url(), 'api.line.me')
                && str_contains($body, 'ร้านปิดทำการ')
                && str_contains($body, 'ทีมงานจะตรวจยอด');
        });
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org'));
    }

    /**
     * LINE/Flex bodies are JSON with unicode-escaped Thai; decode then re-encode
     * unescaped so assertions can match Thai words, falling back to the raw body.
     */
    private function readableBody($request): string
    {
        $raw = (string) $request->body();
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? (string) json_encode($decoded, JSON_UNESCAPED_UNICODE) : $raw;
    }

    public function test_manual_confirm_while_closed_uses_closed_text(): void
    {
        Bus::fake([ReserveAccountStock::class]);
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        [$bot, $conv] = $this->seedSummaryScenario($this->closedBot);

        ['message' => $botMessage] = app(ManualPaymentConfirmService::class)
            ->confirm($bot, $conv, null, $bot->user_id);

        $this->assertStringContainsString('ร้านปิด', $botMessage->content);
        $this->assertStringNotContainsString('5-10', $botMessage->content);
        $this->assertStringContainsString('เงินเข้าแล้ว 1,100 บาท', $botMessage->content);
    }

    // ─── fixtures ───────────────────────────────────────────

    private function makeBot(bool $closed): Bot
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
            'slip_success_message' => 'เงินเข้าแล้ว {amount} บาท ✅ ออเดอร์: {order_summary} ส่งใน 5-10 นาที ขอบคุณครับ [ยืนยันชำระเงิน]',
            'response_hours_enabled' => $closed,
            'response_hours' => $closed
                ? ['mon' => [], 'tue' => [], 'wed' => [], 'thu' => [], 'fri' => [], 'sat' => [], 'sun' => []]
                : null,
        ]);

        return $bot;
    }

    private function closedSuccessText(): string
    {
        return str_replace(
            ['{amount}', '{order_summary}'],
            ['1,000', 'Item A 1'],
            SlipReplyText::SUCCESS_CLOSED,
        );
    }

    /**
     * @return array{0: Bot, 1: Conversation, 2: Message}
     */
    private function seedSlipScenario(Bot $bot): array
    {
        $profile = CustomerProfile::factory()->create(['channel_type' => 'line']);
        $conv = Conversation::factory()->create([
            'bot_id' => $bot->id,
            'customer_profile_id' => $profile->id,
            'channel_type' => 'line',
            'external_customer_id' => 'U-TEST-'.($bot->is($this->closedBot) ? 'CLOSED' : 'OPEN').'-SLIP',
            'is_handover' => false,
        ]);
        $conv->messages()->create([
            'sender' => 'bot',
            'type' => 'text',
            'content' => "สรุปรายการ\n1. Nolimit ส่วนตัว = 1,100 บาท\nรวมยอดโอน: 1,100 บาท\nบัญชี 223-3-24880-3",
        ]);
        $slipMessage = $conv->messages()->create([
            'sender' => 'user',
            'type' => 'image',
            'content' => '[รูปภาพ]',
            'media_url' => 'https://pub-xxx.r2.dev/line/1/slip.jpg',
        ]);

        // Telegram alert plugin บน default flow (สำหรับ path แจ้งแอดมินเมื่อตรวจไม่ผ่าน)
        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งแอดมิน',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'tg-tok', 'chat_id' => '-100999'],
        ]);

        return [$bot->fresh(), $conv->fresh(), $slipMessage];
    }

    /**
     * @return array{0: Bot, 1: Conversation}
     */
    private function seedSummaryScenario(Bot $bot): array
    {
        $profile = CustomerProfile::factory()->create(['channel_type' => 'line']);
        $conv = Conversation::factory()->create([
            'bot_id' => $bot->id,
            'customer_profile_id' => $profile->id,
            'channel_type' => 'line',
            'external_customer_id' => 'U-TEST-'.($bot->is($this->closedBot) ? 'CLOSED' : 'OPEN').'-CONFIRM',
            'is_handover' => false,
        ]);
        $conv->messages()->create([
            'sender' => 'bot',
            'type' => 'text',
            'content' => "สรุปรายการ\n1. Nolimit ส่วนตัว = 1,100 บาท\nรวมยอดโอน: 1,100 บาท\nบัญชี 223-3-24880-3",
        ]);

        return [$bot->fresh(), $conv->fresh()];
    }

    /**
     * @return array{0: Bot, 1: Conversation, 2: Message}
     */
    private function seedClosedPluginFixture(): array
    {
        $flow = Flow::factory()->create(['bot_id' => $this->closedBot->id]);
        $this->closedBot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'order',
            'enabled' => true,
            'trigger_condition' => 'Triggered when the bot sent a successful payment confirmation message that contains all of: '
                .'"เงินเข้าแล้ว" with an amount and ✅, "ออเดอร์" with the item list, and "ส่งใน" with the delivery time. '
                .'Not triggered when the bot says it is still waiting for verification or only asks to confirm the price.',
            'config' => [
                'access_token' => 'tg-tok',
                'chat_id' => '-100999',
                'message_template' => 'ยอด {amount}',
                'trigger_keywords' => ['[ยืนยันชำระเงิน]'],
            ],
        ]);
        $botMsg = $this->closedConversation->messages()->create([
            'sender' => 'bot',
            'type' => 'text',
            'content' => $this->closedSuccessText(),
        ]);

        return [$this->closedBot->fresh(), $this->closedConversation->fresh(), $botMsg];
    }

    private function fakeEasySlipPass(): void
    {
        Http::fake([
            'api.easyslip.com/*' => Http::response([
                'success' => true,
                'data' => [
                    'amountInSlip' => 1100,
                    'rawSlip' => [
                        'transRef' => 'TR-TEST-1',
                        'amount' => ['amount' => 1100],
                        'receiver' => ['bank' => ['id' => '004'], 'account' => ['bank' => ['account' => 'xxx-x-x4880-x']]],
                    ],
                ],
                'message' => 'success',
            ]),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
    }

    private function fakeEvaluator(string $json): void
    {
        config(['services.openrouter.api_key' => 'dummy-key', 'rag.vip.enabled' => false]);
        $openRouter = Mockery::mock(OpenRouterService::class);
        $openRouter->shouldReceive('chat')->andReturn(['content' => $json]);
        $this->app->instance(OpenRouterService::class, $openRouter);
    }
}
