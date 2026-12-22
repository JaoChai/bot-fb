<?php

namespace Tests\Unit\Services\Webhook\LINE;

use App\Models\Bot;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Message;
use App\Models\User;
use App\Services\LINEService;
use App\Services\OpenRouterService;
use App\Services\Webhook\Channels\LINE\VisionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * VisionHandler (legacy image path) priced every answer with estimateCost().
 * It must price with the REAL usage.cost through the shared resolveCost() and
 * record metadata.cost_source on the saved message.
 */
class VisionHandlerCostTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Bot + one-message conversation, as buildScenario() in VisionHandlerTest.
     */
    private function makeScenario(): array
    {
        $user = User::factory()->create();
        $bot = Bot::factory()->create([
            'status' => 'active',
            'name' => 'PinBot',
            'primary_chat_model' => 'openai/gpt-4o',
            'fallback_chat_model' => null,
            'system_prompt' => 'You are a helpful assistant for the pin bot.',
            'llm_temperature' => 0.7,
            'llm_max_tokens' => 1024,
        ]);

        $profile = CustomerProfile::factory()->create([
            'external_id' => 'U_img_user',
            'channel_type' => 'line',
        ]);
        $conversation = Conversation::factory()->create([
            'bot_id' => $bot->id,
            'customer_profile_id' => $profile->id,
            'external_customer_id' => 'U_img_user',
            'channel_type' => 'line',
            'status' => 'active',
            'is_handover' => false,
            'last_message_at' => now(),
        ]);

        Message::factory()->create([
            'conversation_id' => $conversation->id,
            'sender' => 'bot',
            'type' => 'text',
            'content' => 'สนใจสินค้าตัวไหนครับ',
        ]);

        $userMessage = Message::factory()->create([
            'conversation_id' => $conversation->id,
            'sender' => 'user',
            'type' => 'image',
            'content' => '[รูปภาพ]',
            'media_url' => 'https://storage.example.com/images/img_msg_001.jpg',
        ]);

        return [$bot, $conversation, $userMessage];
    }

    /**
     * @param  array<string, mixed>  $usage  the usage object the fake OpenRouter response returns
     */
    private function runAnalyze(array $usage): Message
    {
        config(['services.openrouter.api_key' => 'test-key']);
        Http::fake([
            'openrouter.ai/api/v1/models' => Http::response(['data' => []]),
            'openrouter.ai/api/v1/chat/completions' => Http::response([
                'id' => 'gen-vision-1',
                'model' => 'openai/gpt-4o',
                'choices' => [
                    ['message' => ['content' => 'รูปนี้เป็นสลิปโอนเงินครับ'], 'finish_reason' => 'stop'],
                ],
                'usage' => $usage,
            ]),
            'api.line.me/*' => Http::response(['ok' => true]),
        ]);

        [$bot, $conversation, $userMessage] = $this->makeScenario();

        $bot->forceFill([
            'channel_access_token' => 'test_access_token',
            'channel_secret' => 'test_secret',
        ])->save();

        $this->app->bind(Bot::class, fn () => $bot);
        $openRouter = app(OpenRouterService::class);
        $this->app->bind(OpenRouterService::class, fn () => $openRouter);
        $handler = $this->app->make(VisionHandler::class);

        $event = include base_path('tests/fixtures/line-image-event.php');

        $handler->analyze(
            lineService: app(LINEService::class),
            conversation: $conversation,
            userMessage: $userMessage,
            imageUrl: 'https://storage.example.com/images/img_msg_001.jpg',
            userId: 'U_img_user',
            replyToken: $event['replyToken'],
        );

        return Message::where('conversation_id', $conversation->id)
            ->where('sender', 'bot')
            ->latest('id')
            ->firstOrFail();
    }

    public function test_vision_reply_records_real_openrouter_cost_and_source(): void
    {
        $botMessage = $this->runAnalyze([
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'total_tokens' => 150,
            'cost' => 0.0123,
        ]);

        $this->assertSame('รูปนี้เป็นสลิปโอนเงินครับ', $botMessage->content);
        $this->assertEqualsWithDelta(0.0123, (float) $botMessage->cost, 1e-12);
        $this->assertSame('openrouter', $botMessage->metadata['cost_source']);
    }

    public function test_vision_reply_without_cost_falls_back_to_estimate_and_marks_source(): void
    {
        $botMessage = $this->runAnalyze([
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'total_tokens' => 150,
        ]);

        // estimateCost() for openai/gpt-4o: (100/1M)*2.5 + (50/1M)*10 = 0.00075
        $this->assertEqualsWithDelta(0.00075, (float) $botMessage->cost, 1e-12);
        $this->assertSame('estimate', $botMessage->metadata['cost_source']);
    }
}
