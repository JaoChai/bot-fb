<?php

namespace App\Services;

use App\Exceptions\OpenRouterException;
use App\Jobs\ExtractEntitiesJob;
use App\Models\Bot;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Guardrail\GuardrailOutputSanitizer;
use App\Services\Guardrail\LeakTailGuard;
use App\Services\Guardrail\OffTopicCircuitBreaker;
use App\Services\Guardrail\OffTopicSignalExtractor;
use App\Services\Payment\OrderPayloadExtractor;
use App\Services\Payment\TelegramAlertBotService;
use App\Services\SupportRouter\SupportRouterService;
use App\Support\OutageMessageText;
use Illuminate\Support\Facades\Log;

class AIService
{
    /**
     * Duplicate-handover window: a bot message of the same conversation newer
     * than this many seconds already pointing to Support suppresses the router's
     * handover text for the current turn. Class constant on purpose — no config.
     */
    private const SUPPORT_HANDOVER_DEDUPE_WINDOW_SECONDS = 60;

    public function __construct(
        protected OpenRouterService $openRouter,
        protected RAGService $ragService,
        protected StockGuardService $stockGuard,
        private readonly OrderPayloadExtractor $orderPayload,
        private readonly OffTopicSignalExtractor $offTopicSignal,
        private readonly OffTopicCircuitBreaker $offTopicCircuitBreaker,
        private readonly GuardrailOutputSanitizer $outputSanitizer,
        private readonly LeakTailGuard $leakTailGuard,
        private readonly VipPriceGuardService $vipPriceGuard,
        private readonly SupportRouterService $supportRouter,
        private readonly OutageNoticeService $outageNotice,
    ) {}

