<?php

namespace Tests\Unit\Services;

use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\AIService;
use App\Services\RAGService;
use App\Services\StockGuardService;
use App\Services\VipPriceGuardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * messages.cost must carry the REAL OpenRouter cost whenever usage.cost came
 * back as a number (0 = a real free call), falling back to estimateCost() only
 * when no cost was returned. The source of the number is persisted in
 * metadata.cost_source, a real intent-call's usage is persisted in
 * metadata.intent_usage, and a VIP informational-price retry keeps the first
 * pass usage in metadata.vip_retry_usage instead of losing it.
 */
class AIServiceRealCostTest extends TestCase
{
    use RefreshDatabase;

    private const DECISIONS_URL = 'https://openrouter.ai/api/alpha/decisions';

    private Bot $bot;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'services.openrouter.api_key' => 'test-key',
            'services.openrouter.support_router_mode' => 'off',
            'services.openrouter.decisions_url' => self::DECISIONS_URL,
            'delivery.order_payload_enabled' => false,
        ]);

        $user = User::factory()->create();
        $this->bot = Bot::factory()->create(['user_id' => $user->id, 'context_window' => 10]);
        $this->conversation = Conversation::factory()->create(['bot_id' => $this->bot->id]);
    }

    private function userMessage(string $content = 'สวัสดีครับ'): Message
    {
        return Message::factory()->create([
            'conversation_id' => $this->conversation->id,
            'sender' => 'user',
            'content' => $content,
        ]);
    }

    private function mockRag(array $result): void
    {
        $this->mock(RAGService::class, function ($m) use ($result) {
            $m->shouldReceive('generateResponse')->once()->andReturn($result);
        });
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });
    }

    #[Test]
    public function test_real_cost_from_openrouter_is_recorded_with_openrouter_source(): void
    {
        $this->mockRag($this->ragReply(usageCost: 0.0123));

        $botMessage = app(AIService::class)->generateAndSaveResponse(
            $this->bot,
            $this->conversation,
            $this->userMessage()
        );

        $this->assertEqualsWithDelta(0.0123, (float) $botMessage->cost, 1e-12);
        $this->assertSame('openrouter', $botMessage->metadata['cost_source']);
    }

    #[Test]
    public function test_zero_cost_is_a_real_value_and_kept_as_openrouter_source(): void
    {
        $this->mockRag($this->ragReply(usageCost: 0));

        $botMessage = app(AIService::class)->generateAndSaveResponse(
            $this->bot,
            $this->conversation,
            $this->userMessage()
        );

        $this->assertEqualsWithDelta(0.0, (float) $botMessage->cost, 1e-12);
        $this->assertSame('openrouter', $botMessage->metadata['cost_source']);
    }

    #[Test]
    public function test_missing_cost_falls_back_to_estimate_and_marks_estimate_source(): void
    {
        $this->mockRag($this->ragReply(usageCost: null));

        $botMessage = app(AIService::class)->generateAndSaveResponse(
            $this->bot,
            $this->conversation,
            $this->userMessage()
        );

        // estimateCost(): (1000/1M)*$1 + (500/1M)*$2 = 0.002 for the unknown-model mid price
        $this->assertEqualsWithDelta(0.002, (float) $botMessage->cost, 1e-12);
        $this->assertSame('estimate', $botMessage->metadata['cost_source']);
    }

    #[Test]
    public function test_cache_hit_answer_records_zero_cost_and_estimate_source(): void
    {
        $this->mockRag([
            'content' => 'คำตอบจากแคช',
            'from_cache' => true,
            'cache_match_type' => 'semantic',
            'cache_similarity' => 0.92,
            'intent' => ['intent' => 'cached', 'confidence' => 1.0],
            'rag' => [],
            'complexity' => [],
            'models_used' => ['chat' => 'cached'],
            'model' => 'cached',
            'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
        ]);

        $botMessage = app(AIService::class)->generateAndSaveResponse(
            $this->bot,
            $this->conversation,
            $this->userMessage()
        );

        $this->assertEqualsWithDelta(0.0, (float) $botMessage->cost, 1e-12);
        $this->assertSame('estimate', $botMessage->metadata['cost_source']);
        $this->assertArrayNotHasKey('intent_usage', $botMessage->metadata);
    }

    #[Test]
    public function test_intent_usage_is_recorded_when_a_real_intent_call_ran(): void
    {
        $reply = $this->ragReply(usageCost: 0.005);
        $reply['intent'] = [
            'intent' => 'knowledge',
            'confidence' => 0.9,
            'model_used' => 'google/gemini-decision-2',
            'method' => 'llm_decision',
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 20, 'total_tokens' => 320, 'cost' => 0.00045],
        ];
        $this->mockRag($reply);

        $botMessage = app(AIService::class)->generateAndSaveResponse(
            $this->bot,
            $this->conversation,
            $this->userMessage()
        );

        $this->assertSame([
            'model' => 'google/gemini-decision-2',
            'prompt_tokens' => 300,
            'completion_tokens' => 20,
            'cost' => 0.00045,
        ], $botMessage->metadata['intent_usage']);
    }

    #[Test]
    public function test_intent_usage_is_absent_when_intent_was_skipped(): void
    {
        $reply = $this->ragReply(usageCost: 0.005);
        $reply['intent'] = [
            'intent' => 'chat',
            'confidence' => 1.0,
            'model_used' => null,
            'method' => 'simple_message_skip',
            'skipped' => true,
            'usage' => null,
        ];
        $this->mockRag($reply);

        $botMessage = app(AIService::class)->generateAndSaveResponse(
            $this->bot,
            $this->conversation,
            $this->userMessage()
        );

        $this->assertArrayNotHasKey('intent_usage', $botMessage->metadata);
    }

    #[Test]
    public function test_intent_usage_is_absent_when_intent_errored(): void
    {
        $reply = $this->ragReply(usageCost: 0.005);
        $reply['intent'] = [
            'intent' => 'chat',
            'confidence' => 0,
            'model_used' => null,
            'method' => 'error_fallback',
            'error' => 'boom',
        ];
        $this->mockRag($reply);

        $botMessage = app(AIService::class)->generateAndSaveResponse(
            $this->bot,
            $this->conversation,
            $this->userMessage()
        );

        $this->assertArrayNotHasKey('intent_usage', $botMessage->metadata);
    }

    #[Test]
    public function test_vip_retry_keeps_first_pass_usage_and_costs_the_final_answer(): void
    {
        $first = $this->ragReply(usageCost: 0.0007);
        $second = $this->ragReply(usageCost: 0.0009);
        $this->mock(RAGService::class, function ($m) use ($first, $second) {
            $m->shouldReceive('generateResponse')->twice()->andReturn($first, $second);
        });
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });
        $this->mock(VipPriceGuardService::class, function ($m) {
            $m->shouldReceive('enforce')->twice()->andReturn(
                [
                    'content' => 'CANNED FIRST',
                    'order_payload' => null,
                    'corrected' => true,
                    'reason' => [
                        'type' => 'informational_price',
                        'line' => 'ราคา 1,100 บาท',
                        'amounts' => [1100.0],
                        'expected' => 1000.0,
                    ],
                ],
                ['content' => 'คำตอบที่สองถูกต้อง', 'order_payload' => null, 'corrected' => false, 'reason' => null],
            );
        });
        Log::spy();

        $botMessage = app(AIService::class)->generateAndSaveResponse(
            $this->bot,
            $this->conversation,
            $this->userMessage('ราคาเท่าไหร่ครับ')
        );

        // messages.cost = the FINAL answer's real cost (the retry pass)
        $this->assertEqualsWithDelta(0.0009, (float) $botMessage->cost, 1e-12);
        $this->assertSame('openrouter', $botMessage->metadata['cost_source']);
        // the first pass's usage survives in metadata instead of vanishing
        $this->assertSame([
            'model' => 'test/model',
            'prompt_tokens' => 1000,
            'completion_tokens' => 500,
            'cost' => 0.0007,
        ], $botMessage->metadata['vip_retry_usage']);
    }

    #[Test]
    public function test_support_handover_message_records_router_cost_with_openrouter_source(): void
    {
        $this->bot->forceFill([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่',
        ])->save();
        $this->userMessage('สวัสดีครับ');
        Message::factory()->create([
            'conversation_id' => $this->conversation->id,
            'sender' => 'bot',
            'content' => 'สนใจสินค้าตัวไหนครับ',
        ]);
        $userMessage = Message::factory()->create([
            'conversation_id' => $this->conversation->id,
            'sender' => 'user',
            'content' => 'บัญชีโดนแบนครับ',
        ]);

        // support score 0.9 => handover; support usage.cost 0.0000639 + buying 0.0000021
        Http::fake([
            self::DECISIONS_URL => function ($request) {
                if (isset($request->data()['questions']['buying'])) {
                    return Http::response([
                        'model' => 'openai/gpt-6-luna-decisions-20261006',
                        'answers' => ['buying' => ['type' => 'noul', 'noul' => 0.25]],
                        'usage' => ['input_tokens' => 31, 'output_tokens' => 0, 'cost' => 0.0000021],
                        'id' => 'gen-dec-buy',
                        'provider' => 'OpenAI',
                    ]);
                }

                return Http::response([
                    'model' => 'openai/gpt-6-luna-decisions-20261006',
                    'answers' => ['support' => ['type' => 'noul', 'noul' => 0.9]],
                    'usage' => ['input_tokens' => 639, 'output_tokens' => 0, 'cost' => 0.0000639],
                    'id' => 'gen-dec-123',
                    'provider' => 'OpenAI',
                ]);
            },
        ]);
        $this->mock(RAGService::class, function ($m) {
            $m->shouldReceive('generateResponse')->never();
        });

        $botMessage = app(AIService::class)->generateAndSaveResponse($this->bot, $this->conversation, $userMessage);

        $this->assertSame('support_router', $botMessage->model_used);
        $this->assertEqualsWithDelta(0.000066, (float) $botMessage->cost, 1e-12);
        $this->assertSame('openrouter', $botMessage->metadata['cost_source']);
    }

    /**
     * A normal reply result as RAGService returns it: tokens 1000/500 and a
     * usage.cost that may be a number or null.
     */
    private function ragReply(int|float|null $usageCost): array
    {
        return [
            'content' => 'คำตอบปกติจากบอท',
            'model' => 'test/model',
            'usage' => [
                'prompt_tokens' => 1000,
                'completion_tokens' => 500,
                'total_tokens' => 1500,
                'cost' => $usageCost,
            ],
        ];
    }
}
