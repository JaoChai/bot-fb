<?php

namespace App\Services\Chat;

use App\Exceptions\LineDeliveryUnknownException;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\LINEService;
use App\Services\MultipleBubblesService;
use App\Services\PaymentFlexService;

class AggregatedMessageDeliveryService
{
    public function __construct(
        private LINEService $line,
        private MultipleBubblesService $bubbles,
        private PaymentFlexService $paymentFlex,
        private LineReplyAlertService $alerts,
    ) {}

    /**
     * Deliver the bot reply to the customer.
     *
     * Reply-first (2026-12-30 incident: delivery always pushed and died with
     * 429 once the monthly push quota ran out): when the triggering message's
     * reply token is available it is used for plain text, payment flex cards
     * and multi-bubble alike — reply messages do not count towards the quota.
     * Old queued jobs without a token keep the legacy push path.
     *
     * Every undelivered reply alerts the owner (throttled per room) so a
     * silent 429 can never again leave the customer without an answer.
     */
    public function deliver(
        Bot $bot,
        Conversation $conversation,
        Message $botMessage,
        string $externalUserId,
        ?string $replyToken = null,
    ): void {
        try {
            $this->deliverInner($bot, $conversation, $botMessage, $externalUserId, $replyToken);
        } catch (\Throwable $e) {
            $this->alertUndelivered($bot, $conversation, $externalUserId, LineReplyAlertService::reasonFor($e));

            throw $e;
        }
    }

    private function deliverInner(
        Bot $bot,
        Conversation $conversation,
        Message $botMessage,
        string $externalUserId,
        ?string $replyToken
    ): void {
        $transformed = $this->paymentFlex->tryConvertToFlex($botMessage->content, $conversation);

        if (is_array($transformed)) {
            $this->sendReplyOrPush($bot, $externalUserId, $replyToken, [$transformed]);

            return;
        }

        if ($this->bubbles->isEnabled($bot)) {
            $parsed = $this->bubbles->parseIntoBubbles($botMessage->content, $bot);

            // fix4 (2026-12-30): MultipleBubblesService swallows per-bubble
            // exceptions and reports failure by return value only — capture
            // the REAL failure via the out-param so the owner alert carries
            // the actual reason (429 / timeout / rejection), not REASON_OTHER.
            $failure = null;
            $ok = $replyToken !== null
                ? $this->bubbles->sendBubblesAsReplyBatch($bot, $externalUserId, $replyToken, $parsed, $conversation, $failure)
                : $this->bubbles->sendBubbles($bot, $externalUserId, null, $parsed, $conversation, $failure);

            if (! $ok) {
                $this->alertUndelivered($bot, $conversation, $externalUserId, LineReplyAlertService::reasonFor($failure));
            }

            return;
        }

        $this->sendReplyOrPush($bot, $externalUserId, $replyToken, [$botMessage->content]);
    }

    /**
     * Plain text / flex card: reply when a token exists (quota-free), push
     * otherwise (legacy path for old queued jobs). An unknown (timeout)
     * result throws instead of pushing again — the reply may have been
     * delivered and a second send would risk a duplicate.
     */
    private function sendReplyOrPush(Bot $bot, string $userId, ?string $replyToken, array $messages): void
    {
        if ($replyToken === null) {
            $this->line->push($bot, $userId, $messages, $this->line->generateRetryKey());

            return;
        }

        $result = $this->line->replyOrPush($bot, $replyToken, $userId, $messages, $this->line->generateRetryKey());

        if (($result['method'] ?? null) === 'unknown') {
            throw new LineDeliveryUnknownException('LINE reply result unknown (timeout): message may or may not have been delivered');
        }
    }

    private function alertUndelivered(Bot $bot, Conversation $conversation, string $userId, string $reason): void
    {
        $this->alerts->notifyUndelivered($bot, $conversation, $userId, $reason);
    }
}