    /**
     * Generate a response for a bot given a user message.
     *
     * Uses RAG (Retrieval Augmented Generation) when the bot has
     * Knowledge Base enabled, enhancing responses with relevant context.
     */
    public function generateResponse(
        Bot $bot,
        string $userMessage,
        ?Conversation $conversation = null,
        array $excludeMessageIds = [],
        ?ReplyPhaseTimingCollector $timing = null
    ): array {
        // Off-topic circuit breaker — ตัดวงจรก่อนเรียก LLM เลยถ้าลูกค้าคนนี้โดน guardrail
        // ซ้ำเกิน threshold ในบทสนทนาเดียวกันแล้ว (กัน token cost จากการใช้ฟรีซ้ำๆ)
        if ($conversation !== null && $this->offTopicCircuitBreaker->isTripped($bot, $conversation)) {
            Log::warning('Off-topic circuit breaker tripped', [
                'bot_id' => $bot->id,
                'conversation_id' => $conversation->id,
            ]);

            return [
                'content' => OffTopicCircuitBreaker::CANNED_MESSAGE,
                'model' => 'circuit_breaker',
                'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                'cost' => 0.0,
                'order_payload' => null,
                'off_topic_triggered' => true,
            ];
        }

        // Get conversation history if available
        // excludeMessageIds: ข้อความ turn ปัจจุบันที่ถูก save ไปแล้ว ต้องตัดออกจาก history
        // ไม่งั้น LLM เห็นข้อความเดิมซ้ำ 2 turn (history + current) แล้วตีความจำนวนผิด
        $history = $conversation
            ? $this->getConversationHistory($conversation, $bot->context_window, $excludeMessageIds)
            : [];

        // Get flow for RAGService (agentic mode) and Second AI check
        $flow = $conversation?->currentFlow ?? $bot->defaultFlow;

        // Support Router (Luna Decisions) — one cheap yes/no call BEFORE the main LLM:
        // post-sale/support message in "on" mode => reply support_handover_message +
        // Telegram alert, skip the chat model entirely. Shadow mode just records the
        // score in message metadata; off mode or any router failure = reply as today.
        $routerDecision = null;
        if ($conversation !== null) {
            $routerDecision = ReplyPhaseTimingCollector::measure(
                $timing,
                'router_ms',
                fn () => $this->supportRouter->decide($bot, $userMessage, $history)
            );

            if ($routerDecision !== null && $routerDecision['handover']) {
                Log::info('Support router: handover', [
                    'bot_id' => $bot->id,
                    'conversation_id' => $conversation->id,
                    'score' => $routerDecision['score'],
                ]);

                // Duplicate-handover suppression: images bypass the aggregation
                // buffer by design, so image + following text are two turns and the
                // router has no memory of the reply it already caused. If this
                // conversation was pointed to Support within the last
                // SUPPORT_HANDOVER_DEDUPE_WINDOW_SECONDS, return the handover with
                // EMPTY content — both consumers (generateAndSaveResponse /
                // ProcessAggregatedMessages) send nothing when content is empty, so
                // the customer receives silence instead of the same Support text
                // twice. The router decision itself (score, alert, cost) is unchanged.
                $earlierSupportMessage = $this->findRecentSupportPointingBotMessage($bot, $conversation);

                if ($earlierSupportMessage !== null) {
                    Log::info('Support router: duplicate handover suppressed', [
                        'bot_id' => $bot->id,
                        'conversation_id' => $conversation->id,
                        'earlier_message_id' => $earlierSupportMessage->id,
                    ]);

                    $routerDecision['duplicate_suppressed'] = true;

                    return [
                        'content' => '',
                        'model' => 'support_router',
                        'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                        'cost' => $routerDecision['cost'],
                        // 'openrouter' only when BOTH decision calls carried a real
                        // usage.cost; missing parts (filled as 0 by costOf) are 'incomplete'
                        'cost_source' => $routerDecision['cost_source'] ?? 'incomplete',
                        'order_payload' => null,
                        'support_router' => $routerDecision,
                    ];
                }

                return [
                    'content' => (string) ($bot->support_handover_message ?? ''),
                    'model' => 'support_router',
                    'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                    'cost' => $routerDecision['cost'],
                    // 'openrouter' only when BOTH decision calls carried a real
                    // usage.cost; missing parts (filled as 0 by costOf) are 'incomplete'
                    'cost_source' => $routerDecision['cost_source'] ?? 'incomplete',
                    'order_payload' => null,
                    'support_router' => $routerDecision,
                ];
            }
        }

        // Use RAGService to generate response (handles KB integration automatically)
        $first = $this->generateWithReplyGuards($bot, $userMessage, $history, $conversation, $flow, $timing);
        $result = $first['result'];
        $vipPriceResult = $first['vip'];
        $correctedContent = $first['corrected_content'];

        // บรรทัดตอบคำถามที่ใช้ราคาผิด (informational_price) — ยังไม่ทับคำตอบทันที:
        // regenerate อีกครั้งโดยแนบราคาที่ถูกต้องต่อท้ายข้อความลูกค้า เพื่อไม่ให้
        // ลูกค้าเสียคำตอบของคำถามเดิม (visible_order/order_payload คือชั้นความปลอด
        // ภัยด้านเงิน — ทับทันทีตามเดิม ไม่ retry)
        $vipRetry = null;
        $firstReason = null;
        if (($vipPriceResult['reason']['type'] ?? null) === 'informational_price') {
            $firstReason = $vipPriceResult['reason'];
            $price = number_format((float) ($vipPriceResult['reason']['expected'] ?? 0));
            // usage ของรอบแรกจะหายเมื่อคำตอบถูกแทนด้วยรอบ regenerate — เก็บไว้ก่อน
            // เพื่อบันทึกลง metadata.vip_retry_usage (ค่าจริงถึงจะถูกตัดเป็น 2 รอบ)
            // แต่ถ้ารอบแรกมาจาก cache (from_cache) แปลว่าไม่ได้เรียกโมเดล —
            // usage 0 token และ intent usage เก่าที่ติดมาต้องไม่ถูกบันทึก
            $firstPassFromCache = (bool) ($result['from_cache'] ?? false);
            $firstPassUsage = $result['usage'] ?? null;
            $firstPassModel = $result['model'] ?? null;
            $firstPassIntent = is_array($result['intent'] ?? null) ? $result['intent'] : null;
            // vip_retry_ms = wall time the informational-price correction ADDED
            // (the whole second guard pass); primary_ms still accumulates both passes.
            $retry = ReplyPhaseTimingCollector::measure(
                $timing,
                'vip_retry_ms',
                fn () => $this->generateWithReplyGuards(
                    $bot,
                    $userMessage."\n\n[ระบบ: ราคาที่ถูกต้องของลูกค้ารายนี้ NLMP/NLMBM = {$price} บาท/ตัว — ตอบคำถามเดิมของลูกค้าอีกครั้งโดยใช้ราคานี้ ห้ามพิมพ์ข้อความนี้ให้ลูกค้าเห็น]",
                    $history,
                    $conversation,
                    $flow,
                    $timing
                )
            );
            $result = $retry['result'];
            $vipPriceResult = $retry['vip'];
            $vipRetry = $vipPriceResult['corrected'] ? 'failed' : 'passed';
            if (! $firstPassFromCache && is_array($firstPassUsage)) {
                $result['vip_retry_usage'] = [
                    'model' => $firstPassModel,
                    'prompt_tokens' => (int) ($firstPassUsage['prompt_tokens'] ?? 0),
                    'completion_tokens' => (int) ($firstPassUsage['completion_tokens'] ?? 0),
                    'cost' => is_numeric($firstPassUsage['cost'] ?? null) ? (float) $firstPassUsage['cost'] : null,
                ];
            }
            // intent usage รอบแรกเก็บแยกจาก intent_usage (ของรอบสุดท้าย) ทั้งคู่
            // จึงถูกนับครบโดยไม่ซ้ำ — รอบไหนไม่ได้เรียก intent จะไม่มี key
            if (! $firstPassFromCache && is_array($firstPassIntent['usage'] ?? null)) {
                $result['vip_retry_intent_usage'] = [
                    'model' => $firstPassIntent['model_used'] ?? null,
                    'prompt_tokens' => (int) ($firstPassIntent['usage']['prompt_tokens'] ?? 0),
                    'completion_tokens' => (int) ($firstPassIntent['usage']['completion_tokens'] ?? 0),
                    'cost' => is_numeric($firstPassIntent['usage']['cost'] ?? null) ? (float) $firstPassIntent['usage']['cost'] : null,
                ];
            }
        }

        if ($vipPriceResult['corrected'] || $vipRetry !== null) {
            $logContext = [
                'bot_id' => $bot->id,
                'conversation_id' => $conversation?->id,
                // retry passed → the reply the guard replaced was the FIRST one
                'reason' => $vipRetry === 'passed' ? $firstReason : $vipPriceResult['reason'],
                // ข้อความเดิมถูกทับก่อนบันทึก DB — เก็บไว้ที่นี่ที่เดียวเพื่อย้อนตรวจ false positive
                'original_content' => mb_substr($correctedContent, 0, 1000),
            ];
            if ($vipRetry !== null) {
                $logContext['retry'] = $vipRetry;
            }
            Log::warning('VIP price guard corrected an inconsistent response', $logContext);
            $result['vip_price_guard'] = ['corrected' => true];
            if ($vipRetry !== null) {
                $result['vip_price_guard']['retry'] = $vipRetry;
            }
        }

        // Off-topic signal marker — เหมือน [[ORDER]] ด้านบน ตัดออกก่อนใครได้เห็น
        $offTopicExtracted = $this->offTopicSignal->extract($result['content'] ?? '');
        $result['content'] = $offTopicExtracted['clean'];
        $result['off_topic_triggered'] = $offTopicExtracted['triggered'];
        if ($offTopicExtracted['triggered'] && $result['content'] === '') {
            // LLM ปล่อยแค่ marker ไม่มีข้อความอื่นเลย — ถ้าปล่อยเป็นสตริงว่าง
            // ProcessAggregatedMessages จะไม่ส่งอะไรถึงลูกค้าเลย (if ($botMessage->content))
            $result['content'] = OffTopicCircuitBreaker::CANNED_MESSAGE;
        }
        if ($conversation !== null && $offTopicExtracted['triggered']) {
            $this->offTopicCircuitBreaker->recordTrigger($bot, $conversation);
        }

        // Output sanitizer — ตาข่ายสุดท้ายกันคำตอบหลุด (code block/markdown จริง/อ้างว่าเป็น AI)
        // ใช้กับทุกคำตอบ ไม่ใช่แค่ที่ถูกตีว่า off-topic
        $sanitizerResult = $this->outputSanitizer->check($result['content'] ?? '');
        if ($sanitizerResult['flagged']) {
            Log::warning('Guardrail output sanitizer triggered', [
                'bot_id' => $bot->id,
                'conversation_id' => $conversation?->id,
                'reason' => $sanitizerResult['reason'],
            ]);
            $result['content'] = OffTopicCircuitBreaker::CANNED_MESSAGE;
            $result['order_payload'] = null;
        }

        // ตัดหางความคิดหลุด ('เครดิตฟรี' + เศษ ASCII ท้ายกล่อง) — กติกาตายตัว ไม่เรียกโมเดล
        // วางถัดจาก sanitizer เพื่อครอบทุกคำตอบที่ผ่านจุดนี้ รวมที่ VIP price guard สร้างใหม่
        // คำตอบที่ไม่เข้ากติกาต้องออกไบต์เดิมทุกไบต์ (LeakTailGuard ไม่แตะ)
        // fail-safe: ตัวตัดพังก็ต้องส่งคำตอบเดิมไบต์เดิม — ห้ามทำให้ลูกค้าไม่ได้คำตอบ
        // (job จับแค่ OpenRouterException และ tries=1)
        $delimiter = (string) ($bot->settings?->multiple_bubbles_delimiter ?? '');
        try {
            $leakGuard = $this->leakTailGuard->guard(
                content: (string) ($result['content'] ?? ''),
                userMessage: $userMessage,
                history: $history,
                delimiter: $delimiter !== '' ? $delimiter : '|||',
            );
        } catch (\Throwable $e) {
            // log เฉพาะ id + ชนิด exception — ห้ามใส่ข้อความ exception เพราะอาจแต้มเนื้อหา
            Log::warning('Leak tail guard error', [
                'bot_id' => $bot->id,
                'conversation_id' => $conversation?->id,
                'event' => 'guard_error',
                'exception' => get_class($e),
            ]);
            $leakGuard = ['content' => (string) ($result['content'] ?? ''), 'events' => []];
        }
        $result['content'] = $leakGuard['content'];
        if ($leakGuard['events'] !== []) {
            foreach (array_unique($leakGuard['events']) as $event) {
                // log เฉพาะ id + ชนิดเหตุการณ์ — ห้าม log เนื้อหาข้อความ
                Log::warning('Leak tail guard event', [
                    'bot_id' => $bot->id,
                    'conversation_id' => $conversation?->id,
                    'event' => $event,
                ]);
            }
            $result['leak_guard'] = in_array(LeakTailGuard::EVENT_STRIPPED, $leakGuard['events'], true)
                ? LeakTailGuard::EVENT_STRIPPED
                : $leakGuard['events'][0];
        }

        // วัดก่อน ไม่เปลี่ยนพฤติกรรม — จบไม่ปกติ = เสี่ยงความคิดหลุดเข้าช่อง content:
        // log ไว้นับความถี่ ยังไม่ retry และไม่บล็อกคำตอบ (ตัดสินใจรอบหลังจากข้อมูลจริง)
        $finishReason = $result['finish_reason'] ?? null;
        if (is_string($finishReason) && $finishReason !== '' && $finishReason !== 'stop') {
            Log::warning('LLM finish_reason not stop', [
                'bot_id' => $bot->id,
                'conversation_id' => $conversation?->id,
                'model' => $result['model'] ?? null,
                'finish_reason' => $finishReason,
                'generation_id' => $result['id'] ?? null,
            ]);
        }

        // Ensure usage key exists with defaults (some models may not return usage data)
        if (! isset($result['usage'])) {
            $result['usage'] = [
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
            ];
            Log::warning('AI response missing usage data', [
                'model' => $result['model'] ?? 'unknown',
                'from_cache' => $result['from_cache'] ?? false,
            ]);
        }

        // Cost: real OpenRouter usage.cost when present (0 = a real value),
        // estimate only when OpenRouter returned no number — source is recorded
        // on the message row so the figure can be audited later.
        $resolved = $this->openRouter->resolveCost($result['usage'] ?? [], $result['model'] ?? null);
        $result['cost'] = $resolved['cost'];
        $result['cost_source'] = $resolved['cost_source'];

        // A real intent (decision-model) call's usage rides on the reply result —
        // persist it as metadata so this previously invisible spend is auditable.
        // Skipped intents (simple/high-stakes keywords) and errored intents carry
        // no usage array and are intentionally left out. Cache hits never record
        // one: no model call happened, and older cache entries still carry the
        // original call's usage inside their cached intent.
        $intentUsage = ($result['from_cache'] ?? false)
            ? null
            : ($result['intent']['usage'] ?? null);
        if (is_array($intentUsage)) {
            $result['intent_usage'] = [
                'model' => $result['intent']['model_used'] ?? null,
                'prompt_tokens' => (int) ($intentUsage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($intentUsage['completion_tokens'] ?? 0),
                'cost' => is_numeric($intentUsage['cost'] ?? null) ? (float) $intentUsage['cost'] : null,
            ];
        }

        // Support Router decision (score recorded even when not handing over) —
        // consumers (generateAndSaveResponse / ProcessAggregatedMessages) persist it
        // into message metadata the same way as stock_guard.
        if ($routerDecision !== null) {
            $result['support_router'] = $routerDecision;

            // Brief 2027-01-02 item 4: the router scored the message high but did
            // NOT hand over (the buying gate blocked it), yet the bot's own reply
            // still points the customer at the Support link — nobody told the
            // team. The handover alert (SupportRouterService) does not fire in
            // this case and the image path has its own alert; this covers the
            // text paths — generateAndSaveResponse and ProcessAggregatedMessages
            // (the job calls generateResponse once, so one alert per reply, no
            // duplicates). An alert failure must never break the customer reply.
            $finalContent = (string) ($result['content'] ?? '');
            if (($routerDecision['mode'] ?? null) === 'on'
                && ! ($routerDecision['handover'] ?? false)
                && (float) ($routerDecision['score'] ?? 0) >= (float) config('services.openrouter.support_router_threshold', 0.7)
                && $this->replyContainsHandoverUrl($bot, $finalContent)) {
                try {
                    app(TelegramAlertBotService::class)->notifySupportAlert(
                        $bot,
                        'คะแนน '.number_format((float) $routerDecision['score'], 2),
                        $finalContent,
                    );
                } catch (\Throwable $e) {
                    Log::warning('Support alert failed (high score, no handover)', [
                        'bot_id' => $bot->id,
                        'conversation_id' => $conversation->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $result;
    }

    /**
     * One reply-generation pass through the reply guard chain, in order:
     * RAG generation → stock guard → order-payload extract → VIP price guard.
     * The informational-price retry reuses this so the regenerated reply passes
     * through the exact same guards.
     *
     * @param  array<int, array{sender: string, content: string}>  $history
     * @return array{result: array<string, mixed>, vip: array{content: string, order_payload: ?array, corrected: bool, reason: ?array}, corrected_content: string}
     *                                                                                                                                                             corrected_content = the content as it was just before the VIP guard ran.
     */
    private function generateWithReplyGuards(
        Bot $bot,
        string $userMessage,
        array $history,
        ?Conversation $conversation,
        $flow,
        ?ReplyPhaseTimingCollector $timing = null
    ): array {
        $result = $this->ragService->generateResponse(
            bot: $bot,
            userMessage: $userMessage,
            conversationHistory: $history,
            conversation: $conversation,
            flow: $flow,
            timing: $timing
        );

        // Stock Guard: hard-block selling out-of-stock products
        // (guard แก้ข้อความได้ 3 แบบ: ทับทั้งก้อน, ตัดท่อน upsell, ต่อท้ายว่าหมด —
        //  ต้องรับ content กลับมาทุกแบบ ไม่ใช่เฉพาะตอน blocked)
        $guardResult = $this->stockGuard->validate($result['content'], $userMessage);
        if (($guardResult['content'] ?? $result['content']) !== $result['content']) {
            $result['stock_guard'] = [
                'blocked' => $guardResult['blocked'],
                'blocked_products' => $guardResult['blocked_products'] ?? [],
                'original_preview' => mb_substr($result['content'], 0, 300),
            ];
            $result['content'] = $guardResult['content'];
        }

        // ตัดบล็อกออเดอร์ออกจากข้อความก่อนใครได้เห็น — ทำที่นี่จุดเดียวเพราะทั้ง webhook
        // pipeline และ ProcessAggregatedMessages ผ่านเมธอดนี้เสมอ (ทางออกอื่นทั้งหมด
        // — LINE push, Flex, bubbles, หน้าเว็บ — อ่านจาก content ที่ผ่านตรงนี้แล้ว)
        $result['order_payload'] = null;
        if (config('delivery.order_payload_enabled', false)) {
            $extracted = $this->orderPayload->extract($result['content'] ?? '');
            $result['content'] = $extracted['clean'];
            $result['order_payload'] = $extracted['payload'];
        }

        $correctedContent = (string) ($result['content'] ?? '');

        // Financial safety net: prompts guide the model, but canonical VIP prices
        // are enforced server-side before text, Flex, or order metadata can leave.
        $vipPriceResult = $this->vipPriceGuard->enforce(
            $result['content'] ?? '',
            $result['order_payload'],
            $conversation
        );
        $result['content'] = $vipPriceResult['content'];
        $result['order_payload'] = $vipPriceResult['order_payload'];

        return ['result' => $result, 'vip' => $vipPriceResult, 'corrected_content' => $correctedContent];
    }

    /**
     * Generate a response and save it to the conversation.
     */
    public function generateAndSaveResponse(
        Bot $bot,
        Conversation $conversation,
        Message $userMessage,
        ?ReplyPhaseTimingCollector $timing = null
    ): Message {
        try {
            $result = $this->generateResponse(
                $bot,
                $userMessage->content,
                $conversation,
                excludeMessageIds: [$userMessage->id],
                timing: $timing
            );

            // Build message data with RAG metadata
            $messageData = [
                'sender' => 'bot',
                'content' => $result['content'],
                'type' => 'text',
                'model_used' => $result['model'] ?? 'unknown',
                'prompt_tokens' => $result['usage']['prompt_tokens'] ?? 0,
                'completion_tokens' => $result['usage']['completion_tokens'] ?? 0,
                'cost' => $result['cost'] ?? 0,
                // Enhanced usage tracking (OpenRouter Best Practice)
                'cached_tokens' => $result['usage']['cached_tokens'] ?? null,
                'reasoning_tokens' => $result['usage']['reasoning_tokens'] ?? null,
                'reasoning_content' => $result['reasoning'] ?? null,
            ];

            $metadata = [];
            if (! empty($result['rag']) && $result['rag']['enabled']) {
                $metadata['rag'] = $result['rag'];
            }
            // แหล่งความจริงของจำนวนสินค้า — เส้นทางเงินอ่านจากตรงนี้ก่อน regex (Task 10)
            if (! empty($result['order_payload'])) {
                $metadata['order_payload'] = $result['order_payload'];
            }
            // Support Router decision (shadow score / handover) — บันทึกไว้ตรวจย้อนหลัง
            // ว่า router ตัดสินอะไร ทำงานเหมือน stock_guard ด้านบน
            if (! empty($result['support_router'])) {
                $metadata['support_router'] = $result['support_router'];
            }
            // ธงตัวตัดหางความคิดหลุด (stripped / mid_sentence / would_empty) — นับจาก DB ภายหลังได้
            if (! empty($result['leak_guard'])) {
                $metadata['leak_guard'] = $result['leak_guard'];
            }
            // แหล่งที่มาของยอด cost บนแถวนี้ (openrouter = ค่าจริง, estimate = สูตรประมาณ)
            if (! empty($result['cost_source'])) {
                $metadata['cost_source'] = $result['cost_source'];
            }
            // usage ของการเรียก intent จริง (decision model) — เดิมค่าส่วนนี้มองไม่เห็นเลย
            if (! empty($result['intent_usage'])) {
                $metadata['intent_usage'] = $result['intent_usage'];
            }
            // usage รอบแรกที่ถูกแทนด้วยรอบ regenerate ราคา VIP — ไม่งั้นค่ารอบนั้นหายไปเลย
            if (! empty($result['vip_retry_usage'])) {
                $metadata['vip_retry_usage'] = $result['vip_retry_usage'];
            }
            // intent usage รอบแรกของ VIP retry (แยกจาก intent_usage ของรอบสุดท้าย)
            if (! empty($result['vip_retry_intent_usage'])) {
                $metadata['vip_retry_intent_usage'] = $result['vip_retry_intent_usage'];
            }
            // หลักฐานการเรียกโมเดล — เคส finish_reason ผิดปกติเปิดข้อความดิบใน OpenRouter
            // ตาม id นี้ได้ (cache / circuit breaker / support_router ไม่มีค่า → null ไม่พัง)
            $metadata['llm'] = [
                'generation_id' => $result['id'] ?? null,
                'finish_reason' => $result['finish_reason'] ?? null,
            ];
            if ($metadata !== []) {
                $messageData['metadata'] = $metadata;
            }

            // Create bot response message
            $botMessage = $conversation->messages()->create($messageData);

            // Update bot stats
            $bot->increment('total_messages');
            $bot->update(['last_active_at' => now()]);

            // Auto-extract entities from conversation (async, throttled every 5 messages)
            if (ExtractEntitiesJob::shouldExtract($conversation)) {
                ExtractEntitiesJob::dispatch($conversation);
            }

            return $botMessage;
        } catch (OpenRouterException $e) {
            Log::error('AI response generation failed', [
                'bot_id' => $bot->id,
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);

            // Create error message
            $botMessage = $conversation->messages()->create([
                'sender' => 'bot',
                'content' => $this->getErrorMessage($e, $bot),
                'type' => 'text',
            ]);

            // Outage bookkeeping (tag model_error="auth" + owner alert) อยู่ที่เดียวกลาง
            // สำหรับทั้งสองจุดที่สร้างแถว auth-failure — no-op เมื่อไม่ใช่ 401/403
            $this->outageNotice->handleAuthFailure($botMessage, $bot, $e);

            return $botMessage;
        }
    }

    /**
     * Get conversation history for context.
     */
    protected function getConversationHistory(Conversation $conversation, int $limit = 10, array $excludeMessageIds = []): array
    {
        $query = $conversation->messages()
            ->whereIn('sender', ['user', 'bot']);

        if ($excludeMessageIds !== []) {
            $query->whereNotIn('id', $excludeMessageIds);
        }

        // Filter out messages before context was cleared
        if ($conversation->context_cleared_at) {
            $query->where('created_at', '>', $conversation->context_cleared_at);
        }

        return $query->latest()
            ->take($limit)
            ->get()
            ->reverse()
            // A suppressed handover row (content '') must never reach the chat
            // model or the router's recent_conversation as an empty turn —
            // dropped AFTER the window slice so every non-empty row and its
            // order stay exactly as before (Lead widening, 2026-11-12).
            ->filter(fn (Message $msg) => $msg->content !== null && $msg->content !== '')
            ->map(fn (Message $msg) => [
                'sender' => $msg->sender,
                'content' => $msg->content,
            ])
            ->values()
            ->toArray();
    }

    /**
     * A bot message of THIS conversation, created within the last
     * SUPPORT_HANDOVER_DEDUPE_WINDOW_SECONDS, that already points the customer
     * to Support: model_used = support_router with non-empty content, OR content
     * containing a URL extracted from support_handover_message.
     *
     * The URL rule repeats LineWebhookResponseService::visionReplyTargetsSupport()
     * on purpose: sharing it would require editing that file (its behaviour must
     * not change) on top of a new shared helper. Keep the two regexes in sync.
     */
    private function findRecentSupportPointingBotMessage(Bot $bot, Conversation $conversation): ?Message
    {
        $recentBotMessages = $conversation->messages()
            ->where('sender', 'bot')
            ->where('created_at', '>=', now()->subSeconds(self::SUPPORT_HANDOVER_DEDUPE_WINDOW_SECONDS))
            ->orderBy('id')
            ->get(['id', 'content', 'model_used']);

        $handoverUrls = $this->handoverUrls($bot);

        return $recentBotMessages->first(function (Message $message) use ($handoverUrls) {
            if ($message->model_used === 'support_router' && (string) $message->content !== '') {
                return true;
            }

            foreach ($handoverUrls as $url) {
                if (str_contains((string) $message->content, $url)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * URLs extracted from the handover message with https?://\S+ — empty when
     * the bot's support_handover_message carries no URL.
     *
     * @return list<string>
     */
    private function handoverUrls(Bot $bot): array
    {
        $handoverMessage = $bot->support_handover_message;

        if (! is_string($handoverMessage) || $handoverMessage === '') {
            return [];
        }

        preg_match_all('/https?:\/\/\S+/', $handoverMessage, $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * True when the final reply contains any URL from the bot's
     * support_handover_message — same matching as the image path's
     * visionReplyTargetsSupport (checks existing text, no extra model call).
     */
    private function replyContainsHandoverUrl(Bot $bot, string $content): bool
    {
        if ($content === '') {
            return false;
        }

        foreach ($this->handoverUrls($bot) as $url) {
            if (str_contains($content, $url)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get default system prompt for a bot.
     */
    protected function getDefaultSystemPrompt(Bot $bot): string
    {
        return <<<PROMPT
You are a helpful AI assistant for {$bot->name}.
Be friendly, professional, and helpful.
Respond in the same language as the user's message.
If you don't know something, be honest about it.
Keep responses concise but informative.
PROMPT;
    }

    /**
     * Get user-friendly error message (Thai — customers are Thai-speaking).
     *
     * Public so webhook jobs that call generateResponse() directly can reuse the same
     * copy instead of sending silence (or a raw English error) on failure.
     *
     * $bot: ผู้ถือการตั้งค่า "เมื่อบอทล่ม" — ข้อความ down อ่านสดจาก bot_settings ต่อบอท
     * (การ์ด outage-settings B2) แต่ต้องไม่มีทางโยนออกจาก method นี้: อ่านล้ม = ใช้
     * ข้อความเริ่มต้น แถวคำตอบยังถูกบันทึก ติด tag และส่งให้ลูกค้าตามปกติ (card addition #1)
     */
    public function getErrorMessage(OpenRouterException $e, ?Bot $bot = null): string
    {
        if ($e->isRateLimited()) {
            return 'ตอนนี้มีข้อความเข้ามาเยอะมากครับ 🙏 รบกวนพี่รอสักครู่แล้วส่งใหม่อีกครั้งนะครับ';
        }

        if ($e->isAuthError()) {
            try {
                $stored = $bot === null
                    ? null
                    : BotSetting::query()->where('bot_id', $bot->id)->value('outage_down_message');

                return OutageMessageText::resolve(is_string($stored) ? $stored : null, OutageMessageText::DOWN_REPLY);
            } catch (\Throwable) {
                return OutageMessageText::DOWN_REPLY;
            }
        }

        return 'ขอโทษครับ ระบบใช้เวลาประมวลผลนานกว่าปกติ 🙏 รบกวนพี่พิมพ์เข้ามาอีกครั้งนะครับ เดี๋ยวตอบให้เลยครับ';
    }

    /**
     * Test bot configuration.
     */
    public function testBotConfiguration(Bot $bot, string $testMessage = 'Hello!'): array
    {
        return $this->generateResponse($bot, $testMessage);
    }

    /**
     * Check if AI service is available.
     */
    public function isAvailable(): bool
    {
        return $this->openRouter->isConfigured() && $this->openRouter->testConnection();
    }

    /**
     * List available models.
     */
    public function listModels(): array
    {
        return $this->openRouter->listModels();
    }

    /**
     * Get recommended models for different use cases.
     */
    public function getRecommendedModels(): array
    {
        return [
            'quality' => [
                'id' => 'anthropic/claude-3.5-sonnet',
                'name' => 'Claude 3.5 Sonnet',
                'description' => 'Best quality responses',
                'cost_per_million_tokens' => 3.00,
            ],
            'balanced' => [
                'id' => 'openai/gpt-4o',
                'name' => 'GPT-4o',
                'description' => 'Good balance of quality and cost',
                'cost_per_million_tokens' => 2.50,
            ],
            'economical' => [
                'id' => 'openai/gpt-4o-mini',
                'name' => 'GPT-4o Mini',
                'description' => 'Cost-effective for simple tasks',
                'cost_per_million_tokens' => 0.15,
            ],
            'open_source' => [
                'id' => 'meta-llama/llama-3.1-70b-instruct',
                'name' => 'Llama 3.1 70B',
                'description' => 'Open source alternative',
                'cost_per_million_tokens' => 0.52,
            ],
        ];
    }
}
