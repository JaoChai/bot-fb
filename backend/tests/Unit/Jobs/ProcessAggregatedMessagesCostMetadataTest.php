<?php

namespace Tests\Unit\Jobs;

use App\Jobs\ProcessAggregatedMessages;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AIService;
use App\Services\Chat\AggregatedMessageDeliveryService;
use App\Services\MessageAggregationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * The aggregated-messages job is one of the two reply-save paths. It must
 * persist the AIService-resolved cost source, a real intent call's usage, and
 * the VIP-retry first-pass usage into message metadata — without adding null
 * noise for replies that have none of them.
 */
class ProcessAggregatedMessagesCostMetadataTest extends TestCase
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

        $bot = Bot::factory()->active()->line()->create(['total_messages' => 0]);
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

    public function test_job_persists_cost_source_intent_usage_and_vip_retry_usage(): void
    {
        [$bot, $conversation, $aggregation, $groupId] = $this->context();

        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('generateResponse')->once()->andReturn([
            'content' => 'คำตอบจากบอท',
            'model' => 'test/model',
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500, 'total_tokens' => 1500, 'cost' => 0.0123],
            'cost' => 0.0123,
            'cost_source' => 'openrouter',
            'intent_usage' => [
                'model' => 'google/gemini-decision-2',
                'prompt_tokens' => 300,
                'completion_tokens' => 20,
                'cost' => 0.00045,
            ],
            'vip_retry_usage' => [
                'model' => 'test/model',
                'prompt_tokens' => 800,
                'completion_tokens' => 400,
                'cost' => 0.0007,
            ],
            'vip_retry_intent_usage' => [
                'model' => 'gemini-round-1',
                'prompt_tokens' => 100,
                'completion_tokens' => 10,
                'cost' => 0.0001,
            ],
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

        $this->assertEqualsWithDelta(0.0123, (float) $botMessage->cost, 1e-12);
        $this->assertSame('openrouter', $botMessage->metadata['cost_source']);
        $this->assertSame([
            'model' => 'google/gemini-decision-2',
            'prompt_tokens' => 300,
            'completion_tokens' => 20,
            'cost' => 0.00045,
        ], $botMessage->metadata['intent_usage']);
        $this->assertSame([
            'model' => 'test/model',
            'prompt_tokens' => 800,
            'completion_tokens' => 400,
            'cost' => 0.0007,
        ], $botMessage->metadata['vip_retry_usage']);
        $this->assertSame([
            'model' => 'gemini-round-1',
            'prompt_tokens' => 100,
            'completion_tokens' => 10,
            'cost' => 0.0001,
        ], $botMessage->metadata['vip_retry_intent_usage']);
    }

    public function test_job_without_cost_metadata_keys_omits_them_entirely(): void
    {
        [$bot, $conversation, $aggregation, $groupId] = $this->context();

        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('generateResponse')->once()->andReturn([
            'content' => 'คำตอบจากบอท',
            'model' => 'test/model',
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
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

        $this->assertArrayNotHasKey('cost_source', $botMessage->metadata ?? []);
        $this->assertArrayNotHasKey('intent_usage', $botMessage->metadata ?? []);
        $this->assertArrayNotHasKey('vip_retry_usage', $botMessage->metadata ?? []);
        $this->assertArrayNotHasKey('vip_retry_intent_usage', $botMessage->metadata ?? []);
    }
}
