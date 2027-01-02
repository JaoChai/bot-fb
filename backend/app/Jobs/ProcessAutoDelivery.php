<?php

namespace App\Jobs;

use App\Exceptions\DeliveryAlreadyHandledException;
use App\Models\AccountDelivery;
use App\Models\Bot;
use App\Services\Delivery\AccountDeliveryService;
use App\Services\Delivery\AutoDeliveryEligibility;
use App\Services\Delivery\DeliveryDecisionsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * จ็อบประสานงานส่งของแทนคน (แผน Task 4): อ่านโหมดสดจากฐาน → ด่านตายตัว G1–G7
 * → ด่าน Decision (veto-only) → deliver() จริง (โหมด on) → การ์ด Telegram ใบเดียวต่องาน
 *
 * tries=1: ห้าม framework retry เด็ดขาด (กันส่งซ้ำหาก worker ตายหลัง push)
 * ห้ามเรียก cancel() ทุกกรณี — การคืนสต็อกต้องเป็นการตัดสินใจของคน (dx → dz) เท่านั้น
 */
class ProcessAutoDelivery implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** พังชัดเจนก่อนถึงลูกค้า (LINE 4xx / pre-push check fail) — ของยังจองไว้ กดส่งหรือยกเลิกได้ */
    public const PREFIX_FAILED = "<b>ส่งอัตโนมัติไม่สำเร็จ — ของยังจองไว้ กดส่งหรือยกเลิกได้</b>\n\n";

    /** ผลกำกวม (LINE 5xx / หมดเวลา / DB พังหลัง push) — ของอาจถึงลูกค้าแล้ว เช็คแชทก่อน ห้ามส่งซ้ำ/คืนสต็อก */
    public const PREFIX_UNKNOWN = "🚨 <b>ส่งอัตโนมัติแล้ว แต่ไม่แน่ใจว่าของถึงลูกค้าหรือยัง — เช็คแชทลูกค้าก่อน</b>\n"
        ."ของอาจถึงมือลูกค้าแล้ว ห้ามกดส่งซ้ำเองก่อนเช็คแชท และห้ามคืนของเข้าสต๊อก\n\n";

    public function __construct(
        public readonly int $deliveryId,
        public readonly bool $hasDuplicateWarning = false,
        public readonly string $duplicatePrefix = '',
    ) {}

    public function handle(
        AccountDeliveryService $deliveryService,
        AutoDeliveryEligibility $eligibility,
        DeliveryDecisionsService $decisions,
    ): void {
        $delivery = AccountDelivery::with('items', 'bot', 'conversation', 'slipVerification')->find($this->deliveryId);
        if (! $delivery) {
            return;
        }

        // G0 — อ่านโหมดสดจากฐาน: สลับเป็น off ระหว่างงานรอคิวต้องมีผลทันที (เกณฑ์ข้อ 7)
        $bot = Bot::whereKey($delivery->bot_id)->first();
        $mode = (string) ($bot?->auto_send_mode ?? 'off');

        if (! in_array($mode, ['shadow', 'on'], true)
            || ! config('delivery.enabled')
            || ! $bot?->auto_delivery_enabled
            || $delivery->status !== AccountDelivery::STATUS_RESERVED) {
            // off / ยังไม่พร้อม / งานถูกคนจัดการไปแล้ว → กลับพฤติกรรมเดิม: การ์ดปุ่มปกติ
            SendDeliveryCard::dispatchSafely($delivery->id, $this->duplicatePrefix);

            return;
        }

        // ด่านตายตัว G1–G7: ไม่ผ่านแม้ข้อเดียว = หยุดทันที ไม่เรียก Decisions API ไม่ส่งเอง
        $verdict = $eligibility->evaluate($delivery, $this->hasDuplicateWarning);
        if (! $verdict['eligible']) {
            $delivery->update([
                'auto_send_decision' => AccountDelivery::DECISION_HOLD,
                'auto_send_reason' => $verdict['reason'],
            ]);
            SendDeliveryCard::dispatchSafely($delivery->id, $this->cardPrefix($mode, AutoDeliveryEligibility::labelFor($verdict['reason'])));

            return;
        }

        // ด่าน Decision (veto-only): 1 POST fail-closed — สั่งให้หยุดได้ สั่งให้ส่งเองไม่ได้
        $result = $decisions->evaluate($delivery);
        $delivery->update([
            'auto_send_scores' => $result['scores'],
            'auto_send_model' => $result['model'],
            'auto_send_latency_ms' => $result['latency_ms'],
        ]);

        if (! $result['approved']) {
            $delivery->update([
                'auto_send_decision' => AccountDelivery::DECISION_HOLD,
                'auto_send_reason' => $result['reason'],
            ]);
            SendDeliveryCard::dispatchSafely($delivery->id, $this->cardPrefix($mode, DeliveryDecisionsService::labelFor($result['reason'])));

            return;
        }

        // โหมดซ้อม: บันทึกผลตัดสินแต่ไม่ส่งจริง การ์ดเหมือนเดิมทุกประการ (ไม่ชี้นำคนกด)
        if ($mode === 'shadow') {
            $delivery->update([
                'auto_send_decision' => AccountDelivery::DECISION_WOULD_SEND,
                'auto_send_reason' => 'ok',
            ]);
            SendDeliveryCard::dispatchSafely($delivery->id, $this->duplicatePrefix);

            return;
        }

        // โหมด on + ผ่านทุกด่าน → ส่งจริง (deliver() มี row lock + LINE retry key กันส่งซ้ำในตัวเอง)
        try {
            $deliveryService->deliver($delivery, 'Auto');
            $delivery->update([
                'auto_send_decision' => AccountDelivery::DECISION_AUTO_SENT,
                'auto_send_reason' => 'ok',
            ]);
            SendDeliveryCard::dispatchSafely($delivery->id);
        } catch (DeliveryAlreadyHandledException) {
            // คนกดปุ่มไปก่อนจ็อบถึง — จบเงียบ ไม่ยิงการ์ดซ้ำ (กันสองใบต่องาน)
            return;
        } catch (\Throwable $e) {
            Log::error('Delivery: auto-send deliver failed', [
                'delivery_id' => $delivery->id, 'error' => $e->getMessage(),
            ]);
            $this->handleDeliverFailure($delivery->id);
        }
    }

    /**
     * Worker ตายกลางทาง (tries=1 → ไม่มี retry) — คนต้องได้การ์ดเสมอ และการ์ด
     * อ่านสถานะล่าสุด: ถ้าผลกำกวมต้องเตือนเช็คแชทและไม่มีปุ่ม (จุดแก้ 2 ของใบสั่ง)
     */
    public function failed(\Throwable $e): void
    {
        Log::error('Delivery: auto-send job died', [
            'delivery_id' => $this->deliveryId, 'error' => $e->getMessage(),
        ]);

        $delivery = AccountDelivery::find($this->deliveryId);
        if ($delivery === null) {
            return;
        }

        $fresh = $delivery->fresh();
        $status = $fresh->status;

        if (in_array($status, [AccountDelivery::STATUS_DELIVERING, AccountDelivery::STATUS_DELIVERY_UNKNOWN], true)) {
            $this->recordAudit($fresh, [
                'auto_send_decision' => AccountDelivery::DECISION_AUTO_UNKNOWN,
                'auto_send_reason' => 'job_died_unknown',
            ]);
            SendDeliveryCard::dispatchSafely($this->deliveryId, self::PREFIX_UNKNOWN);

            return;
        }

        if ($status === AccountDelivery::STATUS_DELIVERED) {
            // ส่งสำเร็จแล้วแต่จ็อบตายเป็นก่อนบันทึกผล — เฉพาะระบบส่งเอง (Auto) เท่านั้น
            // ที่บันทึกผล+ การ์ดแจ้งส่งเอง งานที่คนส่งเองห้ามเขียนทับและห้ามออกการ์ดซ้ำ
            if ($fresh->confirmed_by !== 'Auto') {
                return;
            }
            $this->recordAudit($fresh, [
                'auto_send_decision' => AccountDelivery::DECISION_AUTO_SENT,
                'auto_send_reason' => 'ok',
            ]);
            SendDeliveryCard::dispatchSafely($this->deliveryId);

            return;
        }

        if ($status === AccountDelivery::STATUS_CANCELED) {
            return; // คนยกเลิกไปแล้ว — ไม่ต้องแจ้งซ้ำ
        }

        // ยัง reserved/reserving/failed — การ์ดรีวิวปกติ (มีปุ่ม) บันทึก hold ถ้ายังไม่บันทึก
        if ($fresh->auto_send_decision === null) {
            $this->recordAudit($fresh, [
                'auto_send_decision' => AccountDelivery::DECISION_HOLD,
                'auto_send_reason' => 'job_died',
            ]);
        }
        SendDeliveryCard::dispatchSafely($this->deliveryId, $this->duplicatePrefix);
    }

    /**
     * deliver() โยน exception: อ่านสถานะที่งานทิ้งไว้แล้วแยกจัดการ (แผน §1.5)
     * reserved = พังชัดเจน (กดส่ง/ยกเลิกต่อได้), delivering/delivery_unknown = กำกวม (เช็คแชทก่อน)
     */
    private function handleDeliverFailure(int $deliveryId): void
    {
        $fresh = AccountDelivery::whereKey($deliveryId)->first();
        $status = $fresh?->status;

        if ($status === AccountDelivery::STATUS_RESERVED) {
            $this->recordAudit($fresh, [
                'auto_send_decision' => AccountDelivery::DECISION_AUTO_FAILED,
                'auto_send_reason' => 'deliver_failed',
            ]);
            SendDeliveryCard::dispatchSafely($deliveryId, self::PREFIX_FAILED);

            return;
        }

        if ($status === AccountDelivery::STATUS_DELIVERED) {
            // deliver สำเร็จแต่บันทึกผลพัง — เฉพาะระบบส่งเอง (Auto) เท่านั้นที่บันทึกผล+ การ์ด
            // งานที่คนส่งเองห้ามเขียนทับและห้ามออกการ์ดซ้ำ
            if ($fresh?->confirmed_by !== 'Auto') {
                return;
            }
            $this->recordAudit($fresh, [
                'auto_send_decision' => AccountDelivery::DECISION_AUTO_SENT,
                'auto_send_reason' => 'ok',
            ]);
            SendDeliveryCard::dispatchSafely($deliveryId);

            return;
        }

        // delivering / delivery_unknown / อื่น ๆ — ผลกำกวม: ห้ามกลับ reserved ห้ามคืนสต็อก
        $this->recordAudit($fresh, [
            'auto_send_decision' => AccountDelivery::DECISION_AUTO_UNKNOWN,
            'auto_send_reason' => 'deliver_unknown',
        ]);
        SendDeliveryCard::dispatchSafely($deliveryId, self::PREFIX_UNKNOWN);
    }

    /**
     * จุดแก้ 1 ของใบสั่งแก้ 2: การเขียนผลตัดสิน (audit) ล้มต้องไม่กลืนการสั่งการ์ด
     * — คนต้องได้การ์ดเสมอ จึงจับ exception ไว้และบันทึก log แทนการให้พังลามออกนอกเมธอด
     */
    private function recordAudit(?AccountDelivery $delivery, array $attributes): void
    {
        if ($delivery === null) {
            return;
        }

        try {
            $delivery->update($attributes);
        } catch (\Throwable $e) {
            Log::error('Delivery: auto-send audit write failed — card still dispatched', [
                'delivery_id' => $delivery->getKey(), 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Prefix การ์ด: โหมด on = เหตุผลภาษาไทยสั้น ๆ (ห้ามแสดงรหัสเหตุผล — จุดแก้ 6),
     * โหมด shadow/off = คำเตือนยอดซ้ำเท่านั้น (ไม่ชี้นำคนกด)
     */
    private function cardPrefix(string $mode, string $label): string
    {
        if ($mode !== 'on' || $label === '') {
            return $this->duplicatePrefix;
        }

        return "<b>ยังไม่ส่งอัตโนมัติ — รบกวนคนเช็ค</b>\nเหตุผล: {$label}\n\n".$this->duplicatePrefix;
    }

    /**
     * ยิงแบบไม่พังลาม flow: ถ้าคิวล่มให้ถอยไป SendDeliveryCard ทันที
     * เพื่อไม่ให้งานเงียบ — คนต้องได้การ์ดเสมอ (จุดแก้ 2 ของใบสั่ง)
     */
    public static function dispatchSafely(int $deliveryId, bool $hasDuplicateWarning = false, string $duplicatePrefix = ''): void
    {
        try {
            self::dispatch($deliveryId, $hasDuplicateWarning, $duplicatePrefix);
        } catch (\Throwable $e) {
            Log::error('Delivery: auto-send dispatch failed — falling back to card', [
                'delivery_id' => $deliveryId, 'error' => $e->getMessage(),
            ]);
            SendDeliveryCard::dispatchSafely($deliveryId, $duplicatePrefix);
        }
    }
}
