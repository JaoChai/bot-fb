<?php

namespace Tests\Unit\Jobs;

use App\Jobs\ProcessAggregatedMessages;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AIService;
use App\Services\Chat\AggregatedMessageDeliveryService;
use App\Services\MessageAggregationService;
use App\Services\Payment\TelegramAlertBotService;
use App\Services\RAGService;
use App\Services\StockGuardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class ProcessAggregatedMessagesSupportRouterTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function context(): array
    {
        config(['cache.default' => 'array']);
        Cache::flush();

        $bot = Bot::factory()->active()->line()->create([
            'total_messages' => 0,
        ]);
        $conversation = Conversation::factory()->line()->create([
            'bot_id' => $bot->id,
            'external_customer_id' => 'U_test',
            'message_count' => 1,
            'unread_count' => 0,
            'is_handover' => false,
        ]);
        $userMessage = Message::factory()->fromUser()->create([
            'conversation_id' => $conversation->id,
            'content' => 'hello',
        ]);
        $aggregation = app(MessageAggregationService::class);
        $group = $aggregation->startOrContinueAggregation($conversation, $userMessage, 0);
        $this->assertNotNull($group);

        return [$bot, $conversation, $aggregation, $group['group_id']];
    }

    public function test_job_persists_support_router_decision_into_bot_message_metadata(): void
    {
        [$bot, $conversation, $aggregation, $groupId] = $this->context();

        $decision = [
            'score' => 0.93,
            'buying_score' => 0.1,
            'buying_blocked' => false,
            'handover' => false,
            'mode' => 'shadow',
            'model' => 'openai/gpt-6-luna-decisions',
            'latency_ms' => 421,
            'cost' => 0.0000639,
        ];
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('generateResponse')->once()->andReturn([
            'content' => 'Bot reply',
            'model' => 'test/model',
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            'cost' => 0.001,
            'rag_metadata' => [],
            'order_payload' => null,
            'support_router' => $decision,
        ]);

        $delivery = Mockery::mock(AggregatedMessageDeliveryService::class);
        $delivery->shouldReceive('deliver')->once();

        (new ProcessAggregatedMessages($bot, $conversation, $groupId, 'U_test'))
            ->handle($aggregation, $ai, $delivery);

        $botMessage = Message::where('conversation_id', $conversation->id)
            ->where('sender', 'bot')
            ->sole();

        $this->assertIsArray($botMessage->metadata);
        $this->assertArrayHasKey('support_router', $botMessage->metadata);
        $this->assertSame($decision, $botMessage->metadata['support_router']);
        // the new buy-gate keys survive the save path untouched
        $this->assertSame(0.1, $botMessage->metadata['support_router']['buying_score']);
        $this->assertFalse($botMessage->metadata['support_router']['buying_blocked']);
    }

    public function test_job_without_support_router_key_stores_null_metadata_not_null_entry(): void
    {
        [$bot, $conversation, $aggregation, $groupId] = $this->context();

        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('generateResponse')->once()->andReturn([
            'content' => 'Bot reply',
            'model' => 'test/model',
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            'cost' => 0.001,
            'rag_metadata' => [],
            'order_payload' => null,
        ]);

        $delivery = Mockery::mock(AggregatedMessageDeliveryService::class);
        $delivery->shouldReceive('deliver')->once();

        (new ProcessAggregatedMessages($bot, $conversation, $groupId, 'U_test'))
            ->handle($aggregation, $ai, $delivery);

        $botMessage = Message::where('conversation_id', $conversation->id)
            ->where('sender', 'bot')
            ->sole();

        // array_filter drops the null entry entirely instead of persisting
        // ['support_router' => null] noise for every router-off message.
        $this->assertTrue(
            $botMessage->metadata === null || ! array_key_exists('support_router', $botMessage->metadata ?? [])
        );
    }

    /**
     * ช่องเงียบข้อ 4 ของใบสั่ง 2027-01-02 (ทางรวมข้อความ): เกณฑ์ข้อ 11-13 เดียว
     * กับทางตอบปกติ แต่ผ่าน ProcessAggregatedMessages — job เรียก
     * generateResponse() ครั้งเดียว ( ProcessAggregatedMessages:517 ) การแจ้ง
     * จึงเกิดครั้งเดียวโดยไม่ซ้ำกับทางปกติ (เทสต์นี้ใช้ AIService จริง ไม่ใช่ Mockery
     * mock เพราะจุดแจ้งอยู่ในตัวบริการเอง)
     */
    public function test_job_path_alerts_team_once_for_high_score_link_without_handover(): void
    {
        [$bot, $conversation, $aggregation, $groupId] = $this->context();

        $bot->update([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
            'support_handover_message' => 'ติดต่อทีมซัพพอร์ตได้ครับ https://support.example.com/handover ครับ',
        ]);

        config([
            'services.openrouter.api_key' => 'test-key',
            'services.openrouter.decisions_url' => 'https://openrouter.ai/api/alpha/decisions',
            'services.openrouter.support_router_threshold' => 0.7,
            'delivery.order_payload_enabled' => false,
        ]);

        Http::fake([
            'https://openrouter.ai/api/alpha/decisions' => function ($request) {
                if (isset($request->data()['questions']['buying'])) {
                    return Http::response([
                        'model' => 'openai/gpt-6-luna-decisions-20261006',
                        'answers' => ['buying' => ['type' => 'noul', 'noul' => 0.75]],
                        'usage' => ['input_tokens' => 31, 'output_tokens' => 0, 'cost' => 0.0000021],
                        'id' => 'gen-dec-buy',
                        'provider' => 'OpenAI',
                    ]);
                }

                return Http::response([
                    'model' => 'openai/gpt-6-luna-decisions-20261006',
                    'answers' => ['support' => ['type' => 'noul', 'noul' => 0.75]],
                    'usage' => ['input_tokens' => 639, 'output_tokens' => 0, 'cost' => 0.0000639],
                    'id' => 'gen-dec-123',
                    'provider' => 'OpenAI',
                ]);
            },
        ]);

        $this->mock(RAGService::class, function ($m) {
            $m->shouldReceive('generateResponse')->once()->andReturn([
                'content' => 'มีลิงก์ให้ครับ https://support.example.com/handover',
                'model' => 'test',
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
            ]);
        });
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

        $delivery = Mockery::mock(AggregatedMessageDeliveryService::class);
        $delivery->shouldReceive('deliver')->once();

        (new ProcessAggregatedMessages($bot, $conversation, $groupId, 'U_test'))
            ->handle($aggregation, app(AIService::class), $delivery);
    }
}
