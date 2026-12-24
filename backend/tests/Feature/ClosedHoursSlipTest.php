<?php

namespace Tests\Feature;

use App\Jobs\ProcessAggregatedMessages;
use App\Jobs\ProcessLINEWebhook;
use App\Jobs\RetrySlipVerification;
use App\Models\AccountDelivery;
use App\Models\Bot;
use App\Models\BotHoliday;
use App\Models\BotHolidayNotification;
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
use App\Services\FollowUp\FollowUpEligibility;
use App\Services\FollowUp\FollowUpSalesProjector;
use App\Services\Payment\ManualPaymentConfirmService;
use App\Services\Payment\SlipRetryService;
use App\Services\Payment\SlipVerificationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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

        // มีผลสลิปแล้ว: ข้อความปิดร้าน/วันหยุดต่อท้ายด้วย push (reply token ใช้ไปกับผลสลิปแล้ว)
        // needle ตามซีนาริโอ: วันหยุด = ข้อความวันหยุด, นอกเวลา/วันปิด = offline_message
        $noticeNeedle = trim(json_encode($scenario === 'holiday' ? 'ทีมงานพักผ่อนครับ' : 'ปิดทำการ'), '"');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.line.me')
            && str_contains($req->url(), '/bot/message/push')
            && str_contains($req->body(), $noticeNeedle));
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

    // -------------------------------------------------------------------------
    // R1-1 — ใบที่จ่ายแล้วแต่ job ค้างกลางทาง (แถว passed/manual_confirmed ไม่มี
    // ข้อความ "เงินเข้าแล้ว" รองรับ) ต้องไม่ถูกจับซ้ำจากประวัติ (A8)
    // -------------------------------------------------------------------------

    private function addOrphanPaidRow(string $createdAt, float $amount = 1500): int
    {
        $row = SlipVerification::create([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'message_id' => null,
            'trans_ref' => null,
            'amount' => $amount,
            'receiver_account' => '223-3-24880-3',
            'status' => 'passed',
        ]);

        // created_at ไม่อยู่ใน fillable — forceFill เพื่อย้อนเวลา
        $row->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
        $row->refresh();

        return $row->id;
    }

    private function fakeOrphanEasySlipSuccess(string $transRef, float $amount = 1500): void
    {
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
                    'amountInSlip' => $amount,
                    'rawSlip' => [
                        'transRef' => $transRef,
                        'amount' => ['amount' => $amount],
                        'receiver' => ['bank' => ['id' => '004'], 'account' => ['bank' => ['account' => 'xxx-x-x4880-x']]],
                    ],
                ],
                'message' => 'success',
            ]),
        ]);
    }

    /**
     * ใบสรุป + แถว passed ไม่มีข้อความ "เงินเข้าแล้ว" รองรับ → สลิปใบที่สอง (ธุรกรรมใหม่)
     * ยอดเท่ากันต้องไม่ผ่านซ้ำ: แถวใหม่ no_pending_order, Order 0, จอง 0, มีการ์ดทีม
     *
     * @dataProvider orphan_webhook_provider
     *
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('orphan_webhook_provider')]
    public function test_orphan_paid_summary_is_not_rematched_by_webhook(string $scenario, array $settings): void
    {
        $this->applyScenario($scenario, $settings);
        $this->addOrphanPaidRow(now()->subMinutes(5)->format('Y-m-d H:i:s'));
        $this->fakeOrphanEasySlipSuccess('TR-ORPHAN-WEB');

        $this->runJob($this->imageEvent());

        $this->assertSame(1, $this->easyslipRequestCount(), 'exactly one EasySlip call');
        $this->assertSame(1, SlipVerification::where('conversation_id', $this->conversation->id)
            ->where('status', 'passed')->count(), 'only the orphan passed row remains');
        $this->assertSame(1, SlipVerification::where('conversation_id', $this->conversation->id)
            ->where('status', 'no_pending_order')->count(), 'second slip must end no_pending_order');
        $this->assertSame(0, Order::where('conversation_id', $this->conversation->id)->count(),
            'orphan paid summary must not create a second order');
        $this->assertSame(0, AccountDelivery::where('conversation_id', $this->conversation->id)->count(),
            'orphan paid summary must not reserve stock again');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.telegram.org'));
    }

    public static function orphan_webhook_provider(): array
    {
        return [
            'open_hours' => ['open_hours', []],
            'closed' => ['outside_hours', []],
        ];
    }

    public function test_orphan_paid_summary_is_not_rematched_by_retry(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        $image = $this->conversation->messages()->create([
            'sender' => 'user', 'type' => 'image', 'content' => '[รูปภาพ]',
            'media_url' => 'https://pub-xxx.r2.dev/line/26/retry-slip.jpg',
        ]);
        $this->addOrphanPaidRow(now()->subMinutes(5)->format('Y-m-d H:i:s'));
        $this->fakeOrphanEasySlipSuccess('TR-ORPHAN-RETRY');

        app(SlipRetryService::class)->retry($this->bot->fresh(), $this->conversation->fresh(), $image, $image->media_url, 1);

        $this->assertSame(1, SlipVerification::where('conversation_id', $this->conversation->id)
            ->where('status', 'passed')->count(), 'only the orphan passed row remains');
        $this->assertSame(1, SlipVerification::where('conversation_id', $this->conversation->id)
            ->where('status', 'no_pending_order')->count(), 'retry must end no_pending_order');
        $this->assertSame(0, Order::where('conversation_id', $this->conversation->id)->count());
        $this->assertSame(0, AccountDelivery::where('conversation_id', $this->conversation->id)->count());
        $lineBodies = $this->lineBodies();
        $this->assertTrue(collect($lineBodies)->contains(fn ($b) => str_contains($b, 'ร้านปิดทำการ')),
            'customer must receive the fail text');
    }

    /**
     * R3-2: ปลั๊กอินตั้ง keyword แบบจริง (trigger_keywords = คำยืนยันชำระเงิน) — สลิปใหม่
     * ที่ไม่ผ่านจับคู่ (ใบจ่ายแล้วไม่มีข้อความสำเร็จ) ส่งคำตอบไม่มีคำใน keywords
     * → ตัดที่ keyword filter ก่อนเรียก AI → ไม่มีคำขอ AI, Order/จองคงเดิม ไม่ซ้ำ
     *
     * @dataProvider orphan_webhook_provider
     *
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('orphan_webhook_provider')]
    public function test_real_keyword_plugin_cuts_ai_for_failed_slip_and_keeps_one_order(string $scenario, array $settings): void
    {
        $this->applyScenario($scenario, $settings);

        // ปลั๊กอินแบบจริง: telegram + AI evaluator + trigger_keywords (Task 0b)
        $plugin = FlowPlugin::query()->firstOrFail();
        $config = $plugin->config;
        $config['trigger_keywords'] = ['[ยืนยันชำระเงิน]'];
        $plugin->update(['config' => $config]);

        // ใบจ่ายแล้วแต่ไม่มีข้อความสำเร็จ (A8) + Order 1 + จอง 1 อยู่ก่อนแล้ว
        $orphanRowId = $this->addOrphanPaidRow(now()->subMinutes(5)->format('Y-m-d H:i:s'));
        Order::factory()->create([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'total_amount' => 1500,
        ]);
        AccountDelivery::create([
            'bot_id' => $this->bot->id, 'conversation_id' => $this->conversation->id,
            'slip_verification_id' => $orphanRowId,
            'status' => AccountDelivery::STATUS_RESERVED, 'amount' => 1500,
        ]);

        // AI จำลองตอบ triggered=true — ถ้าเส้นทางถึง AI จริงต้องสร้างออเดอร์ซ้ำทันที
        config(['services.openrouter.api_key' => 'dummy-key', 'rag.vip.enabled' => false]);
        $this->bot->update(['utility_model' => 'dummy/model']);
        $this->fakeOrphanEasySlipSuccess('TR-R3-KEYWORD');

        $this->runJob($this->imageEvent());

        $this->assertSame(1, SlipVerification::where('conversation_id', $this->conversation->id)
            ->where('status', 'no_pending_order')->count(), 'new slip must end no_pending_order');
        $this->assertSame(1, Order::where('conversation_id', $this->conversation->id)->count(),
            'failed slip must not create a second order');
        $this->assertSame(1, AccountDelivery::where('conversation_id', $this->conversation->id)
            ->where('status', AccountDelivery::STATUS_RESERVED)->count(),
            'failed slip must not reserve again');
        // "ไม่มีคำขอ AI" = ไม่มีคำขอ chat (evaluator) — GET /v1/models เป็นการแก้ชื่อโมเดลปกติ ไม่ใช่คำขอ LLM
        $aiCalls = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'chat/completions'))->count();
        $this->assertSame(0, $aiCalls,
            'keyword filter must cut before the AI call for a reply without the keyword');
    }

    public function test_manual_confirm_recovers_orphan_payment_after_context_clear(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        $this->addOrphanPaidRow(now()->subSeconds(180)->format('Y-m-d H:i:s'));
        $this->conversation->update(['context_cleared_at' => now()]);
        $this->conversation->refresh();

        // เจ้าของกดยืนยันมือ = ด่านคน → กู้ใบค้างกลางทางได้ (evaluator ยังทำงานตามปกติ)
        config(['services.openrouter.api_key' => 'dummy-key', 'rag.vip.enabled' => false]);
        $this->bot->update(['utility_model' => 'dummy/model']);
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"triggered": true, "variables": {"amount": "1,100"}}']]],
            ]),
        ]);

        app(ManualPaymentConfirmService::class)->confirm($this->bot->fresh(), $this->conversation->fresh(), null, 1);

        $this->assertSame(1, Order::where('conversation_id', $this->conversation->id)->count(),
            'manual confirm must recover the orphan payment');
        $this->assertSame(1, AccountDelivery::where('conversation_id', $this->conversation->id)
            ->where('status', AccountDelivery::STATUS_RESERVED)->count());

        // รูปใบที่สอง (ธุรกรรมใหม่ ยอดเท่ากัน): no_pending_order + evaluator ตัดสินไม่ trigger
        $this->fakeOrphanEasySlipSuccess('TR-ORPHAN-AFTER-CONFIRM');
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response([
                'success' => true,
                'data' => [
                    'amountInSlip' => 1500,
                    'rawSlip' => [
                        'transRef' => 'TR-ORPHAN-AFTER-CONFIRM',
                        'amount' => ['amount' => 1500],
                        'receiver' => ['bank' => ['id' => '004'], 'account' => ['bank' => ['account' => 'xxx-x-x4880-x']]],
                    ],
                ],
                'message' => 'success',
            ]),
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"triggered": false, "variables": {}}']]],
            ]),
        ]);
        $this->runJob($this->imageEvent());

        $this->assertSame(1, Order::where('conversation_id', $this->conversation->id)->count(),
            'second image must not create another order');
        $this->assertSame(1, AccountDelivery::where('conversation_id', $this->conversation->id)
            ->where('status', AccountDelivery::STATUS_RESERVED)->count(),
            'second image must not reserve again');
    }

    public function test_manual_confirm_recovers_orphan_payment_once(): void
    {
        $this->applyScenario('open_hours', []);
        $this->addOrphanPaidRow(now()->subSeconds(180)->format('Y-m-d H:i:s'));
        config(['services.openrouter.api_key' => 'dummy-key', 'rag.vip.enabled' => false]);
        $this->bot->update(['utility_model' => 'dummy/model']);
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"triggered": true, "variables": {"amount": "1,100"}}']]],
            ]),
        ]);

        app(ManualPaymentConfirmService::class)->confirm($this->bot->fresh(), $this->conversation->fresh(), null, 1);
        $this->fakeOrphanEasySlipSuccess('TR-ORPHAN-ONCE');
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response([
                'success' => true,
                'data' => [
                    'amountInSlip' => 1500,
                    'rawSlip' => [
                        'transRef' => 'TR-ORPHAN-ONCE',
                        'amount' => ['amount' => 1500],
                        'receiver' => ['bank' => ['id' => '004'], 'account' => ['bank' => ['account' => 'xxx-x-x4880-x']]],
                    ],
                ],
                'message' => 'success',
            ]),
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"triggered": false, "variables": {}}']]],
            ]),
        ]);
        $this->runJob($this->imageEvent());

        $this->assertSame(1, Order::where('conversation_id', $this->conversation->id)->count());
        $this->assertSame(1, AccountDelivery::where('conversation_id', $this->conversation->id)->count());
    }

    public function test_unreadable_second_image_after_orphan_payment_still_alerts(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        $this->addOrphanPaidRow(now()->subMinutes(5)->format('Y-m-d H:i:s'));
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response(
                ['success' => false, 'error' => ['code' => 'INVALID_SLIP_IMAGE', 'message' => 'unreadable']], 400
            ),
            // ตัวคัดยืนยันว่าเป็นสลิป (อ่านไม่ออก) → ต้องแจ้งทีมตามเดิม สาขา 400 ห้ามตัดประวัติ
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"is_slip": true, "reply": ""}']]],
            ]),
        ]);

        $this->runJob($this->imageEvent());

        $this->assertSame(1, SlipVerification::where('conversation_id', $this->conversation->id)
            ->where('status', 'unreadable')->count(), 'unreadable second image must still be recorded');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.telegram.org'));
    }

    // -------------------------------------------------------------------------
    // A5/A6/A9 — ข้อความตอนปิดร้าน: บันทึกทุกห้อง ไม่มี AI ตอบ "โอนแล้ว" แจ้งทีม
    // -------------------------------------------------------------------------

    public function test_closed_text_is_saved_once_across_redelivery_and_gets_no_ai_reply(): void
    {
        Queue::fake([ProcessAggregatedMessages::class]);
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response([], 500),
            'openrouter.ai/*' => Http::response([], 500),
        ]);

        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_a1', 'wh_txt_a1'));
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_a1', 'wh_txt_a1'));

        $this->assertSame(1, Message::where('conversation_id', $this->conversation->id)
            ->where('sender', 'user')->where('content', 'โอนแล้วครับ')->count(),
            'the closed-hours text must be saved exactly once across redelivery');
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'openrouter.ai'),
            'no AI reply for a closed-hours text');
        Queue::assertNotPushed(ProcessAggregatedMessages::class);

        // ข้อความปิดร้านยังส่งหาลูกค้าเหมือนเดิม + มีการ์ดแจ้งทีม 1 ใบ (มียอดค้าง)
        $lineBodies = $this->lineBodies();
        $this->assertTrue(collect($lineBodies)->contains(fn ($b) => str_contains($b, 'ปิดทำการ')));
        $this->assertSame(1, $this->telegramClaimCardCount());
    }

    public function test_holiday_notice_once_per_customer(): void
    {
        $this->applyScenario('holiday', ['holiday_message' => 'วันหยุดประจำปี ทีมงานพักผ่อนครับ']);
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->runJob($this->textEvent('สวัสดีครับ', 'U_closed_user', 'txt_h1', 'wh_txt_h1'));
        $this->runJob($this->textEvent('สวัสดีครับ', 'U_closed_user', 'txt_h2', 'wh_txt_h2'));

        $holidayNeedle = trim(json_encode('ทีมงานพักผ่อนครับ'), '"');
        $holidayPushes = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.line.me'))
            ->filter(fn ($pair) => str_contains($pair[0]->body(), $holidayNeedle));
        $this->assertSame(1, $holidayPushes->count(),
            'the holiday notice must be sent once per customer per holiday');
        $this->assertSame(1, BotHolidayNotification::where('bot_id', $this->bot->id)->count());
    }

    public function test_new_customer_at_night_still_gets_offline_message_when_bot_auto_handover(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        $this->bot->update(['auto_handover' => true]);
        $this->bot->refresh();
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->runJob($this->textEvent('สอบถามครับ', 'U_new_night_user', 'txt_n1', 'wh_txt_n1'));

        $this->assertDatabaseHas('messages', [
            'sender' => 'user',
            'content' => 'สอบถามครับ',
            'external_message_id' => 'txt_n1',
        ]);
        $lineBodies = $this->lineBodies();
        $this->assertTrue(collect($lineBodies)->contains(fn ($b) => str_contains($b, 'ปิดทำการ')),
            'a brand-new night customer must still receive the offline notice');
    }

    public function test_claim_alerts_once_per_unpaid_summary(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_c1', 'wh_txt_c1'));
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_c2', 'wh_txt_c2'));
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_c3', 'wh_txt_c3'));
        $this->assertSame(1, $this->telegramClaimCardCount(),
            'three claims on the same unpaid summary must alert exactly once');

        // ใบสรุปใหม่ (ยอดต่าง) → การ์ดใหม่ได้อีก 1 ใบ
        $summary = Message::factory()->create([
            'conversation_id' => $this->conversation->id,
            'sender' => 'bot',
            'type' => 'text',
            'content' => "สรุปรายการ\n1. Nolimit ส่วนตัว = 2,000 บาท\nรวมยอดโอน: 2,000 บาท\nโอนเข้าบัญชี 223-3-24880-3",
        ]);
        $summary->forceFill(['created_at' => '2026-12-22 23:20:00'])->save();

        $this->runJob($this->textEvent('โอนแล้วครับรอบใหม่', 'U_closed_user', 'txt_c4', 'wh_txt_c4'));
        $this->assertSame(2, $this->telegramClaimCardCount(),
            'a new unpaid summary may trigger one more alert');
    }

    public function test_claim_without_unpaid_summary_is_silent(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        // ลูกค้าใหม่ ไม่มีใบสรุปค้าง → เงียบ ไม่มีการ์ด
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_no_summary_user', 'txt_s1', 'wh_txt_s1'));

        $this->assertSame(0, $this->telegramClaimCardCount());
        $this->assertDatabaseHas('messages', [
            'sender' => 'user',
            'content' => 'โอนแล้วครับ',
            'external_message_id' => 'txt_s1',
        ]);
    }

    /**
     * @dataProvider handover_or_inactive_provider
     */
    #[DataProvider('handover_or_inactive_provider')]
    public function test_closed_claim_in_handover_or_inactive_is_saved_without_alert(string $variant): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        if ($variant === 'handover') {
            $this->conversation->update(['is_handover' => true, 'status' => 'handover']);
        } else {
            $this->bot->update(['status' => 'inactive']);
            $this->bot->refresh();
        }
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_g1', 'wh_txt_g1'));

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'sender' => 'user',
            'content' => 'โอนแล้วครับ',
        ]);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'api.telegram.org'));
        $message = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_g1')->first();
        $this->assertArrayNotHasKey('payment_claim', $message->metadata ?? [],
            'handover/inactive rooms must not raise payment claims');
    }

    // -------------------------------------------------------------------------
    // รีวิว PM 24 ธ.ค. — detector ต้องถูกเรียกจริงทางข้อความ, ไม่เรียก AI,
    // ข้อความปิดร้านใช้ reply (ฟรี) เมื่อยังไม่มีคำตอบ, catch ติด payment_claim (A10)
    // -------------------------------------------------------------------------

    /**
     * มีใบสรุปค้างแต่พิมพ์ข้อความทั่วไป/คำถาม/คำปฏิเสธ → ไม่มีการ์ด ไม่มี payment_claim
     *
     * @dataProvider non_claim_texts_provider
     */
    #[DataProvider('non_claim_texts_provider')]
    public function test_non_claim_texts_get_no_card_and_no_claim(string $text): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->runJob($this->textEvent($text, 'U_closed_user', 'txt_nc1', 'wh_txt_nc1'));

        $this->assertSame(0, $this->telegramClaimCardCount(), "no claim card for [{$text}]");
        $message = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_nc1')->first();
        $this->assertArrayNotHasKey('payment_claim', $message->metadata ?? [],
            "no payment_claim for [{$text}]");
    }

    public static function non_claim_texts_provider(): array
    {
        return [
            'question' => ['ราคาเท่าไหร่ครับ'],
            'denial' => ['ยังไม่ได้โอนครับ'],
            'thanks' => ['ขอบคุณครับ'],
        ];
    }

    public function test_ordinary_text_first_then_claim_quotes_the_claim(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->runJob($this->textEvent('ขอบคุณครับ', 'U_closed_user', 'txt_o1', 'wh_txt_o1'));
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_o2', 'wh_txt_o2'));

        $claimCards = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->filter(fn ($pair) => $pair[1]->successful())
            ->filter(fn ($pair) => str_contains(
                (string) json_encode($pair[0]->data(), JSON_UNESCAPED_UNICODE), 'ยังไม่ได้ตรวจเงิน'))
            ->values();
        $this->assertSame(1, $claimCards->count(), 'exactly one claim card');
        $this->assertStringContainsString(
            'โอนแล้วครับ',
            (string) json_encode($claimCards[0][0]->data(), JSON_UNESCAPED_UNICODE),
            'the card must quote the actual claim message',
        );
    }

    public function test_claim_without_summary_stores_silent_claim(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        // ลูกค้าใหม่ ไม่มีใบสรุปค้าง → ไม่มีการ์ด แต่เก็บ payment_claim alert=false
        // (Task 5 ยังใช้งดตามลูกค้าคนนี้)
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_silent_claim', 'txt_ns1', 'wh_txt_ns1'));

        $this->assertSame(0, $this->telegramClaimCardCount());
        $message = Message::where('external_message_id', 'txt_ns1')->first();
        $this->assertArrayHasKey('payment_claim', $message->metadata ?? [],
            'a real claim must be recorded even without a pending summary');
        $this->assertFalse((bool) ($message->metadata['payment_claim']['alert'] ?? true));
    }

    public function test_follow_up_skips_claimer_but_keeps_ordinary_texter(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        config([
            'customer_follow_up.bot_ids' => [$this->bot->id],
            'customer_follow_up.admin_web_url' => 'https://admin.example.test',
            'services.telegram_alert.secret' => 'webhook-secret-test',
        ]);
        DB::table('bot_settings')->where('bot_id', $this->bot->id)->update([
            'follow_up_enabled' => true,
            'follow_up_mode' => 'approve',
            'follow_up_activation_message_id' => 1,
            'follow_up_activated_at' => '2026-12-01 10:00:00',
        ]);
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response([], 500),
            'openrouter.ai/*' => Http::response([], 500),
        ]);

        // สองห้อง ต่างลูกค้า มีใบสรุปค้างเหมือนกัน + ≥2 ข้อความลูกค้า
        $rooms = [];
        foreach (['U_follow_claim', 'U_follow_normal'] as $userId) {
            $profile = CustomerProfile::factory()->create(['external_id' => $userId, 'channel_type' => 'line']);
            $room = Conversation::factory()->create([
                'bot_id' => $this->bot->id,
                'customer_profile_id' => $profile->id,
                'external_customer_id' => $userId,
                'channel_type' => 'line',
                'status' => 'active',
                'is_handover' => false,
                'last_message_at' => '2026-12-22 21:00:00',
            ]);
            $summary = $room->messages()->create([
                'sender' => 'bot', 'type' => 'text',
                'content' => "สรุปรายการ\n1. Nolimit ส่วนตัว = 1,500 บาท\nรวมยอดโอน: 1,500 บาท\nโอนเข้าบัญชี 223-3-24880-3",
            ]);
            $summary->forceFill(['created_at' => '2026-12-22 20:30:00'])->save();
            $greeting = $room->messages()->create(['sender' => 'user', 'type' => 'text', 'content' => 'สนใจครับ']);
            $greeting->forceFill(['created_at' => '2026-12-22 21:00:00'])->save();
            $rooms[$userId] = $room->fresh();
        }

        // กลางคืน (ปิดร้าน 23:30): ห้อง A แจ้งโอน / ห้อง B ถามราคา — ผ่าน job จริง
        Carbon::setTestNow('2026-12-22 23:30:00');
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_follow_claim', 'txt_fc', 'wh_txt_fc'));
        $this->runJob($this->textEvent('ราคาเท่าไหร่ครับ', 'U_follow_normal', 'txt_fn', 'wh_txt_fn'));

        // เช้าถัดมา (เวลาส่งตามลูกค้า): ประตู step 1 อ่านผลจาก job จริง
        $now = CarbonImmutable::parse('2026-12-23 09:00:00', 'Asia/Bangkok');
        $claimRoomExcluded = null;
        $normalRoomKept = null;
        foreach ($rooms as $userId => $room) {
            $room->refresh();
            FollowUpSalesProjector::refresh($room, $now);
            $passes = FollowUpEligibility::query($this->bot->fresh(), $now)
                ->where('conversations.id', $room->id)
                ->exists();
            if ($userId === 'U_follow_claim') {
                $claimRoomExcluded = ! $passes;
            } else {
                $normalRoomKept = $passes;
            }
        }

        $this->assertTrue($claimRoomExcluded, 'the claiming customer must not be followed up');
        $this->assertTrue($normalRoomKept,
            'the ordinary texter with a pending summary must still be follow-up-able');
    }

    public function test_claim_path_never_calls_openrouter(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        config(['delivery.llm_item_fallback_enabled' => true, 'services.openrouter.api_key' => 'dummy-key']);
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response([], 500),
        ]);

        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_or1', 'wh_txt_or1'));

        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'openrouter.ai'),
            'the claim path must never call the model even with the LLM fallback switch on');
    }

    public function test_ordinary_closed_image_notice_uses_reply_not_push(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        config(['services.openrouter.api_key' => 'dummy-key', 'rag.vip.enabled' => false]);
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response(
                ['success' => false, 'error' => ['code' => 'INVALID_SLIP_IMAGE', 'message' => 'unreadable']], 400
            ),
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"is_slip": false, "reply": ""}']]],
            ]),
        ]);

        $this->runJob($this->imageEvent());

        $offlineNeedle = trim(json_encode('ปิดทำการ'), '"');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.line.me')
            && str_contains($req->url(), '/bot/message/reply')
            && str_contains($req->body(), $offlineNeedle));
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/bot/message/push'),
            'the notice with an unused reply token must use the free reply endpoint');
    }

    public function test_verification_crash_gets_notice_and_payment_claim(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        $mock = Mockery::mock(SlipVerificationService::class);
        $mock->shouldReceive('verify')->andThrow(new RuntimeException('verification crashed'));
        $mock->shouldReceive('notifyAdmin')->once();
        $this->app->instance(SlipVerificationService::class, $mock);
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response([], 500),
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'openrouter.ai/*' => Http::response([], 500),
        ]);

        $this->runJob($this->imageEvent());

        $lineBodies = $this->lineBodies();
        $this->assertTrue(collect($lineBodies)->contains(fn ($b) => str_contains($b, 'ปิดทำการ')),
            'customer still gets the closed-hours notice');
        $image = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'img_closed_001')->first();
        $this->assertArrayHasKey('payment_claim', $image->metadata ?? [],
            'a crashed-verification slip image must carry payment_claim (A10: no follow-up)');
    }

    public function test_closed_pending_without_retry_alerts_once(): void
    {
        Bus::fake([RetrySlipVerification::class]);
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        config(['delivery.pending_retry.enabled' => false]);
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

        Bus::assertNotDispatched(RetrySlipVerification::class);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.telegram.org')
            && str_contains($req->url(), 'sendMessage'));
    }

    // -------------------------------------------------------------------------
    // R1-2 — Telegram ล้มตอนแจ้ง "โอนแล้ว": คง alert=true แล้วให้คำสั่งตั้งเวลา
    // ส่งการ์ดซ้ำทุก 5 นาทีจนสำเร็จ (ไม่ส่งข้อความปิดร้านซ้ำ ไม่เรียกโมเดล)
    // -------------------------------------------------------------------------

    public function test_failed_claim_alert_is_resent_by_scheduler_without_a_new_message(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());

        // รอบแรก Telegram ล้ม → การ์ด 0 แต่ claim ต้องยังค้าง (alert=true, sent=false)
        $telegramOk = false;
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => function () use (&$telegramOk) {
                return $telegramOk
                    ? Http::response(['ok' => true])
                    : Http::response(['ok' => false], 500);
            },
        ]);
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_r1', 'wh_txt_r1'));

        $first = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_r1')->first();
        $this->assertTrue((bool) ($first->metadata['payment_claim']['alert'] ?? false),
            'a failed send must keep the claim pending (alert=true)');
        $this->assertFalse((bool) ($first->metadata['payment_claim']['sent'] ?? true));

        $lineCountBefore = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.line.me'))->count();

        // Telegram หาย → คำสั่งตั้งเวลาส่งซ้ำ 2 รอบ: การ์ด 1 ใบ ไม่เพิ่ม ไม่แตะ LINE
        $telegramOk = true;
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);

        $this->assertSame(1, $this->telegramClaimCardCount(), 'the scheduler must resend the claim card once');
        $this->assertTrue((bool) ($first->fresh()->metadata['payment_claim']['sent'] ?? false));
        $lineCountAfter = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.line.me'))->count();
        $this->assertSame($lineCountBefore, $lineCountAfter,
            'the claim resend must not send any LINE message');
    }

    public function test_second_claim_adds_no_card_while_first_alert_is_pending(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());

        $telegramOk = false;
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => function () use (&$telegramOk) {
                return $telegramOk
                    ? Http::response(['ok' => true])
                    : Http::response(['ok' => false], 500);
            },
        ]);

        $this->runJob($this->textEvent('โอนแล้วครับพี่', 'U_closed_user', 'txt_p1', 'wh_txt_p1'));
        $this->runJob($this->textEvent('โอนเงินแล้วนะครับ', 'U_closed_user', 'txt_p2', 'wh_txt_p2'));

        $this->assertSame(0, $this->telegramClaimCardCount(),
            'the second claim must add no card while the first alert is pending');

        $telegramOk = true;
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);

        $claimCards = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->filter(fn ($pair) => $pair[1]->successful())
            ->filter(fn ($pair) => str_contains(
                (string) json_encode($pair[0]->data(), JSON_UNESCAPED_UNICODE), 'ยังไม่ได้ตรวจเงิน'))
            ->values();
        $this->assertSame(1, $claimCards->count(), 'the scheduler must send exactly one card');
        $this->assertStringContainsString(
            'โอนแล้วครับพี่',
            (string) json_encode($claimCards[0][0]->data(), JSON_UNESCAPED_UNICODE),
            'the card must quote the first pending claim',
        );
    }

    public function test_pending_claim_is_dropped_after_payment_is_confirmed(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());

        $telegramOk = false;
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => function () use (&$telegramOk) {
                return $telegramOk
                    ? Http::response(['ok' => true])
                    : Http::response(['ok' => false], 500);
            },
        ]);
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_d1', 'wh_txt_d1'));

        $first = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_d1')->first();
        $this->assertTrue((bool) ($first->metadata['payment_claim']['alert'] ?? false),
            'the claim must stay pending while the alert keeps failing');

        // เจ้าของยืนยันมือ = เงินเข้าจริง → คำสั่งต้องปล่อย claim ไม่ส่งการ์ด
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        app(ManualPaymentConfirmService::class)->confirm($this->bot->fresh(), $this->conversation->fresh(), null, 1);
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);

        $this->assertSame(0, $this->telegramClaimCardCount(),
            'a confirmed payment must drop the pending claim without sending');
        $this->assertFalse((bool) ($first->fresh()->metadata['payment_claim']['alert'] ?? true));
    }

    // ─── R2-1: การ์ดส่งซ้ำต้องผูกกับใบที่ลูกค้าแจ้ง (payment_claim.summary_id) ───

    public function test_resend_uses_the_claimed_summaries_amount_not_the_newest_summary(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());

        $telegramOk = false;
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => function () use (&$telegramOk) {
                return $telegramOk
                    ? Http::response(['ok' => true])
                    : Http::response(['ok' => false], 500);
            },
        ]);
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_s3', 'wh_txt_s3'));

        $claim = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_s3')->first();
        $this->assertSame((string) $this->summaryMessageId,
            (string) ($claim->metadata['payment_claim']['summary_id'] ?? ''),
            'the claim must record the summary it was created against');

        // ใบ B ใหม่ (2,500) เข้ามาหลังลูกค้าแจ้ง — การ์ดส่งซ้ำต้องใช้ยอดใบ A (1,500) เท่านั้น
        $this->addSummary(2500, '2026-12-22 23:40:00');

        $telegramOk = true;
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);

        $cards = $this->telegramClaimCards();
        $this->assertSame(1, $cards->count(), 'the pending claim must resend exactly one card');
        $encoded = (string) json_encode($cards[0]->data(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('1,500', $encoded,
            'the card must show the claimed summary amount');
        $this->assertStringNotContainsString('2,500', $encoded,
            'the card must not use a newer summary amount');
        $this->assertTrue((bool) ($claim->fresh()->metadata['payment_claim']['sent'] ?? false));
    }

    public function test_paid_claim_summary_stops_resend_even_when_a_newer_summary_exists(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());

        $telegramOk = false;
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => function () use (&$telegramOk) {
                return $telegramOk
                    ? Http::response(['ok' => true])
                    : Http::response(['ok' => false], 500);
            },
        ]);
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_s1', 'wh_txt_s1'));

        $claim = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_s1')->first();
        $this->assertTrue((bool) ($claim->metadata['payment_claim']['alert'] ?? false));

        // ใบ A จ่ายแล้ว (แถว passed + ข้อความเงินเข้าแล้วรองรับ) และมีใบ B ใหม่ — ห้ามส่งการ์ดของ B แทน
        $this->markSummaryPaid('2026-12-22 23:35:00');
        $this->addSummary(2500, '2026-12-22 23:40:00');

        $telegramOk = true;
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);

        $this->assertSame(0, $this->telegramClaimCardCount(),
            'a paid claimed summary must stop the resend even with a newer pending summary');
        $this->assertFalse((bool) ($claim->fresh()->metadata['payment_claim']['alert'] ?? true));
    }

    public function test_paid_claim_summary_stops_resend_without_a_newer_summary(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());

        $telegramOk = false;
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => function () use (&$telegramOk) {
                return $telegramOk
                    ? Http::response(['ok' => true])
                    : Http::response(['ok' => false], 500);
            },
        ]);
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_s2', 'wh_txt_s2'));

        $claim = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_s2')->first();
        $this->assertTrue((bool) ($claim->metadata['payment_claim']['alert'] ?? false));

        $this->markSummaryPaid('2026-12-22 23:35:00');

        $telegramOk = true;
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);

        $this->assertSame(0, $this->telegramClaimCardCount(),
            'a paid claimed summary must stop the resend');
        $this->assertFalse((bool) ($claim->fresh()->metadata['payment_claim']['alert'] ?? true));
    }

    public function test_unpaid_claim_resend_quotes_the_claimed_summaries_amount(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());

        $telegramOk = false;
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => function () use (&$telegramOk) {
                return $telegramOk
                    ? Http::response(['ok' => true])
                    : Http::response(['ok' => false], 500);
            },
        ]);
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_s4', 'wh_txt_s4'));

        $telegramOk = true;
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);

        $cards = $this->telegramClaimCards();
        $this->assertSame(1, $cards->count(), 'the pending claim must resend exactly one card');
        $encoded = (string) json_encode($cards[0]->data(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('1,500', $encoded,
            'the card must show the claimed summary amount');
    }

    public function test_claim_summary_older_than_seven_days_stops_resend_even_with_a_newer_summary(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());

        $telegramOk = false;
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => function () use (&$telegramOk) {
                return $telegramOk
                    ? Http::response(['ok' => true])
                    : Http::response(['ok' => false], 500);
            },
        ]);
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_s5', 'wh_txt_s5'));

        $claim = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_s5')->first();
        $this->assertTrue((bool) ($claim->metadata['payment_claim']['alert'] ?? false));

        // เวลาเดิน: ใบ A เกิน 7 วัน (ข้อความแจ้งยังไม่เกิน) และมีใบ B ใหม่ — ห้ามส่งการ์ดของ B
        Carbon::setTestNow('2026-12-29 22:00:00');
        $this->addSummary(2500, '2026-12-29 21:00:00');

        $telegramOk = true;
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);

        $this->assertSame(0, $this->telegramClaimCardCount(),
            'a claimed summary past the 7-day window must stop the resend');
        $this->assertFalse((bool) ($claim->fresh()->metadata['payment_claim']['alert'] ?? true));
    }

    private function addSummary(float $total, string $at): Message
    {
        $baht = number_format($total);
        $summary = Message::factory()->create([
            'conversation_id' => $this->conversation->id,
            'sender' => 'bot',
            'type' => 'text',
            'content' => "สรุปรายการ\n1. Nolimit ส่วนตัว = {$baht} บาท\nรวมยอดโอน: {$baht} บาท\nโอนเข้าบัญชี 223-3-24880-3",
        ]);
        $summary->forceFill(['created_at' => $at])->save();
        $summary->refresh();

        return $summary;
    }

    private function markSummaryPaid(string $at): void
    {
        DB::table('slip_verifications')->insert([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'amount' => 1500,
            'status' => 'passed',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
        $ack = Message::factory()->create([
            'conversation_id' => $this->conversation->id,
            'sender' => 'bot',
            'type' => 'text',
            'content' => 'เงินเข้าแล้ว 1,500 บาท ✅',
        ]);
        $ack->forceFill(['created_at' => $at])->save();
    }

    /**
     * การ์ดแจ้งโอน (claim) ที่ส่งสำเร็จทั้งหมด
     *
     * @return Collection<int, Request>
     */
    private function telegramClaimCards(): Collection
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->filter(function ($pair) {
                $data = $pair[0]->data();
                $isClaim = str_contains((string) json_encode(is_array($data) ? $data : [], JSON_UNESCAPED_UNICODE),
                    'ยังไม่ได้ตรวจเงิน');

                return $isClaim && $pair[1]->successful();
            })
            ->map(fn ($pair) => $pair[0])
            ->values();
    }

    public function test_claim_resend_is_scheduled_every_five_minutes(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command ?? '', 'payment:resend-claim-alerts'));

        $this->assertSame(1, $events->count(), 'the resend command must be scheduled exactly once');
        $event = $events->first();
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }

    public function test_pending_claim_lock_blocks_concurrent_send(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_l1', 'wh_txt_l1'));

        $message = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_l1')->first();
        $cardsAfterWebhook = $this->telegramClaimCardCount();
        $this->assertSame(1, $cardsAfterWebhook, 'webhook sends the card once');

        // ถือ lock ของข้อความนี้ไว้ (จำลอง webhook/scheduler กำลังส่ง) → คำสั่งต้องข้าม
        $lock = Cache::store('database')->lock("payment-claim-alert:{$message->id}", 180);
        $lock->acquire();

        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);
        $this->assertSame($cardsAfterWebhook, $this->telegramClaimCardCount(),
            'a message held by another process must be skipped by the scheduler');

        $lock->release();
    }

    public function test_pending_claim_lock_blocks_concurrent_send_before_card(): void
    {
        $this->applyScenario('outside_hours', $this->closedSlotsSettings());
        $telegramOk = false;
        Http::fake([
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.telegram.org/*' => function () use (&$telegramOk) {
                return $telegramOk
                    ? Http::response(['ok' => true])
                    : Http::response(['ok' => false], 500);
            },
        ]);
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_l2', 'wh_txt_l2'));

        // alert ค้าง (ส่งไม่สำเร็จ) → จำลองคำสั่งถือ lock กำลังส่งการ์ด
        $telegramOk = true;
        $message = Message::where('conversation_id', $this->conversation->id)
            ->where('external_message_id', 'txt_l2')->first();
        $lock = Cache::store('database')->lock("payment-claim-alert:{$message->id}", 180);
        $this->assertTrue($lock->get());

        // webhook ส่ง event ซ้ำระหว่าง lock ถูกถือ → ต้องข้าม ไม่ส่งการ์ดซ้ำ
        $this->runJob($this->textEvent('โอนแล้วครับ', 'U_closed_user', 'txt_l2', 'wh_txt_l2'));
        $this->assertSame(0, $this->telegramClaimCardCount(),
            'a redelivered event must not send a second card while the lock is held');

        $lock->release();
        $this->artisan('payment:resend-claim-alerts')->assertExitCode(0);
        $this->assertSame(1, $this->telegramClaimCardCount(),
            'after the lock releases, the scheduler sends exactly one card');
    }

    private function textEvent(string $text, string $userId = 'U_closed_user', string $messageId = 'txt_001', string $webhookId = 'wh_txt_001'): array
    {
        return [
            'type' => 'message',
            'replyToken' => 'reply_token_'.$webhookId,
            'source' => ['type' => 'user', 'userId' => $userId],
            'message' => ['id' => $messageId, 'type' => 'text', 'text' => $text],
            'webhookEventId' => $webhookId,
            'deliveryContext' => ['isRedelivery' => false],
            'timestamp' => time() * 1000,
        ];
    }

    private function telegramClaimCardCount(): int
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->filter(function ($pair) {
                $data = $pair[0]->data();
                $isClaim = str_contains((string) json_encode(is_array($data) ? $data : [], JSON_UNESCAPED_UNICODE),
                    'ยังไม่ได้ตรวจเงิน');

                return $isClaim && $pair[1]->successful();
            })
            ->count();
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
        if ($scenario === 'open_hours') {
            // เวลาทำการปกติ (ไม่ freeze เวลา) — ใช้กับเทสต์ orphan ทางประวัติ
            BotSetting::create([
                'bot_id' => $this->bot->id,
                'slip_verification_enabled' => true,
                'slip_receiver_account' => '223-3-24880-3',
                'response_hours_enabled' => false,
            ]);

            return;
        }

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
