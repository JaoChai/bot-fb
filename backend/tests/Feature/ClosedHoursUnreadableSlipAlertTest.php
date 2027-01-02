<?php

namespace Tests\Feature;

use App\Jobs\ProcessLINEWebhook;
use App\Models\Bot;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ช่องเงียบข้อ 1 ของใบสั่ง 2027-01-02: ร้านปิด + EasySlip ตอบ 400 (อ่านรูปไม่ได้)
 * + ไม่มีออเดอร์ค้าง — verify() ไม่ถามตัวช่วย (ถามเฉพาะเมื่อมีออเดอร์ค้าง) และ
 * generateClosedImageResponse() จบเงียบ ไม่มีแจ้งทีม
 *
 * เกณฑ์: ตัวช่วยตอบ true/null → ทีมได้การ์ดเหตุผล unreadable หนึ่งใบ + ติด
 * payment_claim source slip (กฎ A10) · ตัวช่วยตอบ false → เงียบ · ข้อความที่
 * ลูกค้าเห็นไม่เปลี่ยน · ร้านเปิดเหมือนเดิมทุกประการรวมจำนวนครั้งเรียก vision ·
 * กรณีมีออเดอร์ค้างทำงานเหมือนเดิมและไม่ถามตัวช่วยซ้ำต่อรูป
 */
class ClosedHoursUnreadableSlipAlertTest extends TestCase
{
    use RefreshDatabase;

    private Bot $bot;

    private Conversation $conversation;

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
            'services.openrouter.api_key' => 'dummy-key',
            'rag.vip.enabled' => false,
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

        // จุดของเทสต์ไฟล์นี้: ไม่มีใบสรุปยอดค้างชำระเลย (ไม่มีออเดอร์ค้าง)
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * เกณฑ์ข้อ 1: ร้านปิด + 400 + ไม่มีออเดอร์ค้าง + ตัวช่วยตอบว่า สลิป →
     * ทีมได้การ์ดเหตุผล unreadable หนึ่งใบ พร้อมแนบสลิปต้นทาง (A10) และลูกค้ายัง
     * ได้ข้อความปิดร้านเหมือนเดิม
     */
    public function test_closed_unreadable_slip_without_pending_order_alerts_team_once(): void
    {
        $this->applyOutsideHours();
        $this->fakeHttpWithClassifier('{"is_slip": true, "reply": ""}');

        $this->runJob($this->imageEvent());

        $this->assertSame(1, $this->unreadableCardCount(),
            'the team must get exactly one unreadable-slip card');
        $this->assertSame(1, $this->openRouterPostCount('ตอบเป็น JSON เท่านั้น'),
            'the classifier must be asked exactly once for this image');
        $this->assertSame(['source' => 'slip'], $this->imageMessage()->metadata['payment_claim'] ?? null,
            'the alert case must attach the source slip (rule A10)');
        $this->assertTrue(collect($this->lineBodies())->contains(fn ($b) => str_contains($b, 'ปิดทำการ')),
            'the customer must still receive the closed-hours notice');
    }

    /**
     * เกณฑ์ข้อ 1 (ตัวช่วยตอบไม่ได้): ตัวช่วยคืน null (เรียกโมเดลไม่สำเร็จ) →
     * fail-safe เข้าข้างเงิน — ทีมต้องได้การ์ดเหมือนเคส true
     */
    public function test_closed_unreadable_slip_with_inconclusive_classifier_alerts_team(): void
    {
        $this->applyOutsideHours();
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response(
                ['success' => false, 'error' => ['code' => 'INVALID_SLIP_IMAGE', 'message' => 'unreadable']], 400
            ),
            // ตัวช่วยเรียกโมเดลไม่สำเร็จ → classifySlipImage คืน null
            'openrouter.ai/*' => Http::response([], 500),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->runJob($this->imageEvent());

        $this->assertSame(1, $this->unreadableCardCount(),
            'an inconclusive classifier must fail safe towards the money');
        $this->assertSame(['source' => 'slip'], $this->imageMessage()->metadata['payment_claim'] ?? null,
            'the alert case must attach the source slip (rule A10)');
        $this->assertTrue(collect($this->lineBodies())->contains(fn ($b) => str_contains($b, 'ปิดทำการ')),
            'the customer must still receive the closed-hours notice');
    }

