<?php

namespace App\Services\Chat;

use App\Exceptions\LineDeliveryUnknownException;
use App\Exceptions\LINEException;
use App\Models\Bot;
use App\Models\Conversation;
use App\Services\Payment\TelegramAlertBotService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Owner alert when a LINE reply to a customer could NOT be delivered
 * (2026-12-30 incident: the push quota ran out, MultipleBubblesService
 * swallowed the 429 and the job was marked DONE — the customer got nothing
 * and nobody knew until the owner asked).
 *
 * Throttled per room (bot + customer) for 30 minutes — same pattern as
 * OutageNoticeService. Never throws: a failing alert must never break the
 * main job (the delivery path calls this from its failure branches).
 */
class LineReplyAlertService
{
    /** 30 minutes — same window as OutageNoticeService's auth alert. */
    private const THROTTLE_SECONDS = 1800;

    /**
     * Controlled owner-facing reasons (fix3 criterion 4). The alert must never
     * carry raw LINE / exception text (it can contain LINE user ids or Telegram
     * keys) — only these strings, which keep the four categories distinct.
     */
    public const REASON_QUOTA_FULL = 'LINE โควต้าส่งข้อความเดือนนี้เต็มแล้ว (HTTP 429) — การส่งข้อความนี้ถึงลูกค้าไม่ได้';

    public const REASON_UNKNOWN = 'เชื่อมต่อ LINE ไม่สำเร็จหรือหมดเวลา — ไม่รู้ผลว่าส่งถึงลูกค้าหรือไม่ กรุณาดูแชทก่อนตอบลูกค้าซ้ำเพื่อเลี่ยงข้อความซ้ำ';

    public const REASON_REJECTED = 'LINE ปฏิเสธการส่ง (HTTP %d)';

    public const REASON_OTHER = 'ส่งข้อความถึงลูกค้าไม่สำเร็จ (ดูรายละเอียดใน log)';

    public function __construct(
        private readonly TelegramAlertBotService $telegram,
    ) {}

    /**
     * Map a delivery failure to a controlled Thai reason (fix3 criterion 4).
     * Never returns raw exception text. At minimum these are distinct:
     * quota full (429), unknown result (timeout / connection), LINE rejected
     * (with HTTP status), and anything else.
     */
    public static function reasonFor(\Throwable $e): string
    {
        if ($e instanceof ConnectionException || $e instanceof LineDeliveryUnknownException) {
            return self::REASON_UNKNOWN;
        }

        if ($e instanceof LINEException) {
            if ($e->isRateLimited()) {
                return self::REASON_QUOTA_FULL;
            }

            $status = (int) $e->getCode();

            return $status > 0
                ? sprintf(self::REASON_REJECTED, $status)
                : self::REASON_OTHER;
        }

        return self::REASON_OTHER;
    }

    /**
     * @param  Bot  $bot  The bot that failed to deliver
     * @param  Conversation|null  $conversation  Room the reply was meant for
     * @param  string  $userId  LINE user id — throttle key only when there is
     *                          no conversation row; NEVER shown to the owner
     * @param  string  $reason  Short human-readable failure reason
     */
    public function notifyUndelivered(Bot $bot, ?Conversation $conversation, string $userId, string $reason): void
    {
        $key = null;

        try {
            // Don't burn the throttle slot when there is nowhere to send.
            if (! $this->telegram->hasAlertTarget($bot)) {
                Log::debug('LINE undelivered alert: no Telegram target', ['bot_id' => $bot->id]);

                return;
            }

            // Throttle key stays INTERNAL (never displayed): conversation's
            // customer id when known, else the LINE user id.
            $roomKey = (string) ($conversation?->external_customer_id ?? $userId);
            $key = 'line_reply_undelivered:'.$bot->id.':'.$roomKey;

            if (! Cache::add($key, 1, self::THROTTLE_SECONDS)) {
                return;
            }

            // Owner-facing label: customer name, else the chat number — never
            // the LINE user id (the owner cannot look a user id up in LINE
            // OA). Same pattern as AccountDeliveryService::customerLabel().
            $roomLabel = $conversation?->customerProfile?->display_name
                ?? ($conversation !== null
                    ? "แชท #{$conversation->id}"
                    : 'ห้อง LINE ไม่ระบุห้องแชท');

            $sent = $this->telegram->notifyLineUndelivered($bot, $roomLabel, mb_substr($reason, 0, 200));

            if (! $sent) {
                // Telegram did not accept the alert — release the throttle slot
                // so the next failure in this room can still alert (fix3
                // criterion 3: a failed alert must not silence the room for
                // 30 minutes).
                Cache::forget($key);
            }
        } catch (\Throwable $e) {
            // The alert itself failing must never break the main job. Release
            // the slot when it was reserved so the next event can retry.
            if ($key !== null) {
                Cache::forget($key);
            }

            Log::warning('LINE undelivered alert failed', [
                'bot_id' => $bot->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
