<?php

namespace Tests\Unit\Services\Webhook\LINE;

use App\Models\Bot;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Message;
use App\Models\User;
use App\Services\LINEService;
use App\Services\Webhook\Channels\LINE\VisionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * VisionHandler bubble delivery must be reply-first (2026-12-30 incident):
 * with a reply token the whole batch (≤5 bubbles) goes out in ONE reply
 * request — no per-bubble push. On the old code bubble 2+ was pushed
 * individually and died with 429 once the monthly push quota ran out.
 */
class VisionHandlerBubblesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_vision_bubbles_with_token_send_single_reply_and_no_push(): void
    {
        config(['services.openrouter.api_key' => 'test-key']);
        Http::fake([
            'openrouter.ai/api/v1/models' => Http::response(['data' => []]),
            'openrouter.ai/api/v1/chat/completions' => Http::response([
                'id' => 'gen-vision-bubbles-1',
                'model' => 'openai/gpt-4o',
                'choices' => [
                    ['message' => ['content' => 'Bubble one|||Bubble two'], 'finish_reason' => 'stop'],
                ],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            ]),
            'api.line.me/*' => Http::response(['ok' => true]),
        ]);

        $user = User::factory()->create();
        $bot = Bot::factory()->create([
            'status' => 'active',
            'name' => 'VisionBot',
            'primary_chat_model' => 'openai/gpt-4o',
            'fallback_chat_model' => null,
            'llm_temperature' => 0.7,
            'llm_max_tokens' => 1024,
        ]);
        $bot->forceFill([
            'channel_access_token' => 'test_access_token',
            'channel_secret' => 'test_secret',
        ])->save();
        $bot->setRelation('settings', new BotSetting([
            'multiple_bubbles_enabled' => true,
            'multiple_bubbles_min' => 1,
            'multiple_bubbles_max' => 5,
            'multiple_bubbles_delimiter' => '|||',
            'wait_multiple_bubbles_enabled' => false,
        ]));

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

        $userMessage = Message::factory()->create([
            'conversation_id' => $conversation->id,
            'sender' => 'user',
            'type' => 'image',
            'content' => '[รูปภาพ]',
            'media_url' => 'https://storage.example.com/images/img_msg_001.jpg',
        ]);

        $this->app->bind(Bot::class, fn () => $bot);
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

        // ONE reply request carrying BOTH bubbles — and no push at all.
        Http::assertSent(fn ($request) => str_contains($request->url(), '/message/reply')
            && count($request['messages']) === 2);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/message/push'));
    }
}