    /**
     * เกณฑ์ข้อ 2: ตัวช่วยตอบชัดเจนว่าไม่ใช่สลิป → เงียบเหมือนเดิม ไม่มีการ์ด
     * และลูกค้ายังได้ข้อความปิดร้าน
     */
    public function test_closed_ordinary_image_without_pending_order_stays_silent(): void
    {
        $this->applyOutsideHours();
        $this->fakeHttpWithClassifier('{"is_slip": false, "reply": "รูปสวยครับ"}');

        $this->runJob($this->imageEvent());

        $this->assertSame(0, $this->unreadableCardCount(), 'an ordinary image must not alert the team');
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'api.telegram.org'));
        $this->assertTrue(collect($this->lineBodies())->contains(fn ($b) => str_contains($b, 'ปิดทำการ')),
            'the customer must still receive the closed-hours notice');
    }

    /**
     * เกณฑ์ข้อ 3 (ร้านเปิด): พฤติกรรมเดิมทุกประการ — 400 + ไม่มีออเดอร์ค้าง →
     * ไป vision ครั้งเดียว ไม่มีการ์ดทีม (เทสต์นี้ต้องผ่านทั้งก่อนและหลังแก้)
     */
    public function test_open_hours_unreadable_slip_still_goes_to_vision_once(): void
    {
        $this->applyOpenHours();
        Http::fake([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response(
                ['success' => false, 'error' => ['code' => 'INVALID_SLIP_IMAGE', 'message' => 'unreadable']], 400
            ),
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => 'รูปเป็นสลิปครับ รอสักครู่']]],
            ]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);

        $this->runJob($this->imageEvent());

        $this->assertSame(1, $this->openRouterPostCount('การวิเคราะห์รูปภาพ'),
            'open hours must call vision exactly once, unchanged');
        $this->assertSame(0, $this->unreadableCardCount(),
            'open hours must not gain a new team alert');
        $this->assertTrue(collect($this->lineBodies())->contains(fn ($b) => str_contains($b, 'รูปเป็นสลิปครับ')),
            'the customer must still receive the vision reply');
    }

    /**
     * เกณฑ์ข้อ 4: ร้านปิดที่มีออเดอร์ค้าง ทำงานเหมือนเดิม (การ์ด + ข้อความปิดร้าน)
     * และไม่ถามตัวช่วยซ้ำสองครั้งต่อรูป — ตัวช่วยถูกเรียกครั้งเดียวใน verify()
     * (เทสต์นี้ต้องผ่านทั้งก่อนและหลังแก้)
     */
    public function test_closed_pending_order_case_is_unchanged_and_helper_asked_once(): void
    {
        $this->applyOutsideHours();
        $this->seedPendingSummary();
        $this->fakeHttpWithClassifier('{"is_slip": true, "reply": ""}');

        $this->runJob($this->imageEvent());

        $this->assertSame(1, $this->unreadableCardCount(),
            'the pending-order case must keep its existing single card');
        $this->assertSame(1, $this->openRouterPostCount('ตอบเป็น JSON เท่านั้น'),
            'the helper must not be asked twice for the same image');
        $this->assertTrue(collect($this->lineBodies())->contains(fn ($b) => str_contains($b, 'ได้รับสลิป')),
            'the customer must still receive the closed-hours slip reply');
    }

    /**
     * เกณฑ์ข้อ 4 (ตัวช่วยตอบ false + มีออเดอร์ค้าง): ต้องไม่แจ้ง (เทสต์นี้ต้องผ่าน
     * ทั้งก่อนและหลังแก้)
     */
    public function test_closed_pending_order_with_ordinary_image_stays_silent(): void
    {
        $this->applyOutsideHours();
        $this->seedPendingSummary();
        $this->fakeHttpWithClassifier('{"is_slip": false, "reply": "รูปสวยครับ"}');

        $this->runJob($this->imageEvent());

        $this->assertSame(0, $this->unreadableCardCount(),
            'a pending order with an ordinary image must not alert the team');
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'api.telegram.org'));
    }

    // -------------------------------------------------------------------------
    // helpers
    // -------------------------------------------------------------------------

    /**
     * อังคาร 23:30 — นอกช่วง 08:00-23:00 ทุกวันทำการ (คีย์เดียวเดียวกับ
     * ClosedHoursSlipTest)
     */
    private function applyOutsideHours(): void
    {
        Carbon::setTestNow('2026-12-22 23:30:00');
        BotSetting::create([
            'bot_id' => $this->bot->id,
            'response_hours_enabled' => true,
            'response_hours' => [
                'mon' => [['start' => '08:00', 'end' => '23:00']],
                'tue' => [['start' => '08:00', 'end' => '23:00']],
                'wed' => [['start' => '08:00', 'end' => '23:00']],
                'thu' => [['start' => '08:00', 'end' => '23:00']],
                'fri' => [['start' => '08:00', 'end' => '23:00']],
                'sat' => [['start' => '08:00', 'end' => '23:00']],
            ],
            'slip_verification_enabled' => true,
            'slip_receiver_account' => '223-3-24880-3',
            'offline_message' => 'ขณะนี้ร้านปิดทำการแล้วครับ ร้านเปิด 8 โมงเช้าครับ']);
    }

    private function applyOpenHours(): void
    {
        BotSetting::create([
            'bot_id' => $this->bot->id,
            'slip_verification_enabled' => true,
            'slip_receiver_account' => '223-3-24880-3',
            'response_hours_enabled' => false,
        ]);
    }

    /**
     * ใบสรุปยอดค้างชำระ 1,500 — ทำให้ verify() เจอออเดอร์ค้างและถามตัวช่วย
     */
    private function seedPendingSummary(): void
    {
        $summary = Message::factory()->create([
            'conversation_id' => $this->conversation->id,
            'sender' => 'bot',
            'type' => 'text',
            'content' => "สรุปรายการ\n1. Nolimit ส่วนตัว = 1,500 บาท\nรวมยอดโอน: 1,500 บาท\nโอนเข้าบัญชี 223-3-24880-3",
        ]);
        $summary->forceFill(['created_at' => '2026-12-22 21:30:00'])->save();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function fakeHttpWithClassifier(string $classifierContent, array $extra = []): void
    {
        Http::fake(array_merge([
            'api-data.line.me/*' => Http::response('fake-image-bytes', 200),
            'api.line.me/*' => Http::response(['ok' => true]),
            'api.easyslip.com/*' => Http::response(
                ['success' => false, 'error' => ['code' => 'INVALID_SLIP_IMAGE', 'message' => 'unreadable']], 400
            ),
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => $classifierContent]]],
            ]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ], $extra));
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

    /**
     * การ์ดทีมที่ระบุเหตุผล "รูปสลิปอ่านไม่ได้" — นับเฉพาะส่งสำเร็จ
     */
    private function unreadableCardCount(): int
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->filter(function ($pair) {
                $data = $pair[0]->data();
                $text = (string) json_encode(is_array($data) ? $data : [], JSON_UNESCAPED_UNICODE);

                return str_contains($text, 'รูปสลิปอ่านไม่ได้') && $pair[1]->successful();
            })
            ->count();
    }

    /**
     * นับเฉพาะ POST chat/completions ที่ตัวข้อความเป็นระบบของคำเรียกนั้น —
     * GET /models (ค้นความสามรถโมเดล) และการประเมิน trigger ของ plugin
     * (คนละ Needle) ไม่นับรวม เพราะเกณฑ์ข้อ 3-4 นับเฉพาะ "การเรียก
     * vision/ตัวช่วย" ไม่ใช่ทุก HTTP ไปยัง OpenRouter — บอดี้ที่ส่งเป็น
     * JSON ที่ escape อักขระไทยเป็น \u ต้องถอดก่อนแล้วจึงค้น
     */
    private function openRouterPostCount(string $systemPromptNeedle): int
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'openrouter.ai'))
            ->filter(fn ($pair) => $pair[0]->method() === 'POST')
            ->filter(function ($pair) use ($systemPromptNeedle): bool {
                $raw = (string) $pair[0]->body();
                $decoded = json_decode($raw, true);
                $text = is_array($decoded)
                    ? (string) json_encode($decoded, JSON_UNESCAPED_UNICODE)
                    : $raw;

                return str_contains($text, $systemPromptNeedle);
            })
            ->count();
    }

    private function imageMessage(): Message
    {
        return $this->conversation->messages()
            ->where('sender', 'user')
            ->where('type', 'image')
            ->latest('id')
            ->firstOrFail();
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
