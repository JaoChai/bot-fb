<?php

namespace Tests\Unit\Services\Chat;

use App\Exceptions\LINEException;
use App\Models\Bot;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\Message;
use App\Models\User;
use App\Services\Chat\AggregatedMessageDeliveryService;
use App\Services\Chat\ConversationContextService;
use App\Services\FlowPluginService;
use App\Services\LeadRecoveryService;
use App\Services\LINEService;
use App\Services\LineWebhook\LineWebhookGatingService;
use App\Services\LineWebhook\LineWebhookOutputService;
use App\Services\LineWebhook\ResponseEnvelope;
use App\Services\LineWebhook\WebhookContext;
use App\Services\ModelCapabilityService;
use App\Services\OpenRouterService;
use App\Services\RateLimitService;
use App\Services\Webhook\Channels\LINE\VisionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * fix2 (2026-12-30): the owner alert must be a REAL LineReplyAlertService
 * when the four customer-reply services are built through the Laravel
 * container — not the null default of a nullable constructor parameter.
 *
 * Container::resolveClass() returns a parameter's default when the parameter
 * has one and the type is unbound, so `?LineReplyAlertService $alerts = null`
 * resolved to null in production and every `?->` alert call was silently
 * skipped — the exact "customer got nothing and nobody knew" class of the
 * 2026-12-30 incident.
 *
 * Each test builds the service through the container WITHOUT mocking the
 * alert, fakes a LINE failure (HTTP 429 "You have reached your monthly
 * limit."), and asserts one Telegram alert naming the customer. On the old
 * head (422d1a99) the alert is null, so no Telegram request is made and
 * these tests fail.
 */
class LineReplyAlertContainerWiringTest extends TestCase
{
    use RefreshDatabase;

    private const LINE_USER = 'U_secret_line_user';

    private const CUSTOMER_NAME = 'คุณสมชาย';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------------

    /**
     * A bot with an enabled telegram plugin (the owner-alert channel) and a
     * conversation whose customer profile carries a display name. The LINE
     * channel token is set so LINEService can build a client.
     *
     * @return array{0: Bot, 1: Conversation}
     */
    private function makeBotWithAlertTarget(): array
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->active()->line()->create([
            'user_id' => $user->id,
            'name' => 'AlertBot',
        ]);
        $bot->forceFill([
            'channel_access_token' => 'line-access-token',
            'channel_secret' => 'line-channel-secret',
        ])->save();

        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งเตือน',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'tg-token', 'chat_id' => '-100999'],
        ]);

        $profile = CustomerProfile::factory()->create([
            'channel_type' => 'line',
            'external_id' => self::LINE_USER,
            'display_name' => self::CUSTOMER_NAME,
        ]);
        $conversation = Conversation::factory()->line()->create([
            'bot_id' => $bot->id,
            'customer_profile_id' => $profile->id,
            'external_customer_id' => self::LINE_USER,
            'channel_type' => 'line',
            'status' => 'active',
            'is_handover' => false,
            'last_message_at' => now(),
        ]);

        return [$bot, $conversation];
    }

    /**
     * LINE answers every send with the monthly-quota 429; Telegram accepts.
     */
    private function fakeLineQuotaFull(): void
    {
        Http::fake([
            'api.line.me/v2/bot/message/push' => Http::response(['message' => 'You have reached your monthly limit.'], 429),
            'api.line.me/v2/bot/message/reply' => Http::response(['message' => 'You have reached your monthly limit.'], 429),
            'api.line.me/v2/bot/chat/loading/start' => Http::response(['ok' => true]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);
    }

    /**
     * A Telegram alert naming the customer was sent — EXACTLY ONE (QA fix3:
     * Http::assertSent alone misses duplicates, so count the recorded
     * Telegram requests). The alert must not carry the LINE user id and must
     * not carry raw LINE / exception text (fix3 criterion 4): on the old head
     * the reason is the raw LINE message, so the "no raw text" assertion fails.
     */
    private function assertTelegramAlertNamingCustomer(): void
    {
        $alerts = Http::recorded(fn ($request) => str_contains($request->url(), 'api.telegram.org'));

        $this->assertCount(1, $alerts, 'Exactly one Telegram alert per failure event.');

        foreach ($alerts as [$request, $response]) {
            $text = json_decode((string) $request->body(), true)['text'] ?? '';

            $this->assertStringContainsString(self::CUSTOMER_NAME, $text);
            $this->assertStringNotContainsString(self::LINE_USER, $text);
            $this->assertStringNotContainsString(
                'You have reached your monthly limit',
                $text,
                'The alert must use a controlled reason, not the raw LINE message.'
            );
        }
    }

    // -------------------------------------------------------------------------
    // 1) AggregatedMessageDeliveryService — single message, no token → push 429
    //    (criterion 3, single-message case)
    // -------------------------------------------------------------------------

    public function test_aggregated_single_message_push_429_alerts_owner_via_container(): void
    {
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $this->fakeLineQuotaFull();

        $botMessage = Message::factory()->make([
            'sender' => 'bot',
            'type' => 'text',
            'content' => 'Hello!',
        ]);

        $service = $this->app->make(AggregatedMessageDeliveryService::class);

        try {
            $service->deliver($bot, $conversation, $botMessage, self::LINE_USER, null);
            $this->fail('deliver() must rethrow the LINE failure after alerting');
        } catch (LINEException $e) {
            $this->assertSame(429, $e->getCode());
        }

        $this->assertTelegramAlertNamingCustomer();
    }

    // -------------------------------------------------------------------------
    // 2) AggregatedMessageDeliveryService — multiple bubbles, no token → 429
    //    (criterion 3, multi-bubble case)
    // -------------------------------------------------------------------------

    public function test_aggregated_multi_bubble_push_429_alerts_owner_via_container(): void
    {
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $bot->setRelation('settings', new BotSetting([
            'multiple_bubbles_enabled' => true,
            'multiple_bubbles_min' => 1,
            'multiple_bubbles_max' => 5,
            'multiple_bubbles_delimiter' => '|||',
            'wait_multiple_bubbles_enabled' => false,
        ]));
        $this->fakeLineQuotaFull();

        $botMessage = Message::factory()->make([
            'sender' => 'bot',
            'type' => 'text',
            'content' => 'Bubble one|||Bubble two',
        ]);

        $service = $this->app->make(AggregatedMessageDeliveryService::class);

        // MultipleBubblesService swallows the 429 and reports failure by
        // return value only — no exception reaches deliver().
        $service->deliver($bot, $conversation, $botMessage, self::LINE_USER, null);

        $this->assertTelegramAlertNamingCustomer();
    }

    // -------------------------------------------------------------------------
    // 3) LineWebhookGatingService — rate-limit notice reply 429
    // -------------------------------------------------------------------------

    public function test_gating_service_reply_failure_alerts_owner_via_container(): void
    {
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $this->fakeLineQuotaFull();

        $rateLimit = Mockery::mock(RateLimitService::class);
        $rateLimit->shouldReceive('checkRateLimit')->once()->andReturn(['allowed' => false, 'status' => 'per_minute']);
        $rateLimit->shouldReceive('getRateLimitMessage')->once()->andReturn('slow down');
        $this->app->instance(RateLimitService::class, $rateLimit);

        $service = $this->app->make(LineWebhookGatingService::class);

        $ctx = new WebhookContext($bot, [
            'replyToken' => 'rt_test',
            'source' => ['userId' => self::LINE_USER],
            'message' => ['type' => 'text', 'text' => 'hi'],
        ]);
        $ctx->conversation = $conversation;

        $service->check($ctx);

        $this->assertTelegramAlertNamingCustomer();
    }

    // -------------------------------------------------------------------------
    // 4) LineWebhookOutputService — text reply 429
    // -------------------------------------------------------------------------

    public function test_output_service_reply_failure_alerts_owner_via_container(): void
    {
        Event::fake();
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $this->fakeLineQuotaFull();

        $leadRecovery = Mockery::mock(LeadRecoveryService::class);
        $leadRecovery->shouldReceive('markCustomerResponded')->andReturnNull();
        $this->app->instance(LeadRecoveryService::class, $leadRecovery);

        $flowPlugin = Mockery::mock(FlowPluginService::class);
        $flowPlugin->shouldReceive('executePlugins')->andReturnNull();
        $this->app->instance(FlowPluginService::class, $flowPlugin);

        $service = $this->app->make(LineWebhookOutputService::class);

        $botMessage = Message::factory()->make([
            'sender' => 'bot',
            'type' => 'text',
            'content' => 'Hello!',
        ]);
        $userMessage = Message::factory()->make([
            'sender' => 'user',
            'type' => 'text',
            'content' => 'hi',
        ]);

        $ctx = new WebhookContext($bot, [
            'replyToken' => 'rt_test',
            'source' => ['userId' => self::LINE_USER],
            'message' => ['type' => 'text', 'text' => 'hello'],
        ]);
        $ctx->conversation = $conversation;
        $ctx->userMessage = $userMessage;
        $ctx->response = ResponseEnvelope::text('Hello!');
        $ctx->metadata['bot_message'] = $botMessage;
        $ctx->metadata['is_new_conversation'] = false;

        try {
            $service->dispatch($ctx);
            $this->fail('dispatch() must rethrow the LINE failure after alerting');
        } catch (LINEException $e) {
            $this->assertSame(429, $e->getCode());
        }

        $this->assertTelegramAlertNamingCustomer();
    }

    // -------------------------------------------------------------------------
    // 5) VisionHandler — reply 429
    // -------------------------------------------------------------------------

    public function test_vision_handler_reply_failure_alerts_owner_via_container(): void
    {
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $bot->update([
            'status' => 'active',
            'primary_chat_model' => 'openai/gpt-4o',
            'fallback_chat_model' => null,
        ]);
        $this->fakeLineQuotaFull();

        $openRouter = Mockery::mock(OpenRouterService::class);
        $openRouter->shouldReceive('chatWithVision')->once()->andReturn([
            'content' => 'Vision reply',
            'model' => 'openai/gpt-4o',
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ]);
        $openRouter->shouldReceive('resolveCost')->andReturn(['cost' => 0.001, 'cost_source' => 'estimate']);
        $this->app->instance(OpenRouterService::class, $openRouter);

        $modelCapability = Mockery::mock(ModelCapabilityService::class);
        $modelCapability->shouldReceive('supportsVision')->andReturnTrue();
        $this->app->instance(ModelCapabilityService::class, $modelCapability);

        $conversationContext = Mockery::mock(ConversationContextService::class);
        $conversationContext->shouldReceive('autoClearIfIdle')->andReturnTrue();
        $this->app->instance(ConversationContextService::class, $conversationContext);

        $flowPlugin = Mockery::mock(FlowPluginService::class);
        $flowPlugin->shouldReceive('executePlugins')->andReturnNull();
        $this->app->instance(FlowPluginService::class, $flowPlugin);

        $this->app->bind(Bot::class, fn () => $bot);
        $handler = $this->app->make(VisionHandler::class);

        $userMessage = Message::factory()->create([
            'conversation_id' => $conversation->id,
            'sender' => 'user',
            'type' => 'image',
            'content' => '[รูปภาพ]',
            'media_url' => 'https://storage.example.com/images/img_001.jpg',
        ]);

        $result = $handler->analyze(
            lineService: app(LINEService::class),
            conversation: $conversation,
            userMessage: $userMessage,
            imageUrl: 'https://storage.example.com/images/img_001.jpg',
            userId: self::LINE_USER,
            replyToken: 'rt_test',
        );

        // analyze() swallows the delivery failure and returns null — but the
        // owner must still be alerted.
        $this->assertNull($result);
        $this->assertTelegramAlertNamingCustomer();
    }
}
