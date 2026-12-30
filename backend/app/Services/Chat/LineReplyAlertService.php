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
    public const REASON_QUOTA_FULL = 'LINE ไม่รับข้อความ (429) ส่วนใหญ่เกิดจากโควต้าเดือนนี้เต็ม';

    public const REASON_UNKNOWN = 'เชื่อมต่อ LINE ไม่สำเร็จหรือหมดเวลา — ไม่รู้ผลว่าส่งถึงลูกค้าหรือไม่ กรุณาดูแชทก่อนตอบลูกค้าซ้ำเพื่อเลี่ยงข้อความซ้ำ';

    public const REASON_REJECTED = 'LINE ปฏิเสธการส่ง (HTTP %d)';

    public const REASON_OTHER = 'ส่งข้อความถึงลูกค้าไม่สำเร็จ (ดูรายละเอียดใน log)';

    public function __construct(
        private readonly TelegramAlertBotService $telegram,
    ) {}

    /**
     * Map a delivery failure to a controlled Thai reason (fix3 criterion 4,
     * fix4 criteria 2-3). Never returns raw exception text. At minimum these
     * are distinct: quota full (429), unknown result (timeout / connection /
     * LINE 5xx), LINE rejected (with HTTP status), and anything else.
     *
     * @param  \Throwable|null  $e  The failure; null (no failure captured)
     *                              maps to the generic reason so mocked/partial callers stay safe.
     */
    public static function reasonFor(?\Throwable $e): string
    {
        if ($e === null) {
            return self::REASON_OTHER;
        }

        if ($e instanceof ConnectionException || $e instanceof LineDeliveryUnknownException) {
            return self::REASON_UNKNOWN;
        }

        if ($e instanceof LINEException) {
            if ($e->isRateLimited()) {
                return self::REASON_QUOTA_FULL;
            }

            $status = (int) $e->getCode();

            // fix4 criterion 2: LINE's own docs (developers.line.biz
            // retrying-api-request) say a 5xx MAY have been accepted, so the
            // owner must be told to check the chat before replying again —
            // the same guidance as a timeout, NOT "rejected".
            if ($status >= 500 && $status <= 599) {
                return self::REASON_UNKNOWN;
            }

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

            // fix5: the unknown-result reason (timeout / LINE 5xx) gets a header
            // that says the delivery result is UNKNOWN, not "failed" — so the
            // owner checks the chat before replying instead of duplicating a
            // message that may already have been delivered.
            $sent = $this->telegram->notifyLineUndelivered(
                $bot,
                $roomLabel,
                mb_substr($reason, 0, 200),
                $reason === self::REASON_UNKNOWN,
            );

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
