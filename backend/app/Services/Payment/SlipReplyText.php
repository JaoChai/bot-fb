<?php

namespace App\Services\Payment;

use App\Models\Bot;
use App\Services\LineWebhook\LineWebhookResponseService;
use App\Services\ResponseHoursService;

/**
 * ข้อความสลิปตามสถานะร้าน — ตอนร้านปิด (นอกเวลา/วันปิด/วันหยุด) ห้ามใช้ข้อความ
 * "ส่งใน 5-10 นาที" กับลูกค้า ใช้ข้อความคงที่บอกว่าของจะออกหลังร้านเปิด
 * เวลาร้านเปิดคงใช้ค่าที่บอทตั้งเอง (slip_success_message / slip_fail_message) ตามเดิม
 *
 * SUCCESS_CLOSED ยังต้องถูกด่านหลังบ้านอ่านได้เหมือนข้อความสำเร็จปกติ:
 * PaymentMessageDetector (isVerifySuccessMessage/parseVerifyData), Flex conversion,
 * orders:backfill-from-messages และ flow plugin trigger ([ยืนยันชำระเงิน])
 */
final class SlipReplyText
{
    /** ใช้ตอนร้านปิด — โครงข้อความต้องตรง trigger_condition ของ plugin ออเดอร์ (เงินเข้าแล้ว+ยอด+✅ / ออเดอร์ / ส่งใน+ระยะเวลา) */
    public const SUCCESS_CLOSED = "เงินเข้าแล้ว {amount} บาท ✅\nออเดอร์: {order_summary}\nส่งในเวลาทำการ หลังร้านเปิด (ตอนนี้ร้านปิดอยู่) ขอบคุณครับ\n[ยืนยันชำระเงิน]";

    public const FAIL_CLOSED = 'ได้รับสลิปแล้วครับ 🙏 ตอนนี้ร้านปิดทำการ ทีมงานจะตรวจยอดและยืนยันให้เมื่อร้านเปิดครับ';

    public function __construct(
        private readonly ResponseHoursService $hours,
    ) {}

    /**
     * true เมื่อตอนนี้ร้านปิด (นอกเวลา, วันปิด, วันหยุด)
     */
    public function isClosed(Bot $bot): bool
    {
        return ! $this->hours->checkResponseHours($bot)['allowed'];
    }

    /**
     * ข้อความสำเร็จ: ปิด = คงที่บอกว่าของออกหลังร้านเปิด; เปิด = ค่าที่ตั้ง ?: template เดิม
     */
    public function success(Bot $bot, float $amount, ?string $summary): string
    {
        $placeholders = ['{amount}', '{order_summary}'];
        $values = [number_format($amount), $summary ?? '-'];

        if ($this->isClosed($bot)) {
            return str_replace($placeholders, $values, self::SUCCESS_CLOSED);
        }

        $template = $bot->settings?->slip_success_message
            ?: LineWebhookResponseService::SLIP_SUCCESS_TEMPLATE;

        return str_replace($placeholders, $values, $template);
    }

    /**
     * ข้อความไม่ผ่าน: ปิด = คงที่บอกว่าทีมจะตรวจตอนเปิดร้าน; เปิด = ค่าที่ตั้ง ?: template เดิม
     */
    public function fail(Bot $bot): string
    {
        if ($this->isClosed($bot)) {
            return self::FAIL_CLOSED;
        }

        return $bot->settings?->slip_fail_message
            ?: LineWebhookResponseService::SLIP_FAIL_TEMPLATE;
    }
}
