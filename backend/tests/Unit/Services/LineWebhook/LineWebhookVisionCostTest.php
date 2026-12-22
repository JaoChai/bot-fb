<?php

namespace Tests\Unit\Services\LineWebhook;

use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AIService;
use App\Services\Chat\ConversationContextService;
use App\Services\LINEService;
use App\Services\LineWebhook\LineWebhookResponseService;
use App\Services\LineWebhook\ResponseEnvelope;
use App\Services\LineWebhook\WebhookContext;
use App\Services\ModelCapabilityService;
use App\Services\OpenRouterService;
use App\Services\Payment\SlipVerificationService;
use App\Services\StickerReplyService;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * The vision image path is one of the three places that priced every answer
 * with estimateCost(). It must price with the REAL usage.cost through the
 * shared resolveCost() and record metadata.cost_source ("openrouter" /
 * "estimate") on the saved message.
 */
class LineWebhookVisionCostTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Run the image branch with a real OpenRouterService behind Http::fake and
     * capture the data the service hands to messages()->create().
     *
     * @return array{captured: array<string, mixed>, botMessage: Message, envelope: ResponseEnvelope}
     */
    private function runImageBranch(array $usage): array
    {
        config(['services.openrouter.api_key' => 'test-key']);
        Http::fake([
            // capability lookups resolve against (empty) API data + config fallback
            'openrouter.ai/api/v1/models' => Http::response(['data' => []]),
            'openrouter.ai/api/v1/chat/completions' => Http::response([
                'id' => 'gen-vision-1',
                'model' => 'openai/gpt-4o',
                'choices' => [
                    ['message' => ['content' => 'รูปนี้เป็นสลิปโอนเงินครับ'], 'finish_reason' => 'stop'],
                ],
                'usage' => $usage,
            ]),
        ]);

        $bot = Bot::factory()->create([
            'status' => 'active',
            'primary_chat_model' => 'openai/gpt-4o',
            'fallback_chat_model' => null,
            'llm_temperature' => 0.7,
            'llm_max_tokens' => 1024,
        ]);

        $botMessage = Message::factory()->make([
            'id' => 9001,
            'conversation_id' => 9999,
            'sender' => 'bot',
            'content' => 'รูปนี้เป็นสลิปโอนเงินครับ',
            'type' => 'text',
        ]);

        $captured = [];
        $hasMany = Mockery::mock(HasMany::class);
        $hasMany->shouldReceive('create')->once()->andReturnUsing(function (array $data) use (&$captured, $botMessage) {
            $captured = $data;

            return $botMessage;
        });
        $hasMany->shouldReceive('whereIn')->andReturnSelf();
        $hasMany->shouldReceive('where')->andReturnSelf();
        $hasMany->shouldReceive('latest')->andReturnSelf();
        $hasMany->shouldReceive('take')->andReturnSelf();
        $hasMany->shouldReceive('get')->andReturn(collect([]));

        $conversation = Mockery::mock(Conversation::class)->makePartial();
        $conversation->id = 9999;
        $conversation->bot_id = $bot->id;
        $conversation->external_customer_id = 'U_test';
        $conversation->channel_type = 'line';
        $conversation->status = 'active';
        $conversation->is_handover = false;
        $conversation->context_cleared_at = null;
        $conversation->shouldReceive('messages')->andReturn($hasMany);

        $userMessage = Message::factory()->make([
            'id' => 9002,
            'conversation_id' => 9999,
            'sender' => 'user',
            'content' => '[รูปภาพ]',
            'type' => 'image',
        ]);
        $userMessage->media_url = 'https://example.com/image.jpg';

        $modelCapability = Mockery::mock(ModelCapabilityService::class);
        $modelCapability->shouldReceive('supportsVision')->andReturn(true);

        $contextService = Mockery::mock(ConversationContextService::class);
        $contextService->shouldReceive('autoClearIfIdle')->andReturn(true);

        $line = Mockery::mock(LINEService::class);
        $line->shouldReceive('showLoadingIndicator')->andReturn(true);

        $svc = new LineWebhookResponseService(
            Mockery::mock(AIService::class),
            app(OpenRouterService::class),
            Mockery::mock(StickerReplyService::class),
            $contextService,
            $modelCapability,
            $line,
            Mockery::mock(SlipVerificationService::class),
        );

        $event = [
            'type' => 'message',
            'replyToken' => 'rt_test',
            'source' => ['userId' => 'U_test'],
            'message' => ['type' => 'image', 'id' => 'img_001'],
            'webhookEventId' => 'evt_003',
            'timestamp' => 1700000000000,
            'deliveryContext' => ['isRedelivery' => false],
        ];

        $ctx = new WebhookContext($bot, $event);
        $ctx->conversation = $conversation;
        $ctx->userMessage = $userMessage;
        $ctx->metadata['should_generate_response'] = true;

        $svc->generate($ctx);

        return ['captured' => $captured, 'botMessage' => $botMessage, 'envelope' => $ctx->response];
    }

    public function test_vision_reply_records_real_openrouter_cost_and_source(): void
    {
        $run = $this->runImageBranch([
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'total_tokens' => 150,
            'cost' => 0.0123,
        ]);

        $this->assertInstanceOf(ResponseEnvelope::class, $run['envelope']);
        $this->assertEqualsWithDelta(0.0123, $run['captured']['cost'], 1e-12);
        $this->assertSame('openrouter', $run['captured']['metadata']['cost_source']);
        // the vision metadata the path already saved stays untouched
        $this->assertTrue($run['captured']['metadata']['vision_analysis']);
    }

    public function test_vision_reply_without_cost_falls_back_to_estimate_and_marks_source(): void
    {
        $run = $this->runImageBranch([
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'total_tokens' => 150,
        ]);

        // estimateCost() for openai/gpt-4o: (100/1M)*2.5 + (50/1M)*10 = 0.00075
        $this->assertEqualsWithDelta(0.00075, $run['captured']['cost'], 1e-12);
        $this->assertSame('estimate', $run['captured']['metadata']['cost_source']);
    }
}
