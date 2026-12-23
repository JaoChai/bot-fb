<?php

namespace Tests\Feature;

use App\Jobs\ProcessLINEWebhook;
use App\Jobs\RetrySlipVerification;
use App\Models\AccountDelivery;
use App\Models\Bot;
use App\Models\BotHoliday;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\Message;
use App\Models\Order;
use App\Models\ProductStock;
use App\Models\SlipVerification;
use App\Models\User;
use App\Services\Payment\SlipVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\InteractsWithStockPool;
use Tests\TestCase;

/**
 * A1/A3/A4/A9 (ฝั่งรูป): รูปที่ส่งตอนร้านปิดต้องถูกตรวจสลิปด้วย EasySlip ทันที —
 * ผ่านได้ออเดอร์เดียว จองของครั้งเดียว ของยังไม่ออกจนกว่าเจ้าของกด ลูกค้าไม่เห็นคำ
 * "5-10 นาที" ทุกผลตรวจไม่สำเร็จต้องมีการ์ดทีมหรือ retry รูปธรรมดาไม่แจ้งเรื่องเงิน
 * ห้อง handover และบอทปิดยังทำงานเหมือนเดิม
 */
class ClosedHoursSlipTest extends TestCase
{
    use InteractsWithStockPool;
    use RefreshDatabase;

    private Bot $bot;

    private Conversation $conversation;

