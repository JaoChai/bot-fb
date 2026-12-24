<?php

namespace App\Services\LineWebhook;

use App\Events\ConversationUpdated;
use App\Events\MessageSent;
use App\Jobs\ProcessAggregatedMessages;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Message;
use App\Services\AutoAssignmentService;
use App\Services\LeadRecoveryService;
use App\Services\LINEService;
use App\Services\MessageAggregationService;
use App\Services\Payment\PaymentClaimDetector;
use App\Services\Payment\SlipVerificationService;
use App\Services\ProfilePictureService;
use App\Services\RateLimitService;
use App\Services\ResponseHoursReplyService;
use App\Services\ResponseHoursService;
use App\Services\SmartAggregation\SmartAggregationAnalyzer;
use App\Services\SmartAggregation\UserTypingStats;
use App\Support\QueueRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LineWebhookContextService
{
    public function __construct(
        private readonly LINEService $line,
        private readonly RateLimitService $rateLimit,
        private readonly ResponseHoursService $responseHours,
        private readonly MessageAggregationService $aggregation,
        private readonly SmartAggregationAnalyzer $smartAnalyzer,
        private readonly UserTypingStats $userTypingStats,
        private readonly ProfilePictureService $profilePictureService,
        private readonly AutoAssignmentService $autoAssignment,
    ) {}

    /**
     * Resolve context for a LINE webhook event (Stage 2).
     *
     * Ports Transaction 1 block from ProcessLINEWebhook::processEvent (lines 212-466)
     * plus outside-hours check, findOrCreateCustomerProfile, and createNewConversation helpers.
     *
     * Sets ctx->profile, ctx->conversation, ctx->userMessage, ctx->gateDecision,
     * ctx->aggregationBuffered, and ctx->metadata as side-effects.
     * Returns void; caller reads ctx to decide next stage.
     */
    public function resolve(WebhookContext $ctx): void
    {
        $userId = $ctx->userId();
        if ($userId === null) {
            return;
        }

        $event = $ctx->event;

        $isImage = $ctx->messageType() === 'image';

        $messageData = [
            'text' => $event['message']['text'] ?? null,
            'id' => $event['message']['id'] ?? null,
        ];

        $replyToken = $ctx->replyToken();
        $webhookEventId = $event['webhookEventId'] ?? null;
        $eventTimestamp = isset($event['timestamp']) ? (int) $event['timestamp'] : null;
        $isRedeliveryEvent = $event['deliveryContext']['isRedelivery'] ?? false;

        // --- Outside-hours check (Stage 1/2 boundary) ---
        // Closed-hours TEXT: persisted in Transaction 1 below (A5), the offline/holiday
        // notice + payment-claim alert are sent post-commit and the pipeline stops here
        // (OUTSIDE_HOURS gate). Images persist and flow to Stage 3's closed slip path.
        $responseHoursResult = $this->responseHours->checkResponseHours($ctx->bot);
        $outsideHours = ! $responseHoursResult['allowed'];

        // --- Image content download (before transaction; external API call) ---
        // Mirrors legacy handleNonTextMessage: fetch + store the LINE image so the saved
        // Message carries media_url/media_type. Stage 3 (generateImageResponse) reads
        // userMessage->media_url; without this the bot goes silent on images.
        $mediaUrl = null;
        $mediaType = null;
        if ($isImage && $messageData['id'] !== null) {
            $mediaData = $this->line->downloadAndStoreFile($ctx->bot, (string) $messageData['id'], 'image');
            if ($mediaData) {
                $mediaUrl = $mediaData['url'];
                $mediaType = $mediaData['mime_type'];
            }
        }

        // --- Aggregation settings (needed for loading indicator duration) ---
        // Images are never buffered into smart aggregation (legacy never did) — they must
        // reach Stage 3 immediately for slip verification / vision.
        // Closed-hours texts are never aggregated either (A5) — saved + gated in Stage 2.
        $useAggregation = ! $isImage && ! $outsideHours && $this->aggregation->isEnabled($ctx->bot);
        $waitTimeMs = $useAggregation ? $this->aggregation->getWaitTimeMs($ctx->bot) : 0;

        // --- Loading indicator (before DB transaction) ---
        // ข้อความปิดร้านไม่มีการตอบ จึงไม่โชว์ loading
        $loadingDuration = $useAggregation ? max(60, (int) ceil($waitTimeMs / 1000) + 30) : 30;
        if (! ($outsideHours && ! $isImage)) {
            $this->line->showLoadingIndicator($ctx->bot, $userId, $loadingDuration);
        }

        // --- State collected inside transaction and used after ---
        $dispatchAggregation = false;
        $aggregationGroupId = null;
        $adaptiveWaitMs = null;
        $closedClaimMessage = null;

        // --- Transaction 1: Fast validation, dedup, save user message (~50ms) ---
        DB::transaction(function () use (
            $ctx,
            $userId,
            $messageData,
            $isImage,
            $mediaUrl,
            $mediaType,
            $webhookEventId,
            $eventTimestamp,
            $isRedeliveryEvent,
            $useAggregation,
            $outsideHours,
            &$waitTimeMs,
            &$dispatchAggregation,
            &$aggregationGroupId,
            &$adaptiveWaitMs,
            &$closedClaimMessage,
        ) {
            // Find or create conversation (lockForUpdate prevents race condition)
            $existingConversation = Conversation::where('bot_id', $ctx->bot->id)
                ->where('external_customer_id', $userId)
                ->where('channel_type', 'line')
                ->whereIn('status', ['active', 'handover'])
                ->lockForUpdate()
                ->first();

            $isNewConversation = ! $existingConversation;
            $conversation = $existingConversation ?? $this->createNewConversation($ctx, $userId);

            $ctx->conversation = $conversation;
            $ctx->metadata['is_new_conversation'] = $isNewConversation;

            // --- Primary dedup: webhookEventId ---
            if ($webhookEventId && ($existingMsg = Message::where('conversation_id', $conversation->id)
                ->where('webhook_event_id', $webhookEventId)
                ->first())) {

                $botAlreadyResponded = Message::where('conversation_id', $conversation->id)
                    ->where('sender', 'bot')
                    ->where('created_at', '>=', $existingMsg->created_at)
                    ->exists();

                if (! $botAlreadyResponded && $ctx->bot->status === 'active' && ! $conversation->is_handover) {
                    Log::info('Retry recovery: generating bot response for existing user message', [
                        'conversation_id' => $conversation->id,
                        'webhook_event_id' => $webhookEventId,
                    ]);
                    $ctx->userMessage = $existingMsg;
                    $ctx->metadata['should_generate_response'] = true;
                } else {
                    Log::info('Duplicate webhook ignored (by webhook_event_id)', [
                        'conversation_id' => $conversation->id,
                        'webhook_event_id' => $webhookEventId,
                    ]);
                }

                // ข้อความปิดร้านที่ dedup เจอ — ยังต้องแจ้งทีมซ้ำถ้าการ์ดก่อนหน้าส่งไม่สำเร็จ (A6)
                if ($outsideHours && ! $isImage) {
                    $closedClaimMessage = $existingMsg;
                }

                return;
            }

            // --- Fallback dedup: external_message_id ---
            if ($messageData['id'] && ($existingMsg = Message::where('conversation_id', $conversation->id)
                ->where('external_message_id', $messageData['id'])
                ->first())) {

                $botAlreadyResponded = Message::where('conversation_id', $conversation->id)
                    ->where('sender', 'bot')
                    ->where('created_at', '>=', $existingMsg->created_at)
                    ->exists();

                if (! $botAlreadyResponded && $ctx->bot->status === 'active' && ! $conversation->is_handover) {
                    Log::info('Retry recovery: generating bot response for existing user message (by message_id)', [
                        'conversation_id' => $conversation->id,
                        'message_id' => $messageData['id'],
                    ]);
                    $ctx->userMessage = $existingMsg;
                    $ctx->metadata['should_generate_response'] = true;
                } else {
                    Log::info('Duplicate webhook ignored (by external_message_id)', [
                        'conversation_id' => $conversation->id,
                        'message_id' => $messageData['id'],
                    ]);
                }

                // ข้อความปิดร้านที่ dedup เจอ — ยังต้องแจ้งทีมซ้ำถ้าการ์ดก่อนหน้าส่งไม่สำเร็จ (A6)
                if ($outsideHours && ! $isImage) {
                    $closedClaimMessage = $existingMsg;
                }

                return;
            }

            // --- Save user message (image carries media_url/type, mirrors legacy handleNonTextMessage) ---
            $userMessage = $conversation->messages()->create([
                'sender' => 'user',
                'content' => $isImage ? '[รูปภาพ]' : $messageData['text'],
                'type' => $isImage ? 'image' : 'text',
                'media_url' => $mediaUrl,
                'media_type' => $mediaType,
                'external_message_id' => $messageData['id'],
                'webhook_event_id' => $webhookEventId,
                'is_redelivery' => $isRedeliveryEvent,
                'event_timestamp' => $eventTimestamp,
                'metadata' => $outsideHours ? ['closed_hours' => true] : null,
            ]);

            $ctx->userMessage = $userMessage;

            // --- Increment rate limit counters after successful message save ---
            // ข้อความปิดร้านไม่นับ rate limit (รูปนับเหมือนเดิม)
            if (! ($outsideHours && ! $isImage)) {
                $this->rateLimit->incrementCounters($ctx->bot, $userId);
            }

            // --- Bot inactive check ---
            if ($ctx->bot->status !== 'active') {
                Log::info('Bot is inactive, message saved but skipping AI response', [
                    'bot_id' => $ctx->bot->id,
                    'conversation_id' => $conversation->id,
                    'status' => $ctx->bot->status,
                ]);
                $this->updateStatsForUserMessageOnly($ctx, $conversation, $userMessage->id);
                if ($isNewConversation) {
                    $ctx->bot->update([
                        'total_conversations' => DB::raw('total_conversations + 1'),
                    ]);
                }
                $ctx->metadata['bot_inactive'] = true;

                return;
            }

            // --- Handover check ---
            if ($conversation->is_handover) {
                Log::info('Conversation in handover mode, skipping AI response', [
                    'conversation_id' => $conversation->id,
                ]);
                $this->updateStatsForUserMessageOnly($ctx, $conversation, $userMessage->id);
                $ctx->metadata['handover'] = true;

                return;
            }

            // --- Closed-hours text (A5/A6): save + stats, no counters/aggregation/AI reply.
            // payment_claim เฉพาะคำแจ้งโอนจริง (PaymentClaimDetector — ไม่เรียก AI):
            // alert=true เมื่อเปิดตรวจสลิป + มีใบสรุปค้างที่ยังไม่เคยแจ้ง, อย่างอื่น alert=false
            // (Task 5 ยังใช้งดตามลูกค้า) แจ้งทีมทำหลัง commit ด้านล่าง
            if ($outsideHours && ! $isImage) {
                $this->updateStatsForUserMessageOnly($ctx, $conversation, $userMessage->id);
                if ($isNewConversation) {
                    $ctx->bot->update([
                        'total_conversations' => DB::raw('total_conversations + 1'),
                    ]);
                }

                if (app(PaymentClaimDetector::class)->claims((string) ($messageData['text'] ?? ''))) {
                    $summaryId = app(SlipVerificationService::class)
                        ->findCarriedOverPayment($ctx->bot, $conversation, null, false)['message_id'] ?? null;
                    $slipEnabled = ($ctx->bot->settings?->slip_verification_enabled ?? false);
                    $alreadyAlerted = $summaryId !== null && Message::where('conversation_id', $conversation->id)
                        ->where('metadata->payment_claim->summary_id', (string) $summaryId)
                        ->where('metadata->payment_claim->alert', true)
                        ->where('id', '!=', $userMessage->id)
                        ->exists();
                    $claimMetadata = $userMessage->metadata ?? [];
                    $claimMetadata['payment_claim'] = [
                        'summary_id' => $summaryId !== null ? (string) $summaryId : null,
                        'alert' => $summaryId !== null && $slipEnabled && ! $alreadyAlerted,
                        'sent' => false,
                    ];
                    $userMessage->update(['metadata' => $claimMetadata]);
                }

                return;
            }

            // --- Aggregation decision ---
            if ($useAggregation) {
                $context = $this->aggregation->buildContext(
                    $conversation,
                    $messageData['text'] ?? '',
                    $userId
                );

                if ($this->smartAnalyzer->isSmartEnabled($ctx->bot) &&
                    $this->smartAnalyzer->shouldTriggerEarly($messageData['text'] ?? '', $context)) {
                    Log::info('Smart aggregation: early trigger activated', [
                        'conversation_id' => $conversation->id,
                        'message' => mb_substr($messageData['text'] ?? '', 0, 50),
                    ]);
                    $useAggregation = false; // fall through to immediate response
                } else {
                    if ($this->smartAnalyzer->isSmartEnabled($ctx->bot)) {
                        $waitTimeMs = $this->smartAnalyzer->calculateAdaptiveWaitTime($context);
                        Log::debug('Smart aggregation: using adaptive wait time', [
                            'conversation_id' => $conversation->id,
                            'wait_ms' => $waitTimeMs,
                            'avg_gap_ms' => $context->avgGapMs,
                        ]);
                    }

                    $aggregationResult = $this->aggregation->startOrContinueAggregation(
                        $conversation,
                        $userMessage,
                        $waitTimeMs
                    );

                    if ($aggregationResult === null) {
                        $useAggregation = false; // cache error, fall through
                    } else {
                        $aggregationGroupId = $aggregationResult['group_id'];
                        $dispatchAggregation = true;
                        $adaptiveWaitMs = $waitTimeMs;

                        // Per-user typing stats (Phase 4)
                        $settings = $ctx->bot->settings;
                        if ($settings?->smart_per_user_learning_enabled && $context->lastGapMs !== null) {
                            $this->userTypingStats->updateStats($ctx->bot->id, $userId, $context->lastGapMs);
                        }

                        Log::info('Message added to aggregation group', [
                            'conversation_id' => $conversation->id,
                            'group_id' => $aggregationGroupId,
                            'is_new_group' => $aggregationResult['is_new_group'],
                            'message_count' => $aggregationResult['message_count'],
                            'adaptive_wait_ms' => $waitTimeMs,
                        ]);

                        $this->updateStatsForUserMessageOnly($ctx, $conversation, $userMessage->id);

                        if ($isNewConversation) {
                            $ctx->bot->update([
                                'total_conversations' => DB::raw('total_conversations + 1'),
                            ]);
                        }

                        $ctx->aggregationBuffered = true;
                        $ctx->metadata['aggregation_group_id'] = $aggregationGroupId;
                        $ctx->metadata['adaptive_wait_ms'] = $adaptiveWaitMs;

                        return;
                    }
                }
            }

            // Immediate response path — Stage 3 will generate the AI reply.
            // Images count the incoming user message here (legacy handleNonTextMessage did
            // this inside its transaction); the bot reply is counted later in dispatchImage,
            // netting the same +2 message_count / +1 unread_count / +1 total_conversations
            // (when new) as legacy. Text defers all stats to updateStatsInBatch in the output
            // stage, so it must NOT run this to avoid double-counting.
            if ($isImage) {
                $this->updateStatsForUserMessageOnly($ctx, $conversation, $userMessage->id);
                if ($isNewConversation) {
                    $ctx->bot->update([
                        'total_conversations' => DB::raw('total_conversations + 1'),
                    ]);
                }
            }

            $ctx->metadata['should_generate_response'] = true;
        });

        // --- Dispatch aggregation job outside transaction (no DB lock held) ---
        if ($dispatchAggregation && $aggregationGroupId && $ctx->conversation) {
            ProcessAggregatedMessages::dispatch(
                $ctx->bot,
                $ctx->conversation,
                $aggregationGroupId,
                $userId,
                $adaptiveWaitMs ?? $waitTimeMs
            )->onConnection(QueueRouter::connection())->onQueue(QueueRouter::llmQueue())->delay(now()->addMilliseconds($adaptiveWaitMs ?? $waitTimeMs));
        }

        // --- Closed-hours text post-commit (A5/A6): claim alert, offline/holiday notice,
        // mark customer responded, broadcast — then stop the pipeline (OUTSIDE_HOURS).
        // Everything lives in Stage 2 because no AI reply runs for closed-hours texts.
        if ($outsideHours && ! $isImage) {
            $claimTarget = $closedClaimMessage ?? $ctx->userMessage;
            $this->processClosedTextClaim($ctx, $claimTarget);

            // ห้องที่เพิ่งสร้างส่ง null ให้ handleLine (ข้อความปิดร้านต้องออกแม้ห้อง auto-handover)
            $conversationForNotice = ($ctx->conversation !== null && $ctx->conversation->wasRecentlyCreated)
                ? null
                : $ctx->conversation;
            app(ResponseHoursReplyService::class)->handleLine(
                $ctx->bot,
                $responseHoursResult,
                $conversationForNotice,
                $replyToken,
                $userId,
                $this->line,
                $this->responseHours->getOfflineMessage($ctx->bot->settings),
            );

            $ctx->gateDecision = GateDecision::OUTSIDE_HOURS;

            if ($ctx->conversation) {
                app(LeadRecoveryService::class)->markCustomerResponded($ctx->conversation);
            }

            $isNewMessage = $claimTarget !== null && $claimTarget->wasRecentlyCreated;
            if ($isNewMessage && $ctx->conversation) {
                $ctx->conversation->refresh();
                broadcast(new MessageSent($claimTarget, [
                    'id' => $ctx->conversation->id,
                    'message_count' => $ctx->conversation->message_count,
                    'last_message_at' => $ctx->conversation->last_message_at?->toISOString(),
                    'unread_count' => $ctx->conversation->unread_count,
                ]))->toOthers();
                broadcast(new ConversationUpdated($ctx->conversation, 'message_received'))->toOthers();
            }

            return;
        }

        // --- Image out-of-hours: slip persisted above — Stage 3 runs slip verification
        // only (closed-hours slip path) and Stage 4 appends the offline/holiday notice.
        // No gateDecision here so the pipeline keeps flowing (A1/A3/A4).
        if ($isImage && $outsideHours) {
            $ctx->metadata['closed_hours'] = $responseHoursResult;
        }
    }

    /**
     * แจ้งทีม "ลูกค้าแจ้งว่าโอนแล้วตอนร้านปิด" หลัง commit — สำเร็จจด sent,
     * ไม่สำเร็จปล่อย alert ให้ข้อความถัดไปลองใหม่ (A6)
     */
    private function processClosedTextClaim(WebhookContext $ctx, ?Message $message): void
    {
        if (! $message) {
            return;
        }

        $claim = $message->metadata['payment_claim'] ?? null;
        if (! is_array($claim) || empty($claim['alert']) || ! empty($claim['sent'])) {
            return;
        }

        $service = app(SlipVerificationService::class);
        $metadata = $message->metadata ?? [];
        // ไม่ส่ง extractItems — ทางนี้ห้ามเรียกโมเดล (แผน Task 4)
        $expected = $service->findCarriedOverPayment($ctx->bot, $ctx->conversation, null, false);

        if ($expected === null) {
            $metadata['payment_claim']['alert'] = false;
            $message->update(['metadata' => $metadata]);

            return;
        }

        $sent = $service->notifyPaymentClaim(
            $ctx->bot,
            $ctx->conversation,
            (float) $expected['total'],
            (string) $message->content,
        );

        if ($sent) {
            $metadata['payment_claim']['sent'] = true;
        } else {
            $metadata['payment_claim']['alert'] = false;
        }
        $message->update(['metadata' => $metadata]);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Port of ProcessLINEWebhook::createNewConversation (lines 609-641).
     */
    private function createNewConversation(WebhookContext $ctx, string $userId): Conversation
    {
        $customerProfile = $this->findOrCreateCustomerProfile($ctx, $userId);
        $ctx->profile = $customerProfile;

        $autoHandover = $ctx->bot->auto_handover ?? false;

        $conversation = Conversation::create([
            'bot_id' => $ctx->bot->id,
            'customer_profile_id' => $customerProfile?->id,
            'external_customer_id' => $userId,
            'channel_type' => 'line',
            'status' => $autoHandover ? 'handover' : 'active',
            'is_handover' => $autoHandover,
            'current_flow_id' => $ctx->bot->default_flow_id,
            'message_count' => 0,
        ]);

        $assignedUser = $this->autoAssignment->assignConversation($ctx->bot, $conversation);
        if ($assignedUser) {
            $conversation->update(['assigned_user_id' => $assignedUser->id]);
        }

        broadcast(new ConversationUpdated($conversation, 'created'))->toOthers();

        return $conversation;
    }

    /**
     * Port of ProcessLINEWebhook::findOrCreateCustomerProfile (lines 1384-1420).
     */
    private function findOrCreateCustomerProfile(WebhookContext $ctx, string $userId): ?CustomerProfile
    {
        $lineProfile = $this->line->getProfile($ctx->bot, $userId);

        $profile = CustomerProfile::updateOrCreate(
            [
                'external_id' => $userId,
                'channel_type' => 'line',
            ],
            [
                'display_name' => $lineProfile['displayName'] ?? null,
                'picture_url' => $this->profilePictureService->downloadAndStore(
                    'line', $userId, $lineProfile['pictureUrl'] ?? null
                ),
                'last_interaction_at' => now(),
                'metadata' => [
                    'status_message' => $lineProfile['statusMessage'] ?? null,
                ],
            ]
        );

        if ($profile->wasRecentlyCreated) {
            $profile->update([
                'first_interaction_at' => now(),
                'interaction_count' => 1,
            ]);
        } else {
            $profile->increment('interaction_count');
        }

        return $profile;
    }

    /**
     * Port of ProcessLINEWebhook::updateStatsForUserMessageOnly (lines 646-660).
     */
    private function updateStatsForUserMessageOnly(WebhookContext $ctx, Conversation $conversation, int $lastMessageId): void
    {
        $conversation->update([
            'unread_count' => DB::raw('unread_count + 1'),
            'message_count' => DB::raw('message_count + 1'),
            'last_message_at' => now(),
            'last_message_id' => $lastMessageId,
        ]);

        $ctx->bot->update([
            'total_messages' => DB::raw('total_messages + 1'),
            'last_active_at' => now(),
        ]);
    }
}
