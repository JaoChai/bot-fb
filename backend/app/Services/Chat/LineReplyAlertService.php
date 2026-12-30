<?php

namespace App\Services\Chat;

use App\Models\Bot;
use App\Models\Conversation;
use App\Services\Payment\TelegramAlertBotService;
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

    public function __construct(
        private readonly TelegramAlertBotService $telegram,
    ) {}

    /**
     * @param  Bot  $bot  The bot that failed to deliver
     * @param  Conversation|null  $conversation  Room the reply was meant for
     * @param  string  $userId  LINE user id — throttle key only when there is
     *                          no conversation row; NEVER shown to the owner
     * @param  string  $reason  Short human-readable failure reason
     */
    public function notifyUndelivered(Bot $bot, ?Conversation $conversation, string $userId, string $reason): void
    {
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

            $this->telegram->notifyLineUndelivered($bot, $roomLabel, mb_substr($reason, 0, 200));
        } catch (\Throwable $e) {
            // The alert itself failing must never break the main job.
            Log::warning('LINE undelivered alert failed', [
                'bot_id' => $bot->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