    private int $summaryMessageId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'line_webhook.pipeline_enabled' => true,
            'line_webhook.pipeline_bot_ids' => ['26'],
            'webhook_pipeline_v2.enabled' => true,
            'circuit-breaker.enabled' => false,
            'delivery.enabled' => true,
            'delivery.pending_retry.enabled' => true,
        ]);

        Storage::fake(config('filesystems.default'));

        $user = User::factory()->owner()->create();
        $user->getOrCreateSettings()->update(['easyslip_api_token' => 'tok-123']);

        $this->bot = Bot::factory()->active()->line()->create([
            'id' => 26,
            'user_id' => $user->id,
            'channel_access_token' => 'test_access_token',
            'channel_secret' => 'test_secret',
            'auto_delivery_enabled' => true,
            'utility_model' => 'dummy/model',
            'primary_chat_model' => 'google/gemini-3.5-flash',
        ]);
        $this->seedAdminPlugin();
        $this->seedStockPoolFixture();

        $profile = CustomerProfile::factory()->create(['external_id' => 'U_closed_user', 'channel_type' => 'line']);
        $this->conversation = Conversation::factory()->create([
            'bot_id' => $this->bot->id,
            'customer_profile_id' => $profile->id,
            'external_customer_id' => 'U_closed_user',
            'channel_type' => 'line',
            'status' => 'active',
            'is_handover' => false,
            'last_message_at' => now(),
        ]);

        // ใบสรุปยอดค้างชำระ 1,500 — สลิปที่ถูกต้องต้องจับคู่ใบนี้
        // เวลาคงที่ก่อนเวลาทุกซีนาริโอ (ทุกซีนาริโอ freeze วันที่ 22 ธ.ค.) กัน dedup มองว่าบอทตอบแล้ว
        $summary = Message::factory()->create([
            'conversation_id' => $this->conversation->id,
            'sender' => 'bot',
            'type' => 'text',
            'content' => "สรุปรายการ\n1. Nolimit ส่วนตัว = 1,500 บาท\nรวมยอดโอน: 1,500 บาท\nโอนเข้าบัญชี 223-3-24880-3",
        ]);
        $summary->forceFill(['created_at' => '2026-12-22 21:30:00'])->save();
        $summary->refresh();
        $this->summaryMessageId = $summary->id;
    }

    /**
     * A1 — สลิปถูกต้องตอนปิดร้าน 3 แบบ (นอกเวลา/วันปิด/วันหยุด):
     * EasySlip 1 ครั้ง สลิปผ่าน 1 ออเดอร์ 1 จองของ 1 การ์ดทีมมี ลูกค้าไม่เห็น 5-10
     *
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('closed_scenario_provider')]
    public function test_closed_valid_slip_confirms_orders_and_reserves_once(string $scenario, array $settings): void
    {
        $this->applyScenario($scenario, $settings);

        $this->fakeHappyHttp();

        $this->runJob($this->imageEvent());

        $this->assertSame(1, $this->easyslipRequestCount(), 'exactly one EasySlip call');

        $this->assertSame(1, SlipVerification::where('conversation_id', $this->conversation->id)
            ->where('status', 'passed')->count(), 'exactly one passed slip row');
        $this->assertSame(1, Order::where('conversation_id', $this->conversation->id)->count(), 'exactly one order');
        $this->assertSame(1, AccountDelivery::where('conversation_id', $this->conversation->id)
            ->where('status', AccountDelivery::STATUS_RESERVED)->count(), 'exactly one reserved delivery');

        // การ์ดทีมถูกส่ง (ออเดอร์/การ์ดส่งของ)
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.telegram.org'));

        // ลูกค้าได้ข้อความเงินเข้า+ร้านปิด ไม่มีคำสัญญา 5-10 และไม่มีของออกเอง
        $lineBodies = $this->lineBodies();
        $this->assertTrue(collect($lineBodies)->contains(fn ($b) => str_contains($b, 'ร้านปิด')),
            'customer must see the closed-hours notice');
        $this->assertFalse(collect($lineBodies)->contains(fn ($b) => str_contains($b, '5-10')),
            'customer must never see the 5-10 promise while closed');
        $this->assertSame(0, Message::where('conversation_id', $this->conversation->id)
            ->where('sender', 'bot')
            ->where('content', 'like', '%ส่งบัญชี%')->count(), 'goods must not leave on their own');
    }

    public function test_same_slip_twice_while_closed_creates_one_order(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        $this->fakeHappyHttp();

        $this->runJob($this->imageEvent('img_closed_a', 'wh_closed_a'));
        $this->runJob($this->imageEvent('img_closed_b', 'wh_closed_b'));

        $this->assertSame(1, Order::where('conversation_id', $this->conversation->id)->count(),
            'the same slip must confirm one order only');
        $this->assertSame(1, SlipVerification::where('conversation_id', $this->conversation->id)
            ->where('status', 'passed')->count());
        $this->assertSame(1, AccountDelivery::where('conversation_id', $this->conversation->id)
            ->where('status', AccountDelivery::STATUS_RESERVED)->count());
    }

    /**
     * A3 — ทุกผลตรวจไม่สำเร็จตอนปิดร้านต้องไม่เงียบ: มีการ์ดทีมหรือ retry
     * และลูกค้าได้ข้อความตามตารางผลของแผน
     */
    #[DataProvider('closed_slip_problem_provider')]
    public function test_closed_slip_problem_is_never_silent(string $case, string $customerNeedle, bool $expectCard): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        $this->applyProblemCase($case);

        Http::fake($this->httpForCase($case));

        $this->runJob($this->imageEvent());

        if ($expectCard && $case !== 'exception') {
            Http::assertSent(fn ($req) => str_contains($req->url(), 'api.telegram.org')
                && str_contains($req->url(), 'sendMessage'));
        }

        if ($customerNeedle !== '') {
            $lineBodies = $this->lineBodies();
            $this->assertTrue(collect($lineBodies)->contains(fn ($b) => str_contains($b, $customerNeedle)),
                "customer must receive a reply containing [{$customerNeedle}]");
        }
    }

    public static function closed_slip_problem_provider(): array
    {
        return [
            '404_fake' => ['404_fake', 'ร้านปิดทำการ', true],
            '500' => ['500', 'ร้านปิดทำการ', true],
            'no_token' => ['no_token', 'ร้านปิดทำการ', true],
            'amount_mismatch' => ['amount_mismatch', 'ร้านปิดทำการ', true],
            '400_unreadable' => ['400_unreadable', 'ร้านปิดทำการ', true],
            'exception' => ['exception', '', true],
            'image_download_failed' => ['image_download_failed', 'โหลดรูป', true],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function httpForCase(string $case): array
    {
        $common = [
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response([], 500),
        ];

        return match ($case) {
            '404_fake' => ['api-data.line.me/*' => Http::response('fake-image-bytes', 200),
                'api.easyslip.com/*' => Http::response(
                    ['success' => false, 'error' => ['code' => 'SLIP_FAKE', 'message' => 'not found']], 404
                )] + $common,
            '500' => ['api-data.line.me/*' => Http::response('fake-image-bytes', 200),
                'api.easyslip.com/*' => Http::response(['message' => 'boom'], 500)] + $common,
            'no_token' => ['api-data.line.me/*' => Http::response('fake-image-bytes', 200),
                'api.easyslip.com/*' => Http::response(['message' => 'boom'], 500)] + $common,
            'amount_mismatch' => ['api-data.line.me/*' => Http::response('fake-image-bytes', 200),
                'api.easyslip.com/*' => Http::response([
                    'success' => true,
                    'data' => [
                        'amountInSlip' => 999,
                        'rawSlip' => [
                            'transRef' => 'TR-CLOSED-MISMATCH',
                            'amount' => ['amount' => 999],
                            'receiver' => ['bank' => ['id' => '004'], 'account' => ['bank' => ['account' => 'xxx-x-x4880-x']]],
                        ],
                    ],
                    'message' => 'success',
                ])] + $common,
            '400_unreadable' => ['api-data.line.me/*' => Http::response('fake-image-bytes', 200),
                'api.easyslip.com/*' => Http::response(
                    ['success' => false, 'error' => ['code' => 'INVALID_SLIP_IMAGE', 'message' => 'unreadable']], 400
                ),
                'openrouter.ai/*' => Http::response([
                    'choices' => [['message' => ['content' => '{"is_slip": true, "reply": ""}']]],
                ])] + $common,
            'exception' => ['api-data.line.me/*' => Http::response('fake-image-bytes', 200),
                'api.easyslip.com/*' => Http::response(['message' => 'unused'], 500)] + $common,
            'image_download_failed' => ['api-data.line.me/*' => Http::response('denied', 404),
                'api.easyslip.com/*' => Http::response(['message' => 'unused'], 500)] + $common,
            default => $common,
        };
    }

    public function test_closed_slip_pending_dispatches_retry_when_enabled(): void
    {
        Bus::fake([RetrySlipVerification::class]);
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response(
                ['success' => false, 'error' => ['code' => 'SLIP_PENDING', 'message' => 'pending']], 404
            ),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response([], 500),
        ]);

        $this->runJob($this->imageEvent());

        Bus::assertDispatched(RetrySlipVerification::class);
    }

    public function test_interrupted_slip_is_not_reverified(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response([], 500),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response([], 500),
        ]);

        // งานก่อนหน้าบันทึกแถวสลิปแล้วแต่พังก่อนตอบ (ค้างกลางทาง) — LINE ส่งซ้ำ event เดิม
        $userMessage = $this->conversation->messages()->create([
            'sender' => 'user', 'type' => 'image', 'content' => '[รูปภาพ]',
            'media_url' => 'https://pub-xxx.r2.dev/line/26/slip.jpg',
            'external_message_id' => 'img_closed_interrupted',
            'webhook_event_id' => 'wh_closed_interrupted',
        ]);
        SlipVerification::create([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'message_id' => $userMessage->id,
            'amount' => 1500,
            'status' => 'unreadable',
        ]);

        $this->runJob($this->imageEvent('img_closed_interrupted', 'wh_closed_interrupted'));

        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'api.easyslip.com'));
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.telegram.org'));
        $this->assertSame(0, Order::where('conversation_id', $this->conversation->id)->count(),
            'an interrupted slip must not confirm an order');
        $this->assertSame(1, Message::where('conversation_id', $this->conversation->id)
            ->where('metadata->slip_status', 'interrupted')->count(), 'one interrupted reply recorded');
    }

    public function test_closed_ordinary_image_gets_notice_only(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        config(['services.openrouter.api_key' => 'dummy-key', 'rag.vip.enabled' => false]);
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response(
                ['success' => false, 'error' => ['code' => 'INVALID_SLIP_IMAGE', 'message' => 'unreadable']], 400
            ),
            // ตัวคัดรูปตอบว่าไม่ใช่สลิป + ร่างคำตอบขาย (ต้องถูกทิ้ง ไม่ถึงลูกค้า)
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"is_slip": false, "reply": "รูปสวยครับ สนใจเพิ่มไหม"}']]],
            ]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->runJob($this->imageEvent());

        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'api.telegram.org'));
        $this->assertSame(0, $this->conversation->messages()->where('sender', 'bot')
            ->where('id', '!=', $this->summaryMessageId)->count(),
            'an ordinary image must get no bot reply while closed');
        $this->assertSame(0, SlipVerification::where('conversation_id', $this->conversation->id)->count());
        $lineBodies = $this->lineBodies();
        $this->assertTrue(collect($lineBodies)->contains(fn ($b) => str_contains($b, 'ปิดทำการ')),
            'the offline notice must still be sent');
        $this->assertFalse(collect($lineBodies)->contains(fn ($b) => str_contains($b, 'สนใจเพิ่มไหม')),
            'the drafted sales reply must never reach the customer');
    }

    /**
     * A9 — ห้อง handover และบอทปิด: ไม่ตรวจ ไม่แจ้ง เหมือนเดิม
     */
    #[DataProvider('handover_or_inactive_provider')]
    public function test_closed_image_in_handover_or_inactive_bot_is_not_checked(string $variant): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        if ($variant === 'handover') {
            $this->conversation->update(['is_handover' => true, 'status' => 'handover']);
        } else {
            $this->bot->update(['status' => 'inactive']);
            $this->bot->refresh();
        }

        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response([], 500),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response([], 500),
        ]);

        $this->runJob($this->imageEvent());

        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'api.easyslip.com'));
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'api.telegram.org'));
        $this->assertSame(0, SlipVerification::where('conversation_id', $this->conversation->id)->count());
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'sender' => 'user',
            'type' => 'image',
            'external_message_id' => 'img_closed_001',
        ]);
    }

    public static function handover_or_inactive_provider(): array
    {
        return [['handover'], ['inactive']];
    }

    // ─── fixtures ────────────────────────────────────────────

    public static function closed_scenario_provider(): array
    {
        return [
            'outside_hours' => ['outside_hours', []],
            'day_closed' => ['day_closed', []],
            'holiday' => ['holiday', ['holiday_message' => 'วันหยุดประจำปี ทีมงานพักผ่อนครับ']],
        ];
    }

    private function applyScenario(string $scenario, array $settings): void
    {
        if ($scenario === 'outside_hours') {
            // อังคาร 23:30 — นอกช่วง 08:00-23:00 ทุกวันทำการ
            Carbon::setTestNow('2026-12-22 23:30:00');
            BotSetting::create($this->closedSlotsSettings() + ['bot_id' => $this->bot->id,
                'slip_verification_enabled' => true,
                'slip_receiver_account' => '223-3-24880-3',
                'offline_message' => 'ขณะนี้ร้านปิดทำการแล้วครับ ร้านเปิด 8 โมงเช้าครับ']);

            return;
        }

        if ($scenario === 'day_closed') {
            Carbon::setTestNow('2026-12-22 10:00:00');
            BotSetting::create(['bot_id' => $this->bot->id,
                'slip_verification_enabled' => true,
                'slip_receiver_account' => '223-3-24880-3',
                'response_hours_enabled' => true,
                'offline_message' => 'ขณะนี้ร้านปิดทำการแล้วครับ ร้านเปิดพรุ่งนี้ครับ',
                // อังคารไม่มีในตาราง = วันปิด
                'response_hours' => ['mon' => [['start' => '08:00', 'end' => '23:00']],
                    'wed' => [['start' => '08:00', 'end' => '23:00']],
                    'thu' => [['start' => '08:00', 'end' => '23:00']],
                    'fri' => [['start' => '08:00', 'end' => '23:00']],
                    'sat' => [['start' => '08:00', 'end' => '23:00']],
                    'sun' => [['start' => '08:00', 'end' => '23:00']]]]);

            return;
        }

        // holiday — วันหยุดชนะทุกอย่าง
        Carbon::setTestNow('2026-12-22 10:00:00');
        BotSetting::create([
            'bot_id' => $this->bot->id,
            'slip_verification_enabled' => true,
            'slip_receiver_account' => '223-3-24880-3',
            'response_hours_enabled' => false,
        ]);
        BotHoliday::create([
            'bot_id' => $this->bot->id,
            'name' => 'วันหยุดทดสอบ',
            'start_date' => '2026-12-22',
            'end_date' => '2026-12-22',
            'message' => $settings['holiday_message'] ?? 'วันหยุดครับ',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function closedSlotsSettings(): array
    {
        return [
            'response_hours_enabled' => true,
            'response_hours' => [
                'mon' => [['start' => '08:00', 'end' => '23:00']],
                'tue' => [['start' => '08:00', 'end' => '23:00']],
                'wed' => [['start' => '08:00', 'end' => '23:00']],
                'thu' => [['start' => '08:00', 'end' => '23:00']],
                'fri' => [['start' => '08:00', 'end' => '23:00']],
                'sat' => [['start' => '08:00', 'end' => '23:00']],
            ],
        ];
    }

    private function applyProblemCase(string $case): void
    {
        if ($case === 'no_token') {
            $this->bot->user->getOrCreateSettings()->update(['easyslip_api_token' => null]);
        }

        if ($case === 'exception') {
            $mock = Mockery::mock(SlipVerificationService::class);
            $mock->shouldReceive('verify')->andThrow(new RuntimeException('verification crashed'));
            $mock->shouldReceive('notifyAdmin')->once();
            $this->app->instance(SlipVerificationService::class, $mock);
        }
    }

    private function fakeHappyHttp(): void
    {
        // flow plugin ออเดอร์: AI ตัดสิน triggered จากข้อความสำเร็จ (fake ผลประเมิน)
        config(['services.openrouter.api_key' => 'dummy-key', 'rag.vip.enabled' => false]);
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"triggered": true, "variables": {"amount": "1,500"}}']]],
            ]),
            'api.easyslip.com/*' => Http::response([
                'success' => true,
                'data' => [
                    'amountInSlip' => 1500,
                    'rawSlip' => [
                        'transRef' => 'TR-CLOSED-HAPPY',
                        'amount' => ['amount' => 1500],
                        'receiver' => ['bank' => ['id' => '004'], 'account' => ['bank' => ['account' => 'xxx-x-x4880-x']]],
                    ],
                ],
                'message' => 'success',
            ]),
        ]);
    }

    private function seedAdminPlugin(): void
    {
        $flow = Flow::factory()->create(['bot_id' => $this->bot->id]);
        $this->bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งแอดมิน',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'tg-tok', 'chat_id' => '-100999'],
        ]);
        $this->bot = $this->bot->fresh();
    }

    private function seedStockPoolFixture(): void
    {
        $this->setUpStockPool();
        $this->seedAvailable(1, 'NLMP');
        $this->seedAvailable(2, 'NLMP');
        ProductStock::create([
            'name' => 'Nolimit ส่วนตัว', 'slug' => 'nolimit-personal', 'aliases' => [],
            'in_stock' => true, 'display_order' => 1,
            'stock_code' => 'NLMP', 'delivery_method' => 'stock',
        ]);
    }

    private function imageEvent(string $messageId = 'img_closed_001', string $webhookId = 'wh_closed_001'): array
    {
        return [
            'type' => 'message',
            'replyToken' => 'reply_token_'.$webhookId,
            'source' => ['type' => 'user', 'userId' => 'U_closed_user'],
            'message' => ['id' => $messageId, 'type' => 'image'],
            'webhookEventId' => $webhookId,
            'deliveryContext' => ['isRedelivery' => false],
            'timestamp' => time() * 1000,
        ];
    }

    private function runJob(array $event): void
    {
        $job = new ProcessLINEWebhook($this->bot->fresh(), $event);
        app()->call([$job, 'handle']);
    }

    private function easyslipRequestCount(): int
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.easyslip.com'))
            ->count();
    }

    /**
     * @return list<string>
     */
    private function lineBodies(): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.line.me'))
            ->map(function ($pair) {
                $raw = (string) $pair[0]->body();
                $decoded = json_decode($raw, true);

                return is_array($decoded) ? (string) json_encode($decoded, JSON_UNESCAPED_UNICODE) : $raw;
            })
            ->all();
    }
}
