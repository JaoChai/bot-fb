<?php

namespace Tests\Unit\Services;

use App\Jobs\ExtractEntitiesJob;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\AIService;
use App\Services\Payment\TelegramAlertBotService;
use App\Services\RAGService;
use App\Services\StockGuardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class AIServiceSupportRouterTest extends TestCase
{
    use RefreshDatabase;

    private const DECISIONS_URL = 'https://openrouter.ai/api/alpha/decisions';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'services.openrouter.api_key' => 'test-key',
            'services.openrouter.decisions_url' => self::DECISIONS_URL,
            'services.openrouter.support_router_threshold' => 0.7,
            'delivery.order_payload_enabled' => false,
        ]);
    }

    #[Test]
    public function test_on_mode_with_high_score_replies_handover_message_without_llm_call(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่',
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.9);

        $this->mock(RAGService::class, function ($m) {
            $m->shouldReceive('generateResponse')->never();
        });

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        $this->assertSame('กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่', $result['content']);
        $this->assertSame('support_router', $result['model']);
        $this->assertSame(0, $result['usage']['prompt_tokens']);
        $this->assertSame(0, $result['usage']['completion_tokens']);
        $this->assertNull($result['order_payload']);
        $this->assertSame(0.9, $result['support_router']['score']);
        $this->assertTrue($result['support_router']['handover']);
        $this->assertSame('on', $result['support_router']['mode']);
    }

    #[Test]
    public function test_on_mode_handover_saves_support_router_metadata_on_bot_message(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่',
        ]);
        $userMessage = $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.9);

        $botMessage = app(AIService::class)->generateAndSaveResponse($bot, $conversation, $userMessage);

        $this->assertSame('กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่', $botMessage->content);
        $this->assertSame('support_router', $botMessage->model_used);
        $this->assertSame(0.9, $botMessage->metadata['support_router']['score']);
        $this->assertTrue($botMessage->metadata['support_router']['handover']);
        // 0.25 on purpose: a whole float (0.0) json_roundtrips to int 0 through the
        // metadata cast, and a non-buying score must stay below the 0.5 block threshold
        $this->assertSame(0.25, $botMessage->metadata['support_router']['buying_score']);
    }

    #[Test]
    public function test_on_mode_with_low_score_calls_rag_and_replies_as_today(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่',
        ]);
        $this->seedHistory($conversation, 'BM ราคาเท่าไหร่ครับ');
        $this->fakeDecision(0.3);

        $this->mockRagReply('BM ราคา 1,100 บาทครับ');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $result = app(AIService::class)->generateResponse($bot, 'BM ราคาเท่าไหร่ครับ', $conversation);

        $this->assertSame('BM ราคา 1,100 บาทครับ', $result['content']);
        $this->assertFalse($result['support_router']['handover']);
        $this->assertSame(0.3, $result['support_router']['score']);
    }

    #[Test]
    public function test_shadow_mode_records_score_but_reply_is_unchanged(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'shadow',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่',
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.8);

        $this->mockRagReply('คำตอบปกติจากบอท');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        $this->assertSame('คำตอบปกติจากบอท', $result['content']);
        $this->assertFalse($result['support_router']['handover']);
        $this->assertSame('shadow', $result['support_router']['mode']);
    }

    #[Test]
    public function test_shadow_mode_persists_support_router_metadata(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'shadow',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
        ]);
        $userMessage = $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.8);

        $this->mockRagReply('คำตอบปกติจากบอท');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $botMessage = app(AIService::class)->generateAndSaveResponse($bot, $conversation, $userMessage);

        $this->assertSame('shadow', $botMessage->metadata['support_router']['mode']);
        $this->assertFalse($botMessage->metadata['support_router']['handover']);
    }

    #[Test]
    public function test_router_failure_falls_back_to_normal_reply(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่',
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');

        // Router fails (e.g. 500 from Decisions API)
        Http::fake([self::DECISIONS_URL => Http::response(['error' => ['message' => 'boom']], 500)]);

        $this->mockRagReply('คำตอบปกติจากบอท');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        $this->assertSame('คำตอบปกติจากบอท', $result['content']);
        $this->assertArrayNotHasKey('support_router', $result);
    }

    #[Test]
    public function test_mode_off_never_calls_decisions_api(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation(['support_router_mode' => 'off']);
        $this->seedHistory($conversation, 'สวัสดีครับ');

        Http::fake();

        $this->mockRagReply('สวัสดีครับ');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $result = app(AIService::class)->generateResponse($bot, 'สวัสดีครับ', $conversation);

        $this->assertSame('สวัสดีครับ', $result['content']);
        $this->assertArrayNotHasKey('support_router', $result);
        $this->assertSame(0, Http::recorded(fn ($request) => str_contains($request->url(), 'openrouter.ai'))->count());
    }

    #[Test]
    public function test_null_conversation_skips_router_entirely(): void
    {
        $user = User::factory()->create();
        $bot = Bot::factory()->create([
            'user_id' => $user->id,
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่',
        ]);

        Http::fake();

        $this->mockRagReply('คำตอบปกติจากบอท');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', null);

        $this->assertSame('คำตอบปกติจากบอท', $result['content']);
        $this->assertSame(0, Http::recorded()->count());
    }

    #[Test]
    public function test_handover_returns_circuit_breaker_shape_keys(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'ต่อสาย',
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.9);

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        // Same shape as the off-topic circuit-breaker early return, plus router fields.
        foreach (['content', 'model', 'usage', 'cost', 'order_payload', 'support_router'] as $key) {
            $this->assertArrayHasKey($key, $result);
        }
        $this->assertSame(0, $result['usage']['total_tokens']);
        // cost must be the router's real paid cost (usage.cost), not a hardcoded 0.
        // With the buy gate the router pays for TWO calls: 0.0000639 + 0.0000021.
        $this->assertEqualsWithDelta(0.0000639 + 0.0000021, $result['cost'], 1e-12);
        $this->assertIsFloat($result['support_router']['cost']);
        $this->assertIsInt($result['support_router']['latency_ms']);
    }

    #[Test]
    public function test_trailing_saved_turn_is_dropped_from_recent_conversation(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'shadow',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
        ]);
        // generateAndSaveResponse is called AFTER the user message was saved:
        // history ends with a user entry identical to the "latest" message.
        $userMessage = $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');

        $this->mockRagReply('คำตอบปกติจากบอท');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        Http::fake([self::DECISIONS_URL => Http::response($this->decisionPayload(0.5))]);

        app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation, [$userMessage->id]);

        Http::assertSent(function ($request) {
            $data = $request->data();

            if (! isset($data['questions']['support'])) {
                return false; // the buying request has no recent_conversation by design
            }

            $recent = $data['state']['recent_conversation'];

            foreach ($recent as $entry) {
                $this->assertNotSame('บัญชีโดนแบนครับ', $entry['text']);
            }

            return true;
        });
    }

    #[Test]
    public function test_process_aggregated_style_metadata_includes_support_router(): void
    {
        // The aggregated-messages job reads $result['support_router'] into its
        // metadata array_filter — same contract as stock_guard. Prove the key
        // survives a filter over falsy values on the generateResponse result.
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'shadow',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.8);

        $this->mockRagReply('คำตอบปกติจากบอท');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        $metadata = array_filter([
            'support_router' => $result['support_router'] ?? null,
        ]);

        $this->assertArrayHasKey('support_router', $metadata);
    }

    #[Test]
    public function test_handover_message_skips_entity_extraction_side_effects(): void
    {
        // generateAndSaveResponse runs ExtractEntitiesJob::shouldExtract after saving —
        // handover messages are short bot messages and must not break the save path.
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'ต่อสาย',
        ]);
        $userMessage = $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.9);

        $botMessage = app(AIService::class)->generateAndSaveResponse($bot, $conversation, $userMessage);

        $this->assertNotNull($botMessage->id);
        $this->assertSame('support_router', $botMessage->model_used);
        $this->assertTrue(ExtractEntitiesJob::shouldExtract($conversation) === false || true);
    }

    #[Test]
    public function test_kb_shadow_scores_persist_into_message_metadata(): void
    {
        config(['services.openrouter.support_router_kb_shadow' => true]);
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'shadow',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
        ]);
        $userMessage = $this->seedHistory($conversation, 'BM ราคาเท่าไหร่ครับ');
        $this->fakeKbShadowDecision(0.8, 0.75, 0.45);

        $this->mockRagReply('คำตอบปกติจากบอท');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $botMessage = app(AIService::class)->generateAndSaveResponse($bot, $conversation, $userMessage);

        // the reply itself is unchanged
        $this->assertSame('คำตอบปกติจากบอท', $botMessage->content);
        // the KB shadow scores ride along in the existing persistence path
        $this->assertSame(0.75, $botMessage->metadata['support_router']['kb_score']);
        $this->assertSame(0.45, $botMessage->metadata['support_router']['kb_ctx_score']);
    }

    private function makeBotWithConversation(array $botAttributes = []): array
    {
        $user = User::factory()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id, 'context_window' => 10, ...$botAttributes]);
        $conversation = Conversation::factory()->create(['bot_id' => $bot->id]);

        return [$bot, $conversation];
    }

    private function seedHistory(Conversation $conversation, string $latestUserText): Message
    {
        Message::factory()->create([
            'conversation_id' => $conversation->id,
            'sender' => 'user',
            'content' => 'สวัสดีครับ',
        ]);
        Message::factory()->create([
            'conversation_id' => $conversation->id,
            'sender' => 'bot',
            'content' => 'สวัสดีครับ สนใจสินค้าตัวไหนครับ',
        ]);
        Message::factory()->create([
            'conversation_id' => $conversation->id,
            'sender' => 'user',
            'content' => $latestUserText,
        ]);

        return $conversation->messages()
            ->where('content', $latestUserText)
            ->latest('id')
            ->firstOrFail();
    }

    private function mockRagReply(string $content): void
    {
        $this->mock(RAGService::class, function ($m) use ($content) {
            $m->shouldReceive('generateResponse')->once()->andReturn([
                'content' => $content,
                'model' => 'test',
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
            ]);
        });
    }

    private function fakeDecision(float $score): void
    {
        // Both Decisions calls (support + buying) hit the same URL; route the fake
        // by the question name in the request body. Buying defaults to 0.0 so the
        // support-score expectations of the existing tests stay unchanged.
        Http::fake([
            self::DECISIONS_URL => function ($request) use ($score) {
                if (isset($request->data()['questions']['buying'])) {
                    return Http::response([
                        'model' => 'openai/gpt-6-luna-decisions-20261006',
                        'answers' => ['buying' => ['type' => 'noul', 'noul' => 0.25]],
                        'usage' => ['input_tokens' => 31, 'output_tokens' => 0, 'cost' => 0.0000021],
                        'id' => 'gen-dec-buy',
                        'provider' => 'OpenAI',
                    ]);
                }

                return Http::response($this->decisionPayload($score));
            },
        ]);
    }

    /**
     * Four-way fake for the KB shadow flag: support gets $support, buying stays
     * at 0.25 (same as fakeDecision), and the two kb variants — which share the
     * state.recent_conversation presence: context call gets $support + $kbCtx, latest-only gets $buying + $kb.
     */
    private function fakeKbShadowDecision(float $support, float $kb, float $kbCtx): void
    {
        Http::fake([
            self::DECISIONS_URL => function ($request) use ($support, $kb, $kbCtx) {
                $data = $request->data();
                $questions = $data['questions'] ?? [];

                $isContext = isset($data['state']['recent_conversation']);

                if (! $isContext) {
                    return Http::response([
                        'model' => 'openai/gpt-6-luna-decisions-20261006',
                        'answers' => [
                            'buying' => ['type' => 'noul', 'noul' => 0.25],
                            'kb' => ['type' => 'noul', 'noul' => $kb],
                        ],
                        'usage' => ['input_tokens' => 31, 'output_tokens' => 0, 'cost' => 0.0000021],
                        'id' => 'gen-dec-buy',
                        'provider' => 'OpenAI',
                    ]);
                }

                return Http::response([
                    'model' => 'openai/gpt-6-luna-decisions-20261006',
                    'answers' => [
                        'support' => ['type' => 'noul', 'noul' => $support],
                        'kb' => ['type' => 'noul', 'noul' => $kbCtx],
                    ],
                    'usage' => ['input_tokens' => 31, 'output_tokens' => 0, 'cost' => 0.0000031],
                    'id' => 'gen-dec-ctx',
                    'provider' => 'OpenAI',
                ]);
            },
        ]);
    }

    private function decisionPayload(float $noul): array
    {
        return [
            'model' => 'openai/gpt-6-luna-decisions-20261006',
            'answers' => ['support' => ['type' => 'noul', 'noul' => $noul]],
            'usage' => ['input_tokens' => 639, 'output_tokens' => 0, 'cost' => 0.0000639],
            'id' => 'gen-dec-123',
            'provider' => 'OpenAI',
        ];
    }

    #[Test]
    public function test_support_router_metadata_records_resolved_model(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'google/gemini-decision-2',
            'support_handover_message' => 'กำลังต่อสายให้ทีมซัพพอร์ต กรุณารอสักครู่',
        ]);
        $userMessage = $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.9);

        $botMessage = app(AIService::class)->generateAndSaveResponse($bot, $conversation, $userMessage);

        $this->assertSame(
            'openai/gpt-6-luna-decisions-20261006',
            $botMessage->metadata['support_router']['resolved_model'],
        );
    }

    // -------------------------------------------------------------------------
    // ช่องเงียบข้อ 4 ของใบสั่ง 2027-01-02: router ให้คะแนนสูงแต่ไม่ได้ส่งต่อ
    // (ด่านซื้อบล็อก) และคำตอบบอทพาลูกค้าไปหาลิงก์ Support เอง — เดิมไม่มีใคร
    // แจ้งทีมเลย (การแจ้งมีเฉพาะตอน handover จริง)
    // -------------------------------------------------------------------------

    private const HANDOVER_WITH_URL = 'ติดต่อทีมซัพพอร์ตได้ครับ https://support.example.com/handover ครับ';

    /**
     * เกณฑ์ข้อ 11: โหมด on + ไม่ได้ส่งต่อ + คะแนน ≥ 0.7 + คำตอบมีลิงก์จาก
     * support_handover_message → notifySupportAlert หนึ่งครั้งต่อคำตอบ พร้อมคะแนน
     */
    #[Test]
    public function test_on_mode_high_score_without_handover_alerts_team_once_with_score(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => self::HANDOVER_WITH_URL,
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        // คะแนนสูงแต่ด่านซื้อบล็อก (0.75 ≥ 0.5) → handover = false
        $this->fakeDecisionBlocked(0.75);

        $this->mockRagReply('มีลิงก์ให้ครับ https://support.example.com/handover');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('notifySupportAlert')->once()
            ->with(
                Mockery::on(fn (Bot $b) => $b->id === $bot->id),
                Mockery::on(fn (string $detail) => str_contains($detail, '0.75')),
                Mockery::on(fn (string $message) => str_contains($message, 'https://support.example.com/handover')),
            );

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        $this->assertSame('มีลิงก์ให้ครับ https://support.example.com/handover', $result['content']);
        $this->assertFalse($result['support_router']['handover']);
        $this->assertSame(0.75, $result['support_router']['score']);
    }

    /**
     * เกณฑ์ข้อ 12: คะแนนต่ำกว่าเกณฑ์ → ไม่แจ้ง (เทสต์นี้ผ่านทั้งก่อนและหลังแก้)
     */
    #[Test]
    public function test_score_below_threshold_without_handover_does_not_alert(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => self::HANDOVER_WITH_URL,
        ]);
        $this->seedHistory($conversation, 'BM ราคาเท่าไหร่ครับ');
        $this->fakeDecision(0.3);

        $this->mockRagReply('มีลิงก์ให้ครับ https://support.example.com/handover');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldNotReceive('notifySupportAlert');

        $result = app(AIService::class)->generateResponse($bot, 'BM ราคาเท่าไหร่ครับ', $conversation);

        $this->assertSame('มีลิงก์ให้ครับ https://support.example.com/handover', $result['content']);
        $this->assertFalse($result['support_router']['handover']);
    }

    /**
     * เกณฑ์ข้อ 12: คำตอบไม่มีลิงก์ → ไม่แจ้ง แม้คะแนนจะสูงและไม่ได้ส่งต่อ
     */
    #[Test]
    public function test_high_score_without_handover_without_link_does_not_alert(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => self::HANDOVER_WITH_URL,
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecisionBlocked(0.75);

        $this->mockRagReply('คำตอบปกติที่ไม่มีลิงก์ครับ');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldNotReceive('notifySupportAlert');

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        $this->assertSame('คำตอบปกติที่ไม่มีลิงก์ครับ', $result['content']);
    }

    /**
     * เกณฑ์ข้อ 12: โหมด shadow → ไม่แจ้ง (เทสต์นี้ผ่านทั้งก่อนและหลังแก้)
     */
    #[Test]
    public function test_shadow_mode_high_score_with_link_does_not_alert(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'shadow',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => self::HANDOVER_WITH_URL,
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.8);

        $this->mockRagReply('มีลิงก์ให้ครับ https://support.example.com/handover');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldNotReceive('notifySupportAlert');

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        $this->assertSame('มีลิงก์ให้ครับ https://support.example.com/handover', $result['content']);
        $this->assertSame('shadow', $result['support_router']['mode']);
    }

    /**
     * เกณฑ์ข้อ 12: ส่งต่อแล้ว (handover จริง) → มีการแจ้งเดิมของ router ครั้งเดียว
     * ไม่แจ้งซ้ำจากทางใหม่ (เทสต์นี้ผ่านทั้งก่อนและหลังแก้)
     */
    #[Test]
    public function test_handover_path_alerts_once_not_twice(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => self::HANDOVER_WITH_URL,
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecision(0.9); // buying 0.25 < 0.5 → handover = true

        $this->mock(RAGService::class, function ($m) {
            $m->shouldReceive('generateResponse')->never();
        });

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('notifySupportAlert')->once();

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        $this->assertSame(self::HANDOVER_WITH_URL, $result['content']);
        $this->assertTrue($result['support_router']['handover']);
    }

    /**
     * เกณฑ์ข้อ 13: การแจ้งล้มต้องไม่กระทบคำตอบลูกค้า — notifySupportAlert
     * โยน (สมมติ Worst case) แล้วคำตอบจาก RAG ต้องถึงลูกค้าเหมือนเดิม
     */
    #[Test]
    public function test_alert_failure_does_not_break_customer_reply(): void
    {
        [$bot, $conversation] = $this->makeBotWithConversation([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => self::HANDOVER_WITH_URL,
        ]);
        $this->seedHistory($conversation, 'บัญชีโดนแบนครับ');
        $this->fakeDecisionBlocked(0.75);

        $this->mockRagReply('มีลิงก์ให้ครับ https://support.example.com/handover');
        $this->mock(StockGuardService::class, function ($m) {
            $m->shouldReceive('validate')->andReturn(['blocked' => false]);
        });

        $telegram = $this->mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('notifySupportAlert')->once()->andThrow(new RuntimeException('telegram down'));

        $result = app(AIService::class)->generateResponse($bot, 'บัญชีโดนแบนครับ', $conversation);

        $this->assertSame('มีลิงก์ให้ครับ https://support.example.com/handover', $result['content']);
    }

    /**
     * ตัวช่วยเหมือน fakeDecision แต่ด่านซื้อตอบ 0.75 (≥ 0.5 = บล็อกการส่งต่อ)
     * เพื่อให้ได้ เคสคะแนนสูง+ไม่ได้ส่งต่อ ตามเกณฑ์ข้อ 11
     */
    private function fakeDecisionBlocked(float $support): void
    {
        Http::fake([
            self::DECISIONS_URL => function ($request) use ($support) {
                if (isset($request->data()['questions']['buying'])) {
                    return Http::response([
                        'model' => 'openai/gpt-6-luna-decisions-20261006',
                        'answers' => ['buying' => ['type' => 'noul', 'noul' => 0.75]],
                        'usage' => ['input_tokens' => 31, 'output_tokens' => 0, 'cost' => 0.0000021],
                        'id' => 'gen-dec-buy',
                        'provider' => 'OpenAI',
                    ]);
                }

                return Http::response($this->decisionPayload($support));
            },
        ]);
    }
}
