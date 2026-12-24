<?php

namespace App\Console\Commands;

use App\Models\Message;
use App\Services\Payment\PaymentClaimAlertService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * ส่งการ์ด "ลูกค้าแจ้งว่าโอนแล้วตอนร้านปิด" ซ้ำทุก 5 นาที สำหรับ claim ที่ยัง
 * alert=true และยังไม่ได้ส่ง (Telegram ล้มตอนแจ้งครั้งแรก) — ไม่ส่งข้อความ
 * ปิดร้านซ้ำ ไม่เรียกโมเดล เกิน 7 วันหรือเงินยืนยันแล้วจะหยุดเอง (ใน service)
 */
class ResendPaymentClaimAlerts extends Command
{
    protected $signature = 'payment:resend-claim-alerts';

    protected $description = 'Resend failed closed-hours payment claim alerts (Telegram card only)';

    public function handle(PaymentClaimAlertService $alerts): int
    {
        $pending = Message::where('sender', 'user')
            ->where('created_at', '>=', now()->subDays(7))
            ->where('metadata->payment_claim->alert', true)
            ->where('metadata->payment_claim->sent', false)
            ->orderByDesc('id')->limit(50)->get();

        foreach ($pending as $message) {
            try {
                $alerts->send($message);
            } catch (\Throwable $e) {
                Log::warning('Payment claim resend failed', [
                    'message_id' => $message->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return Command::SUCCESS;
    }
}
