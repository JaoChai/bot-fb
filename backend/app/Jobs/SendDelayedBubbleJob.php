<?php

namespace App\Jobs;

use App\Exceptions\LINEException;
use App\Models\Bot;
use App\Models\Conversation;
use App\Services\Chat\LineReplyAlertService;
use App\Services\LINEService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Job to send a delayed bubble message to LINE user.
 * Used for async multiple bubbles delivery without blocking the main thread.
 */
class SendDelayedBubbleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     * Low retries - partial message delivery is acceptable vs spam.
     */
    public int $tries = 2;

    /**
     * The number of seconds to wait before retrying.
     */
    public int $backoff = 2;

    /**
     * Push retry key, fixed at dispatch time and serialized with the job.
     *
     * The queue worker releases the ORIGINAL payload back onto the queue, so a
     * key generated inside handle() would change on every attempt — LINE would
     * then treat the retry as a brand-new message (duplicate on timeout)
     * instead of deduplicating it. Storing the key here makes every attempt
     * reuse the SAME key: a retry of an already-accepted request gets 409 +
     * x-line-accepted-request-id, which pushFollowUp counts as delivered.
     *
     * Jobs queued by older code have no such property in their payload (it
     * unserializes to null). Those fall back to the queue payload's own UUID
     * ($this->job?->uuid()) — unlike a key derived from the message content it
     * is stable across retries AND unique per job, so two distinct jobs that
     * carry the same text are not mistaken for one another (fix5). If no UUID
     * is available (a direct handle() call), a freshly generated UUID is used.
     *
     * @see https://developers.line.biz/en/docs/messaging-api/retrying-api-request/
     */
    public ?string $pushRetryKey = null;

    /**
     * Create a new job instance.
     *
     * @param  Bot  $bot  The bot sending the message
     * @param  string  $userId  LINE user ID to receive the message
     * @param  string  $bubbleContent  The text content of the bubble
     * @param  int  $bubbleIndex  Index of this bubble (1-indexed, for logging)
     * @param  int  $totalBubbles  Total bubbles being sent (for logging)
     */
    public function __construct(
        public Bot $bot,
        public string $userId,
        public string $bubbleContent,
        public int $bubbleIndex,
        public int $totalBubbles
    ) {
        // Fix the retry key at dispatch time so every queue attempt reuses it.
        $this->pushRetryKey = (string) Str::uuid();
    }

    /**
     * Execute the job.
     */
    public function handle(LINEService $lineService): void
    {
        // New-generation jobs carry pushRetryKey; legacy jobs (queued before the
        // property existed) use the queue payload's own UUID — stable across
        // retries and unique per job, so two distinct jobs with the same text are
        // not deduplicated into one delivery (fix5). No UUID (direct call) → a
        // fresh UUID, never a value computed from the message.
        $retryKey = $this->pushRetryKey
            ?? $this->job?->uuid()
            ?? (string) Str::uuid();

        // pushFollowUp never throws and reports the outcome: accepted (2xx, or
        // 409 with x-line-accepted-request-id = a retry of an already-accepted
        // request), retryable (429/5xx/timeout), rejected (anything else).
        $result = $lineService->pushFollowUp($this->bot, $this->userId, $this->bubbleContent, $retryKey);

        if ($result['outcome'] === 'accepted') {
            Log::debug('Delayed bubble sent successfully', [
                'bot_id' => $this->bot->id,
                'user_id' => $this->userId,
                'bubble_index' => $this->bubbleIndex,
                'total_bubbles' => $this->totalBubbles,
            ]);

            return;
        }

        Log::error('Failed to send delayed bubble', [
            'bot_id' => $this->bot->id,
            'user_id' => $this->userId,
            'bubble_index' => $this->bubbleIndex,
            'total_bubbles' => $this->totalBubbles,
            'outcome' => $result['outcome'],
            'status' => $result['status'],
        ]);

        // Map the outcome onto the exception types LineReplyAlertService::reasonFor()
        // understands, so failed() alerts with a controlled reason (fix3
        // criterion 4) instead of raw text.
        $status = $result['status'];

        if ($result['outcome'] === 'retryable' && $status === null) {
            // No HTTP response at all (timeout / connection error) — the result
            // is unknown; ConnectionException keeps that meaning.
            throw new ConnectionException('LINE push: no response (timeout or connection error)');
        }

        if ($status === 429) {
            throw new LINEException('LINE push quota exhausted', 429);
        }

        throw new LINEException("LINE push {$result['outcome']}", (int) $status);
    }

    /**
     * Handle job failure after all retries exhausted.
     *
     * The bubble never reached the customer and nobody knew (2026-12-30
     * incident class) — alert the owner, throttled per room. The room is
     * resolved by bot + LINE user id; the label shown is the customer name /
     * chat number, never the user id. The job payload must stay as it is
     * (queued jobs serialize the constructor properties), so the alert
     * service is resolved from the container here, not injected.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('SendDelayedBubbleJob failed permanently', [
            'bot_id' => $this->bot->id,
            'user_id' => $this->userId,
            'bubble_index' => $this->bubbleIndex,
            'total_bubbles' => $this->totalBubbles,
            'error' => $exception->getMessage(),
        ]);

        try {
            $conversation = Conversation::query()
                ->where('bot_id', $this->bot->id)
                ->where('external_customer_id', $this->userId)
                ->orderByDesc('id')
                ->first();

            app(LineReplyAlertService::class)->notifyUndelivered(
                $this->bot,
                $conversation,
                $this->userId,
                LineReplyAlertService::reasonFor($exception),
            );
        } catch (\Throwable $e) {
            // The alert itself failing must never crash the worker.
            Log::warning('SendDelayedBubbleJob alert failed', [
                'bot_id' => $this->bot->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
