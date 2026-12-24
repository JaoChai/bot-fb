<?php

namespace App\Services\Payment;

use App\Models\Message;
use Illuminate\Support\Facades\Cache;

/**
 * ส่งการ์ด "ลูกค้าแจ้งว่าโอนแล้วตอนร้านปิด — ยังไม่ได้ตรวจเงิน" ให้ทีม
 * ใช้ทั้งจาก webhook (ทันทีหลัง commit) และจากคำสั่งตั้งเวลา payment:resend-claim-alerts
 * ที่ส่งซ้ำทุก 5 นาที — ล็อกต่อข้อความบน cache store database (store เดียวกับ mutex
 * ของ scheduler — routes/console.php Schedule::useCache('database')) กันสองทางส่งชนกัน
 */
final class PaymentClaimAlertService
{
    public function __construct(private readonly SlipVerificationService $slips) {}

    public function send(Message $message): void
    {
        // store database แบบเดียวกับ mutex ของ scheduler; กัน webhook กับ scheduler ส่งชนกัน
        Cache::store('database')->lock("payment-claim-alert:{$message->id}", 180)->get(function () use ($message) {
            $fresh = Message::find($message->id);
            $claim = $fresh?->metadata['payment_claim'] ?? null;
            if (! is_array($claim) || empty($claim['alert']) || ! empty($claim['sent'])) {
                return;
            }
            $conversation = $fresh->conversation;
            $bot = $conversation?->bot;
            if ($bot === null) {
                return;
            }
            $metadata = $fresh->metadata;
            // R2-1: ผูกกับใบที่ลูกค้าแจ้ง (summary_id) — ใบนั้นจ่ายแล้ว/เกิน 7 วัน = เลิกส่ง,
            // ยังไม่จ่าย = ส่งด้วยยอดใบนั้นเท่านั้น (ไม่ใช่ใบค้างล่าสุด)
            $claimSummaryId = is_numeric($claim['summary_id'] ?? null) ? (int) $claim['summary_id'] : null;
            $expected = $this->slips->findCarriedOverPayment($bot, $conversation, null, false, true, $claimSummaryId);
            if ($expected === null) {
                $metadata['payment_claim']['alert'] = false;
            } elseif ($this->slips->notifyPaymentClaim($bot, $conversation, (float) $expected['total'], (string) $fresh->content)) {
                $metadata['payment_claim']['sent'] = true;
            } else {
                return; // คง alert=true ให้รอบถัดไป
            }
            $fresh->update(['metadata' => $metadata]);
        });
    }
}
