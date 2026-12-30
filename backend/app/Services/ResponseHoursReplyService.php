<?php

namespace App\Services;

use App\Models\Bot;
use App\Models\Conversation;
use App\Services\Chat\LineReplyAlertService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * จุดตัดสินเดียวสำหรับข้อความ LINE เมื่อ response hours ไม่อนุญาต
 * (ครอบคลุมทุกชนิดข้อความ: text / image / sticker / อื่น ๆ)
 *
 * วันหยุด (status = 'holiday'):
 *  - ส่งข้อความวันหยุดของช่วงนั้น 1 ครั้ง/คน/ช่วงวันหยุด แม้ห้องอยู่โหมด handover
 *    (ค่าแนะนำที่เจ้านายยืนยัน: ทีมคนหยุดด้วย ลูกค้าควรรู้ว่าทีมไม่อยู่)
 *  - กันส่งซ้ำแบบ atomic ด้วย unique constraint + insertOrIgnore
 *    ครอบคลุมลูกค้าใหม่ที่ยังไม่มีแถว conversations (LINE text path จบก่อนสร้างห้อง)
 *  - ส่ง LINE ล้มเหลว → ลบแถวที่จองไว้ (best-effort) เพื่อให้ข้อความถัดไปลองส่งใหม่ได้
 *  - holiday_message ว่าง = โหมดเงียบ: ไม่ส่ง ไม่จองแถว
 *
 * นอกเวลาปกติ (outside_hours / day_closed):
 *  - คงพฤติกรรมเดิม verbatim: ข้ามห้อง handover, ส่ง offline_message ถ้ามี, เงียบถ้าว่าง
 */
class ResponseHoursReplyService
{
    /**
     * คืน true = มีการส่งข้อความออกจริง; false = เงียบ / ถูก dedupe / ถูกข้าม / ส่งล้ม
     */
    public function handleLine(
        Bot $bot,
        array $responseHoursResult,
        ?Conversation $conversation,
        ?string $replyToken,
        string $userId,
        LINEService $lineService,
        ?string $offlineMessage = null,
    ): bool {
        $status = $responseHoursResult['status'] ?? null;

        if ($status === ResponseHoursService::STATUS_HOLIDAY) {
            return $this->handleHoliday($bot, $responseHoursResult, $conversation, $replyToken, $userId, $lineService);
        }

        // นอกเวลาปกติ: ห้อง handover ถูกข้ามตามพฤติกรรมเดิม
        if ($conversation !== null && $conversation->is_handover) {
            return false;
        }

        return $this->sendOfflineMessage($bot, $replyToken, $userId, $lineService, $offlineMessage, $conversation);
    }

    /**
     * ข้อความวันหยุด — dedupe แบบ atomic ก่อนยิง LINE
     */
    private function handleHoliday(
        Bot $bot,
        array $responseHoursResult,
        ?Conversation $conversation,
        ?string $replyToken,
        string $userId,
        LINEService $lineService,
    ): bool {
        $holidayId = $responseHoursResult['holiday_id'] ?? null;
        $message = $responseHoursResult['holiday_message'] ?? null;

        if (! is_int($holidayId) || ! is_string($message) || $message === '') {
            return false; // โหมดเงียบหรือไม่มี holiday id — ไม่ส่ง ไม่จองแถว
        }

        // จองสิทธิ์ส่งแบบ atomic (unique bot_holiday_id + channel_type + external_customer_id)
        $claimed = DB::table('bot_holiday_notifications')->insertOrIgnore([
            'bot_holiday_id' => $holidayId,
            'bot_id' => $bot->id,
            'channel_type' => 'line',
            'external_customer_id' => $userId,
            'conversation_id' => $conversation?->id,
            'notified_at' => now(),
        ]);

        if ($claimed === 0) {
            return false; // ลูกค้านี้ได้รับข้อความวันหยุดของช่วงนี้ไปแล้ว
        }

        try {
            $retryKey = $lineService->generateRetryKey();
            $lineService->replyWithFallback($bot, $replyToken, $userId, [$message], $retryKey);

            Log::info('Holiday message sent', [
                'bot_id' => $bot->id,
                'holiday_id' => $holidayId,
                'user_id' => $userId,
                'channel_type' => 'line',
            ]);

            return true;
        } catch (\Throwable $e) {
            // ส่งล้มเหลว: คืนสิทธิ์ให้ข้อความถัดไปของลูกค้าลองส่งใหม่ (best-effort)
            DB::table('bot_holiday_notifications')
                ->where('bot_holiday_id', $holidayId)
                ->where('channel_type', 'line')
                ->where('external_customer_id', $userId)
                ->delete();

            Log::warning('Failed to send holiday message, dedupe slot released', [
                'bot_id' => $bot->id,
                'holiday_id' => $holidayId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            // ลูกค้าไม่ได้รับข้อความวันหยุด — แจ้งเจ้าของ (throttle ห้องละ 30 นาที)
            // resolve จากคอนเทนเนอร์เพื่อคงลายเซ็นเมธอดเดิม
            app(LineReplyAlertService::class)->notifyUndelivered(
                $bot,
                $conversation,
                $userId,
                'holiday message failed: '.$e->getMessage(),
            );

            return false;
        }
    }

    /**
     * ข้อความนอกเวลาปกติ — verbatim จาก handleOutsideResponseHours/dispatchOfflineMessage เดิม
     */
    private function sendOfflineMessage(Bot $bot, ?string $replyToken, string $userId, LINEService $lineService, ?string $offlineMessage, ?Conversation $conversation = null): bool
    {
        Log::info('Message received outside response hours', [
            'bot_id' => $bot->id,
            'has_offline_message' => $offlineMessage !== null,
        ]);

        if (! $offlineMessage) {
            return false;
        }

        try {
            $retryKey = $lineService->generateRetryKey();
            $lineService->replyWithFallback($bot, $replyToken, $userId, [$offlineMessage], $retryKey);
        } catch (\Exception $e) {
            Log::warning('Failed to send offline message', [
                'bot_id' => $bot->id,
                'error' => $e->getMessage(),
            ]);

            // ลูกค้าไม่ได้รับข้อความนอกเวลา — แจ้งเจ้าของ (throttle ห้องละ 30 นาที)
            app(LineReplyAlertService::class)->notifyUndelivered(
                $bot,
                $conversation,
                $userId,
                'offline message failed: '.$e->getMessage(),
            );

            return false;
        }

        return true;
    }
}
