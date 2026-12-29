<?php

namespace Tests\Feature\Delivery;

use App\Exceptions\DeliveryAlreadyHandledException;
use App\Exceptions\LINEException;
use App\Jobs\ProcessAutoDelivery;
use App\Jobs\SendDeliveryCard;
use App\Models\AccountDelivery;
use App\Models\AccountDeliveryItem;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\Message;
use App\Models\SlipVerification;
use App\Models\User;
use App\Services\Delivery\AccountDeliveryService;
use App\Services\Delivery\AutoDeliveryEligibility;
use App\Services\Delivery\DeliveryDecisionsService;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * จ็อบประสานงานส่งของแทนคน (แผน Task 4): อ่านโหมดสดจากฐาน → ด่านตายตัว G1–G7
 * → ด่าน Decision (veto-only) → deliver() จริง (โหมด on) → การ์ด Telegram ใบเดียวต่องาน
 *
 * เกณฑ์ที่ครอบ: ส่งครั้งเดียว/การ์ดเดียวไม่มีปุ่ม (3), ด่านตายตัวไม่ผ่าน = ไม่เรียก
 * decision (4), decision ล่ม/ช้า = ไม่ส่ง + การ์ด + ไม่เกิน 1 ยิง (5), LINE พัง/กำกวม
 * = ไม่ส่งซ้ำ ไม่คืน stock คนได้การ์ดเสมอ (6), สลับ off ระหว่างรอคิว = ไม่ส่งเอง (7)
 */
class ProcessAutoDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private Bot $bot;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.openrouter.api_key' => 'test-openrouter-key']);
        config(['delivery.auto_send.decisions_model' => 'google/gemini-decision-2']);
        config(['delivery.enabled' => true]);

        $user = User::factory()->owner()->create();
        $this->bot = Bot::factory()->create([
            'user_id' => $user->id,
            'channel_type' => 'line',
            'auto_delivery_enabled' => true,
            'auto_send_mode' => 'on',
        ]);
        $this->conversation = Conversation::factory()->line()->create(['bot_id' => $this->bot->id]);

        // บริบทแชทสำหรับด่าน Decision — ต้องมีข้อความผ่าน redactor ไม่ฉะนั้น
        // DeliveryDecisionsService จะ fail-closed เป็น decision_unsafe_context (ถูกต้องตามออกแบบ)
        Message::create([
            'conversation_id' => $this->conversation->id, 'sender' => 'user', 'type' => 'text',
            'content' => 'อยากได้บัญชี Nolimit 1 ชิ้นครับ',
        ]);
        Message::create([
            'conversation_id' => $this->conversation->id, 'sender' => 'bot', 'type' => 'text',
            'content' => 'ยอดรวม 1100 บาท ครับ',
        ]);
    }

    /** งานที่ผ่านด่านตายตัวครบ: สลิป summary ผ่าน EasySlip + รายการจองครบ + ยอดตรง */
    private function makeDelivery(array $slipAttrs = [], array $deliveryAttrs = []): AccountDelivery
    {
        $slip = SlipVerification::create(array_merge([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'trans_ref' => 'TXN-TEST-1',
            'amount' => 1100,
            'status' => 'passed',
            'order_source' => 'summary',
        ], $slipAttrs));

        // ข้อความสลิปที่ลูกค้าส่ง (รูป) + เวลาเหตุการณ์ LINE ล่าสุด → ฐานปกติผ่านด่านอายุงาน
        $message = Message::factory()->fromUser()->create([
            'conversation_id' => $this->conversation->id,
            'type' => 'image',
            'content' => '[รูปภาพ]',
            'event_timestamp' => (int) now()->getTimestampMs(),
        ]);
        $slip->update(['message_id' => $message->id]);

        $delivery = AccountDelivery::create(array_merge([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'slip_verification_id' => $slip->id,
            'status' => AccountDelivery::STATUS_RESERVED,
            'amount' => 1100,
        ], $deliveryAttrs));

        $delivery->items()->create([
            'product_name' => 'Nolimit ส่วนตัว',
            'kind' => AccountDeliveryItem::KIND_STOCK,
            'qty' => 1,
            'status' => AccountDeliveryItem::ST_RESERVED,
            'stock_item_id' => 4501,
        ]);

        return $delivery->fresh()->load('items', 'slipVerification', 'bot', 'conversation');
    }

    /** ตั้งเวลาเหตุการณ์ LINE ของข้อความสลิป (มิลลิวินาที) — เวลาที่ *ลูกค้าส่ง* สลิป */
    private function setSlipMessageTime(AccountDelivery $delivery, ?int $eventTimestampMs): void
    {
        Message::whereKey($delivery->slipVerification->message_id)
            ->update(['event_timestamp' => $eventTimestampMs]);
    }

    private function fakeDecisionApproved(): void
    {
        Http::fake([
            'openrouter.ai/api/v1/decisions' => Http::response([
                'answers' => [
                    'order_matches_chat' => ['type' => 'noul', 'noul' => 0.94],
                    'has_anomaly_or_hold_signal' => ['type' => 'noul', 'noul' => 0.05],
                    'multiple_orders_ambiguous' => ['type' => 'noul', 'noul' => 0.03],
                ],
            ]),
        ]);
    }

    /**
     * ผูกม็อกบริการส่งของ — ควบคุมพฤติกรรม deliver() เอง (พฤติกรรมภายในของ deliver()
     * เช่น การคืน stock/แบ่งรอบ ครอบไว้แล้วใน AccountDeliveryDeliverTest)
     * $behavior = Closure (AccountDelivery, string): คืนค่า/โยน = ผลของรอบส่ง
     */
    private function mockService(?callable $behavior = null): void
    {
        $service = Mockery::mock(AccountDeliveryService::class);
        if ($behavior === null) {
            $service->shouldReceive('deliver')->never();
        } else {
            $service->shouldReceive('deliver')->once()
                ->withArgs(fn (AccountDelivery $d, string $name): bool => $name === 'Auto')
                ->andReturnUsing($behavior);
        }
        $this->app->instance(AccountDeliveryService::class, $service);
    }

    private function runJob(AccountDelivery $delivery, bool $hasDuplicateWarning = false, string $duplicatePrefix = ''): void
    {
        $job = new ProcessAutoDelivery($delivery->id, $hasDuplicateWarning, $duplicatePrefix);
        $job->handle(
            app(AccountDeliveryService::class),
            app(AutoDeliveryEligibility::class),
            app(DeliveryDecisionsService::class),
        );
    }

    // ── โหมด	on: ส่งเองจริง + การ์ดแจ้งผลใบเดียว ──────────────────────────────

    public function test_on_mode_auto_delivers_and_dispatches_single_auto_sent_notice(): void
    {
        Bus::fake();
        $this->fakeDecisionApproved();
        $delivery = $this->makeDelivery();

        $this->mockService(function (AccountDelivery $d): void {
            $d->update([
                'status' => AccountDelivery::STATUS_DELIVERED,
                'confirmed_by' => 'Auto',
                'delivered_at' => now(),
            ]);
        });

        $this->runJob($delivery);

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::STATUS_DELIVERED, $fresh->status);
        $this->assertSame('Auto', $fresh->confirmed_by);
        $this->assertSame(AccountDelivery::DECISION_AUTO_SENT, $fresh->auto_send_decision);
        $this->assertSame('ok', $fresh->auto_send_reason);
        $this->assertSame(['match' => 0.94, 'risk' => 0.05, 'ambiguous' => 0.03], $fresh->auto_send_scores);
        $this->assertSame('google/gemini-decision-2', $fresh->auto_send_model);
        $this->assertIsInt($fresh->auto_send_latency_ms);

        // การ์ดใบเดียวไม่มีคำเตือน/เหตุผล (ส่งเองแล้ว) — เกณฑ์ข้อ 3
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => $job->deliveryId === $delivery->id && $job->prefix === '');
    }

    // ── โหมดซ้อม (shadow): บันทึกผล แต่ไม่ส่ง ไม่ชี้นำคนกด ─────────────────────

    public function test_shadow_mode_evaluates_decision_records_would_send_never_delivers_and_sends_normal_card(): void
    {
        Bus::fake();
        $this->fakeDecisionApproved();
        $this->bot->update(['auto_send_mode' => 'shadow']);
        $delivery = $this->makeDelivery();

        $this->mockService(); // deliver ต้องไม่ถูกเรียก

        $this->runJob($delivery);

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::STATUS_RESERVED, $fresh->status);
        $this->assertSame(AccountDelivery::DECISION_WOULD_SEND, $fresh->auto_send_decision);
        $this->assertSame('ok', $fresh->auto_send_reason);
        $this->assertSame(['match' => 0.94, 'risk' => 0.05, 'ambiguous' => 0.03], $fresh->auto_send_scores);

        // การ์ดเดิมทุกประการ ไม่มีป้ายซ้อม/ผลตัดสิน (ไม่ชี้นำ) — เกณฑ์ข้อ 2
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => $job->prefix === '');
    }

    public function test_shadow_hold_does_not_leak_verdict_to_card(): void
    {
        Bus::fake();
        Http::fake(); // ด่านตายตัวไม่ผ่าน → ต้องไม่มีการยิง
        $this->bot->update(['auto_send_mode' => 'shadow']);
        $delivery = $this->makeDelivery(['order_source' => 'llm']);

        $this->mockService();

        $this->runJob($delivery);

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::DECISION_HOLD, $fresh->auto_send_decision); // บันทึกในฐาน
        $this->assertSame('order_source_llm', $fresh->auto_send_reason);
        Http::assertNothingSent();

        // แต่การ์ดไม่บอกผลตัดสิน ( Prefix ว่างเหมือนโหมด off) — เกณฑ์ข้อ 2
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => $job->prefix === '');
    }

    // ── ด่านตายตัวไม่ผ่าน: ไม่เรียก Decisions API แม้คะแนนเต็ม ──────────────────

    public function test_hard_gate_failure_never_calls_decisions_api_and_dispatches_card_with_reason(): void
    {
        Bus::fake();
        Http::fake(); // จับทุกการยิง — ต้องไม่มีเลย
        $delivery = $this->makeDelivery(['order_source' => 'llm']);

        $this->mockService();

        $this->runJob($delivery);

        Http::assertNothingSent(); // ด่านตายตัวไม่ผ่าน = ไม่เรียก decision (เกณฑ์ข้อ 4)
        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::DECISION_HOLD, $fresh->auto_send_decision);
        $this->assertSame('order_source_llm', $fresh->auto_send_reason);
        $this->assertNull($fresh->auto_send_scores); // ยังไม่ได้ยิง = ไม่มีคะแนน

        // โหมด	on → การ์ดพร้อมเหตุผลภาษาไทยสั้น ๆ (ห้ามแสดงรหัสเหตุผล) — จุดแก้ 6
        // จุดแก้ 3 ของใบสั่งแก้ 1: ข้อความต้องสะกดถูก ("เดา" ไม่ใช่ "เดอ")
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
        Bus::assertDispatched(SendDeliveryCard::class, function (SendDeliveryCard $job): bool {
            return str_contains($job->prefix, 'ยังไม่ส่งอัตโนมัติ')
                && str_contains($job->prefix, 'ระบบเดาออเดอร์จากแชท')
                && ! str_contains($job->prefix, 'เดออเดอร์')
                && ! str_contains($job->prefix, 'order_source_llm');
        });
    }

    // ── ด่านอายุงาน: งานค้างคิวนานต้องไม่ส่งเอง (ใบสั่งแก้ 4) ───────────────────
    // นับจากเวลาที่เก่าที่สุดระหว่างเวลาที่ลูกค้าส่งสลิป (ข้อความสลิป) กับเวลาที่ระบบตรวจเสร็จ
    // — คนอาจส่งของในแชทไปแล้วโดยไม่ได้กดปุ่ม → ให้คนเช็คแทน

    public function test_old_slip_holds_without_calling_decisions_or_line_and_dispatches_card(): void
    {
        Bus::fake();
        Http::fake(); // จับทุกการยิง — ด่านอายุงานไม่ผ่านต้องไม่มีการยิงเลย (ไม่เรียก decision)
        // ลูกค้าส่งสลิป + ระบบตรวจเสร็จ 20 นาทีที่แล้ว → เกินเพดาน 15 นาที
        $delivery = $this->makeDelivery();
        $delivery->slipVerification->forceFill(['created_at' => now()->subMinutes(20)])->save();
        $this->setSlipMessageTime($delivery, now()->subMinutes(20)->getTimestampMs());
        $delivery = $delivery->fresh()->load('slipVerification');

        $this->mockService(); // deliver ต้องไม่ถูกเรียก (ไม่เรียก LINE)

        $this->runJob($delivery);

        Http::assertNothingSent(); // ด่านอายุงานไม่ผ่าน = ไม่เรียก decision
        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::STATUS_RESERVED, $fresh->status); // ไม่ได้ส่งเอง
        $this->assertSame(AccountDelivery::DECISION_HOLD, $fresh->auto_send_decision);
        $this->assertSame('slip_too_old', $fresh->auto_send_reason);

        // การ์ดปุ่มหนึ่งใบ (สถานะยัง reserved → sendCard ใส่ปุ่มตามเดิม) + ป้ายเหตุผลไทยใหม่
        // (ป้ายเดิม "ให้คนกดส่งแทน" ชวนให้กดซ้ำ — ใบสั่งแก้ 4 เปลี่ยนเป็นเช็คแชทก่อน)
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => str_contains($job->prefix, 'ยังไม่ส่งอัตโนมัติ')
            && str_contains($job->prefix, 'สลิปค้างนาน')
            && str_contains($job->prefix, 'เช็คแชทก่อนว่าส่งของไปแล้วหรือยัง')
            && ! str_contains($job->prefix, 'slip_too_old')
            && ! str_contains($job->prefix, 'ให้คนกดส่งแทน'));
    }

    public function test_old_slip_message_with_fresh_slip_row_holds_without_calling_decisions_or_line(): void
    {
        Bus::fake();
        Http::fake();
        // ลูกค้าส่งสลิปไป 3 ชั่วโมงก่อน (เช่น ตอนระบบล่ม) แต่แถวสลิป+แถวงานเพิ่งถูกสร้างตอนฟื้น
        // → เวลาที่เก่าที่สุดคือเวลาที่ลูกค้าส่ง → เกินเพดาน → ให้คน ห้ามเรียก decision/LINE
        $delivery = $this->makeDelivery();
        $this->setSlipMessageTime($delivery, now()->subHours(3)->getTimestampMs());
        // created_at ของสลิปและแถวงานยังใหม่ (จาก setUp/makeDelivery)
        $delivery = $delivery->fresh()->load('slipVerification');

        $this->mockService(); // deliver ต้องไม่ถูกเรียก

        $this->runJob($delivery);

        Http::assertNothingSent(); // ด่านอายุงานไม่ผ่าน = ไม่เรียก decision
        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::STATUS_RESERVED, $fresh->status);
        $this->assertSame(AccountDelivery::DECISION_HOLD, $fresh->auto_send_decision);
        $this->assertSame('slip_too_old', $fresh->auto_send_reason);
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1); // การ์ดปุ่มหนึ่งใบให้คนเช็ค
    }

    public function test_old_slip_with_fresh_delivery_row_still_holds(): void
    {
        Bus::fake();
        Http::fake();
        // สลิปผ่านมากว่า 20 นาที แต่แถวงานส่งของเพิ่งถูกสร้าง (คิวค้างก่อน ReserveAccountStock
        // แล้วฟื้น) → อายุต้องวัดจากเวลาสลิป ไม่ใช่ created_at ของแถวงาน
        $delivery = $this->makeDelivery();
        $delivery->slipVerification->forceFill(['created_at' => now()->subMinutes(20)])->save();
        $this->setSlipMessageTime($delivery, now()->subMinutes(20)->getTimestampMs());
        $delivery->forceFill(['created_at' => now()])->save(); // แถวงานเพิ่งสร้าง
        $delivery = $delivery->fresh()->load('slipVerification');

        $this->mockService();

        $this->runJob($delivery);

        Http::assertNothingSent();
        $fresh = $delivery->fresh();
        $this->assertSame('slip_too_old', $fresh->auto_send_reason); // วัดจากเวลาสลิป ไม่ใช่แถวงาน
        $this->assertSame(AccountDelivery::DECISION_HOLD, $fresh->auto_send_decision);
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
    }

    public function test_off_mode_old_slip_gets_normal_card_without_audit(): void
    {
        Bus::fake();
        Http::fake();
        // โหมด off: ด่านอายุงานไม่ถูกประเมินเลย (กลับพฤติกรรมเดิมก่อนมีด่าน) — การ์ดปุ่มปกติ
        $this->bot->update(['auto_send_mode' => 'off']);
        $delivery = $this->makeDelivery();
        $delivery->slipVerification->forceFill(['created_at' => now()->subMinutes(20)])->save();
        $this->setSlipMessageTime($delivery, now()->subMinutes(20)->getTimestampMs());
        $delivery = $delivery->fresh()->load('slipVerification');

        $this->mockService();

        $this->runJob($delivery);

        Http::assertNothingSent();
        $fresh = $delivery->fresh();
        $this->assertNull($fresh->auto_send_decision); // off = ไม่มี audit (เกณฑ์ข้อ 4)
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => $job->prefix === ''); // การ์ดเหมือนเดิม
    }

    public function test_shadow_mode_old_slip_records_reason_but_card_stays_plain(): void
    {
        Bus::fake();
        Http::fake(); // ด่านอายุงานไม่ผ่าน → ต้องไม่มีการยิง
        $this->bot->update(['auto_send_mode' => 'shadow']);
        $delivery = $this->makeDelivery();
        $delivery->slipVerification->forceFill(['created_at' => now()->subMinutes(20)])->save();
        $this->setSlipMessageTime($delivery, now()->subMinutes(20)->getTimestampMs());
        $delivery = $delivery->fresh()->load('slipVerification');

        $this->mockService();

        $this->runJob($delivery);

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::DECISION_HOLD, $fresh->auto_send_decision); // shadow บันทึกเหตุผลใหม่ได้
        $this->assertSame('slip_too_old', $fresh->auto_send_reason);
        Http::assertNothingSent();

        // ข้อความการ์ดเหมือนเดิมทุกประการ (ไม่ชี้นำคนกด — ไม่แสดงป้ายเหตุผล) — เกณฑ์ข้อ 4
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => $job->prefix === '');
    }

    // ── ด่าน Decision ไม่ผ่าน/ล่ม/ช้า: ไม่ส่ง + การ์ด + ไม่เกิน 1 ยิง ─────────────

    public function test_decision_rejection_holds_and_dispatches_card_with_reason(): void
    {
        Bus::fake();
        Http::fake([
            'openrouter.ai/api/v1/decisions' => Http::response([
                'answers' => [
                    'order_matches_chat' => ['type' => 'noul', 'noul' => 0.5],
                    'has_anomaly_or_hold_signal' => ['type' => 'noul', 'noul' => 0.05],
                    'multiple_orders_ambiguous' => ['type' => 'noul', 'noul' => 0.03],
                ],
            ]),
        ]);
        $delivery = $this->makeDelivery();

        $this->mockService();

        $this->runJob($delivery);

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::STATUS_RESERVED, $fresh->status);
        $this->assertSame(AccountDelivery::DECISION_HOLD, $fresh->auto_send_decision);
        $this->assertSame('decision_low_match', $fresh->auto_send_reason);
        $this->assertSame(['match' => 0.5, 'risk' => 0.05, 'ambiguous' => 0.03], $fresh->auto_send_scores);

        Bus::assertDispatched(SendDeliveryCard::class, function (SendDeliveryCard $job): bool {
            return str_contains($job->prefix, 'ยังไม่ส่งอัตโนมัติ')
                && ! str_contains($job->prefix, 'decision_low_match');
        });
    }

    public function test_decision_connection_failure_holds_without_retry_and_alerts_human(): void
    {
        Bus::fake();
        // นับจำนวนครั้งที่พยายามยิง — connection exception ไม่ถูกบันทึกโดย Http fake
        // จึงนับจากในคอลแบ็กเอง: ต้อง===1 (ไม่มี retry) เพื่อพิสูจน์เกณฑ์ข้อ 5
        $attempts = 0;
        Http::fake([
            'openrouter.ai/api/v1/decisions' => function () use (&$attempts): never {
                $attempts++;

                throw new ConnectionException('timed out');
            },
        ]);
        $delivery = $this->makeDelivery();

        $this->mockService();

        $this->runJob($delivery);

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::DECISION_HOLD, $fresh->auto_send_decision);
        $this->assertSame('decision_connection', $fresh->auto_send_reason);

        $this->assertSame(1, $attempts, 'ต้องเรียก Decisions API ไม่เกิน 1 ครั้ง (ไม่มี retry)');
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
    }

    // ── LINE พัง: ไม่ส่งซ้ำ ไม่คืน stock คนได้การ์ดเสมอ (เกณฑ์ข้อ 6) ────────────

    public function test_line_4xx_failure_marks_auto_failed_does_not_retry_does_not_return_stock_and_alerts_human(): void
    {
        Bus::fake();
        $this->fakeDecisionApproved();
        $delivery = $this->makeDelivery();

        // deliver() พังชัดเจนก่อนถึงลูกค้า (LINE 4xx) → สถานะกลับ reserved ของยังจองไว้
        $this->mockService(function (AccountDelivery $d): void {
            $d->update(['status' => AccountDelivery::STATUS_RESERVED]);

            throw new LINEException('Failed to send LINE push: rejected', 400);
        });

        $this->runJob($delivery);

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::STATUS_RESERVED, $fresh->status);
        $this->assertSame(AccountDelivery::DECISION_AUTO_FAILED, $fresh->auto_send_decision);
        $this->assertSame('deliver_failed', $fresh->auto_send_reason);

        // การ์ดแจ้งคนพร้อมปุ่มกดส่ง/ยกเลิกได้ (สถานะยัง reserved → sendCard ใส่ปุ่มตามเดิม)
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => str_contains($job->prefix, 'ส่งอัตโนมัติไม่สำเร็จ'));
    }

    public function test_line_5xx_or_timeout_marks_auto_unknown_alerts_human_without_cancel(): void
    {
        Bus::fake();
        $this->fakeDecisionApproved();
        $delivery = $this->makeDelivery();

        // ผลกำกวม (LINE 5xx/หมดเวลา) → ไม่รู้ว่าถึงลูกค้าหรือยัง ห้ามกลับ reserved
        $this->mockService(function (AccountDelivery $d): void {
            $d->update(['status' => AccountDelivery::STATUS_DELIVERY_UNKNOWN]);

            throw new LINEException('Failed to send LINE push: server error', 500);
        });

        $this->runJob($delivery);

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::STATUS_DELIVERY_UNKNOWN, $fresh->status);
        $this->assertSame(AccountDelivery::DECISION_AUTO_UNKNOWN, $fresh->auto_send_decision);
        $this->assertSame('deliver_unknown', $fresh->auto_send_reason);

        // การ์ดเตือนเช็คแชท (ไม่มีปุ่ม — sendCard วาง keyboard=null ให้สถานะนี้) + ไม่เรียก cancel()
        // จุดแก้ 3 ของใบสั่งแก้ 1: ภาษาต้องอ่านง่าย ("ไม่แน่ใจว่าของถึงลูกค้าหรือยัง")
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => str_contains($job->prefix, 'ไม่แน่ใจว่าของถึงลูกค้า')
            && ! str_contains($job->prefix, 'ผลกำกวม')
            && ! str_contains($job->prefix, 'คืนเข้า stock'));
    }

    public function test_already_handled_delivery_skips_silently_without_duplicate_card(): void
    {
        Bus::fake();
        $this->fakeDecisionApproved();
        $delivery = $this->makeDelivery();

        // คนกดปุ่มไปก่อนจ็อบถึง — deliver() โยน DeliveryAlreadyHandledException
        $this->mockService(function (): void {
            throw new DeliveryAlreadyHandledException('delivered');
        });

        $this->runJob($delivery);

        // ต้องจบเงียบ ๆ ไม่ยิงการ์ดซ้ำ (กันสองใบต่องาน)
        Bus::assertNotDispatched(SendDeliveryCard::class);
    }

    // ── สวิตช์: สลับเป็น off ระหว่างงานรอคิว (เกณฑ์ข้อ 7) ────────────────────────

    public function test_toggling_off_mid_queue_prevents_auto_send(): void
    {
        Bus::fake();
        Http::fake(); // จับทุกการยิง — โหมด off ต้องไม่เรียกอะไรเลย
        $delivery = $this->makeDelivery();

        // จ็อบถูกส่งตอนโหมด	on แต่สลับเป็น off ก่อนจ็อบรัน → อ่านสดจากฐานต้องเห็น off
        $this->bot->update(['auto_send_mode' => 'off']);

        $this->mockService();

        $this->runJob($delivery);

        Http::assertNothingSent();
        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::STATUS_RESERVED, $fresh->status);
        $this->assertNull($fresh->auto_send_decision); // โหมด off = พฤติกรรมเดิม ไม่มี audit
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1); // กลับไปการ์ดปุ่มเดิม
    }

    // ── งานตายกลางทาง (จุดแก้ 2): failed() ออกการ์ดให้คนเสมอ อ่านสถานะล่าสุด ──────

    public function test_failed_alerts_human_with_review_card_when_still_reserved(): void
    {
        Bus::fake();
        $delivery = $this->makeDelivery();

        (new ProcessAutoDelivery($delivery->id))->failed(new \RuntimeException('worker died'));

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::DECISION_HOLD, $fresh->auto_send_decision);
        $this->assertSame('job_died', $fresh->auto_send_reason);
        // สถานะยัง reserved → การ์ดรีวิวปกติ (พร้อมปุ่ม) ไม่มีคำเตือนกำกวม
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => $job->prefix === '');
    }

    public function test_failed_warns_check_chat_without_buttons_when_status_unknown(): void
    {
        Bus::fake();
        $delivery = $this->makeDelivery();
        $delivery->update(['status' => AccountDelivery::STATUS_DELIVERY_UNKNOWN]);

        (new ProcessAutoDelivery($delivery->id))->failed(new \RuntimeException('worker died mid-push'));

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::DECISION_AUTO_UNKNOWN, $fresh->auto_send_decision);
        $this->assertSame('job_died_unknown', $fresh->auto_send_reason);
        // ผลกำกวม → เตือนเช็คแชท ห้ามส่งซ้ำ (Prefix เตือน → sendCard ไม่มีปุ่ม)
        // จุดแก้ 3 ของใบสั่งแก้ 1: ภาษาต้องอ่านง่าย
        Bus::assertDispatched(SendDeliveryCard::class, fn (SendDeliveryCard $job): bool => str_contains($job->prefix, 'ไม่แน่ใจว่าของถึงลูกค้า')
            && ! str_contains($job->prefix, 'ผลกำกวม'));
    }

    // ── QA รอบ 1 ข้อ 2: บันทึกผลล้ม การ์ดต้องไม่หาย + ห้ามเขียนทับงานที่คนส่ง ──────

    public function test_failed_still_dispatches_card_when_audit_update_fails(): void
    {
        // QA ข้อ 2: การเขียน audit ล้ม (ฐานพัง) ต้องไม่กลืนการสั่งการ์ด — คนต้องได้การ์ดเสมอ
        Bus::fake();
        $delivery = $this->makeDelivery();

        // จำลองฐานพังเฉพาะการเขียนผลตัดสิน: ยิง Model::updating ให้โยน (การอ่านยังปกติ)
        // สลับ event dispatcher ชั่วคราวแล้วคืนค่าเดิมใน finally เพื่อไม่ให้รั่วไปเทสต์อื่น
        $original = AccountDelivery::getEventDispatcher();
        $dispatcher = new \Illuminate\Events\Dispatcher($this->app);
        AccountDelivery::setEventDispatcher($dispatcher);
        $dispatcher->listen('eloquent.updating: '.AccountDelivery::class, function (): void {
            throw new \RuntimeException('audit write failed');
        });

        try {
            (new ProcessAutoDelivery($delivery->id))->failed(new \RuntimeException('worker died'));
        } catch (\Throwable $e) {
            // โค้ดเดิม (bdfd7ba3): exception จากการเขียน audit ภาษากลับมาที่ผู้เรียก
            // และการ์ดไม่เคยถูกสั่ง — จับไว้เพื่อให้เทสต์ล้มแบบอ่านง่าย ไม่ใช่ error
            $this->fail("การเขียน audit ล้มแล้วการ์ดหาย: {$e->getMessage()}");
        } finally {
            AccountDelivery::setEventDispatcher($original);
        }

        // การสั่งการ์ดต้องถึงกระนั้น (เทสต์นี้ล้มบน bdfd7ba3 เพราะ exception กลืนการสั่งการ์ด)
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
    }

    public function test_failed_does_not_overwrite_human_sent_job(): void
    {
        // QA ข้อ 5: งานที่คนส่งเอง (confirmed_by ไม่ใช่ Auto) ห้ามถูกบันทึกว่าระบบส่งเอง
        // และห้ามออกการ์ด "ส่งของอัตโนมัติแล้ว" ซ้ำ
        Bus::fake();
        $delivery = $this->makeDelivery();
        $delivery->update([
            'status' => AccountDelivery::STATUS_DELIVERED,
            'confirmed_by' => 'Staff',
            'delivered_at' => now(),
        ]);

        (new ProcessAutoDelivery($delivery->id))->failed(new \RuntimeException('worker died after human send'));

        $fresh = $delivery->fresh();
        $this->assertNull($fresh->auto_send_decision, 'งานที่คนส่งห้ามถูกเขียนทับเป็น auto_sent');
        Bus::assertNotDispatched(SendDeliveryCard::class);
    }

    public function test_failed_marks_auto_sent_only_when_system_sent_it(): void
    {
        // ตัวควบคุม: ระบบส่งเองจริง (confirmed_by = Auto) → ยังต้องบันทึก + การ์ดใบเดียว
        Bus::fake();
        $delivery = $this->makeDelivery();
        $delivery->update([
            'status' => AccountDelivery::STATUS_DELIVERED,
            'confirmed_by' => 'Auto',
            'delivered_at' => now(),
        ]);

        (new ProcessAutoDelivery($delivery->id))->failed(new \RuntimeException('worker died mid-push'));

        $fresh = $delivery->fresh();
        $this->assertSame(AccountDelivery::DECISION_AUTO_SENT, $fresh->auto_send_decision);
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
    }

    // ── QA รอบ 1: ตาข่ายสุดท้าย — คิวล่มทั้งเส้นทาง ยังได้การ์ดจาก delivery:remind ───

    public function test_queue_down_on_both_paths_still_gets_full_card_from_delivery_remind(): void
    {
        // QA ข้อ 1 (ไม่แก้เส้นทาง เพราะเป็นพฤติกรรมเดิมใน main): งานโหมด on ที่
        // ProcessAutoDelivery ตายและคิวล่มทั้งสองเส้นทาง ( Process + fallback) งาน
        // จะค้าง reserved ไม่มีการ์ด — รอบถัดไป delivery:remind ต้องส่งการ์ดเต็ม
        // พร้อมปุ่มตามให้ได้จริง
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 111]])]);

        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->create([
            'user_id' => $user->id, 'channel_type' => 'line',
            'auto_delivery_enabled' => true, 'auto_send_mode' => 'on',
        ]);
        $bot->user->getOrCreateSettings()->update(['quiet_hours_enabled' => false]);
        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id, 'type' => 'telegram', 'name' => 'แจ้งออเดอร์',
            'enabled' => true, 'trigger_condition' => 'always',
            'config' => ['access_token' => 'TOK', 'chat_id' => '999'],
        ]);
        $conv = Conversation::factory()->line()->create(['bot_id' => $bot->id]);
        $slip = SlipVerification::create([
            'bot_id' => $bot->id, 'conversation_id' => $conv->id,
            'trans_ref' => 'TXN-REMIN-1', 'amount' => 1100,
            'status' => 'passed', 'order_source' => 'summary',
        ]);
        $delivery = AccountDelivery::create([
            'bot_id' => $bot->id, 'conversation_id' => $conv->id,
            'slip_verification_id' => $slip->id, 'status' => AccountDelivery::STATUS_RESERVED,
            'amount' => 1100,
        ]);
        $delivery->items()->create([
            'product_name' => 'Nolimit ส่วนตัว', 'kind' => AccountDeliveryItem::KIND_STOCK,
            'qty' => 1, 'status' => AccountDeliveryItem::ST_RESERVED, 'stock_item_id' => 4501,
        ]);
        $delivery->forceFill(['created_at' => now()->subHours(2)])->save();

        // คิวล่มทั้งสองเส้นทาง: ProcessAutoDelivery::dispatchSafely พังตอนส่ง
        // ProcessAutoDelivery และถอยไป SendDeliveryCard ที่พังตาม → การ์ดไม่ออก
        $calls = [];
        $dispatcher = Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->andReturnUsing(function (object $job) use (&$calls): null {
            $calls[] = $job::class;
            throw new \RuntimeException('queue down');
        });
        $this->app->instance(Dispatcher::class, $dispatcher);

        (new ProcessAutoDelivery($delivery->id))->handle(
            app(AccountDeliveryService::class),
            app(AutoDeliveryEligibility::class),
            app(DeliveryDecisionsService::class),
        );

        // ทั้งสองเส้นทางพัง → ไม่มีการ์ดออกเลย (ยืนยันสถานการณ์ที่ใบสั่งระบุ)
        Http::assertNothingSent();

        // ตาข่ายสุดท้าย: รอบถัดไป delivery:remind ต้องส่งการ์ดเต็มพร้อมปุ่มได้จริง
        $this->artisan('delivery:remind')->assertSuccessful();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'sendMessage')
            && str_contains($r['text'] ?? '', 'พร้อมส่งสินค้า'));
        $this->assertNotNull($delivery->fresh()->last_reminded_at);
    }

    // ── dispatch ไม่สำเร็จ: ถอยไป SendDeliveryCard ทันที (จุดแก้ 2) ──────────────

    public function test_dispatch_failure_falls_back_to_send_delivery_card(): void
    {
        $delivery = $this->makeDelivery();

        $calls = [];
        $dispatcher = Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->andReturnUsing(function (object $job) use (&$calls): null {
            $calls[] = $job::class;
            if (count($calls) === 1) {
                throw new \RuntimeException('queue down'); // คิวล่มตอนยิง ProcessAutoDelivery
            }

            return null;
        });
        $this->app->instance(Dispatcher::class, $dispatcher);

        ProcessAutoDelivery::dispatchSafely($delivery->id, false, '');

        // ยิง ProcessAutoDelivery พัง → ถอยไป SendDeliveryCard ทันที (คนได้การ์ดเสมอ)
        $this->assertSame([ProcessAutoDelivery::class, SendDeliveryCard::class], $calls);
    }

    // ── QA รอบ 2: handleDeliverFailure() — ทุกเคสวิ่งผ่าน handle() จริง ─────────────
    // จำลอง deliver() และการเขียนผลตัดสินล้ม: การเขียนผลล้มต้องไม่กลืนการสั่งการ์ด
    // และงานที่คนส่งเองห้ามถูกเขียนทับ (ไฟล์ QA รอบ 2: Qa2HandleDeliverFailureTest)

    /**
     * @param  array<string, mixed>  $after  สถานะที่ deliver() ทิ้งไว้ก่อนโยน/คืน
     * @param  \Throwable|null  $throw  exception ที่ deliver() โยน (null = ส่งสำเร็จ)
     */
    private function runDeliverFailureScenario(array $after, ?\Throwable $throw, bool $auditFails): AccountDelivery
    {
        $delivery = $this->makeDelivery();

        $service = Mockery::mock(AccountDeliveryService::class);
        $service->shouldReceive('deliver')->once()->andReturnUsing(function (AccountDelivery $d) use ($after, $throw): void {
            AccountDelivery::whereKey($d->id)->update($after); // query builder — ไม่ยิง model events
            if ($throw !== null) {
                throw $throw;
            }
        });

        $original = AccountDelivery::getEventDispatcher();
        if ($auditFails) {
            $dispatcher = new \Illuminate\Events\Dispatcher($this->app);
            AccountDelivery::setEventDispatcher($dispatcher);
            $dispatcher->listen('eloquent.updating: '.AccountDelivery::class, function (AccountDelivery $m): void {
                if ($m->isDirty('auto_send_decision')) {
                    throw new \RuntimeException('audit write failed');
                }
            });
        }
        try {
            (new ProcessAutoDelivery($delivery->id))->handle(
                $service, app(AutoDeliveryEligibility::class), app(DeliveryDecisionsService::class),
            );
        } finally {
            AccountDelivery::setEventDispatcher($original);
        }

        return $delivery->fresh();
    }

    public function test_sent_then_audit_fails_still_one_card_not_ready_to_send(): void
    {
        Bus::fake();
        $this->fakeDecisionApproved();
        $d = $this->runDeliverFailureScenario(['status' => 'delivered', 'confirmed_by' => 'Auto'], null, true);
        Bus::assertDispatchedTimes(SendDeliveryCard::class, 1);
        $text = app(AccountDeliveryService::class)->cardTextForTesting($d->load('items', 'conversation'));
        $this->assertStringNotContainsString('พร้อมส่งสินค้า', $text);
    }

    public function test_line_rejects_then_audit_fails_still_gets_failed_card(): void
    {
        Bus::fake();
        $this->fakeDecisionApproved();
        $this->runDeliverFailureScenario(['status' => 'reserved'], new LINEException('rejected', 400), true);
        Bus::assertDispatched(SendDeliveryCard::class, fn ($j) => $j->prefix === ProcessAutoDelivery::PREFIX_FAILED);
    }

    public function test_line_unknown_then_audit_fails_still_gets_unknown_card(): void
    {
        Bus::fake();
        $this->fakeDecisionApproved();
        $this->runDeliverFailureScenario(['status' => 'delivery_unknown'], new LINEException('server', 500), true);
        Bus::assertDispatched(SendDeliveryCard::class, fn ($j) => $j->prefix === ProcessAutoDelivery::PREFIX_UNKNOWN);
    }

    public function test_deliver_error_after_staff_sent_keeps_staff_record_and_no_card(): void
    {
        Bus::fake();
        $this->fakeDecisionApproved();
        $d = $this->runDeliverFailureScenario(['status' => 'delivered', 'confirmed_by' => 'Staff'], new \RuntimeException('db blip'), false);
        $this->assertNull($d->auto_send_decision);
        Bus::assertNotDispatched(SendDeliveryCard::class);
    }
}
