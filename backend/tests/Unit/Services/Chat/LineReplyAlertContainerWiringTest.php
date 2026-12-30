<?php

namespace Tests\Unit\Services\Chat;

use App\Exceptions\LINEException;
use App\Jobs\ProcessLINEWebhook;
use App\Models\Bot;
use App\Models\BotSetting;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\Message;
use App\Models\User;
use App\Services\AIService;
use App\Services\Chat\AggregatedMessageDeliveryService;
use App\Services\Chat\ConversationContextService;
use App\Services\Chat\LineReplyAlertService;
use App\Services\CircuitBreakerService;
use App\Services\FlowPluginService;
use App\Services\LeadRecoveryService;
use App\Services\LINEService;
use App\Services\LineWebhook\LineWebhookContextService;
use App\Services\LineWebhook\LineWebhookGatingService;
use App\Services\LineWebhook\LineWebhookOutputService;
use App\Services\LineWebhook\LineWebhookResponseService;
use App\Services\LineWebhook\ResponseEnvelope;
use App\Services\LineWebhook\WebhookContext;
use App\Services\MessageAggregationService;
use App\Services\ModelCapabilityService;
use App\Services\OpenRouterService;
use App\Services\RateLimitService;
use App\Services\ResponseHoursService;
use App\Services\Webhook\Channels\LINE\VisionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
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
     * fix4: LINE times out on every send (connection failure); Telegram accepts.
     * The send path has no automatic retry, so the ConnectionException reaches
     * the caller directly — the result is UNKNOWN (the message may have been
     * delivered), which is exactly what the owner alert must say.
     */
    private function fakeLineTimeout(): void
    {
        $timeout = fn () => throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds');

        Http::fake([
            'api.line.me/v2/bot/message/push' => $timeout,
            'api.line.me/v2/bot/message/reply' => $timeout,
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

    /**
     * fix4 (2026-12-30) criterion 1: the multi-bubble path must alert with the
     * REAL reason, not REASON_OTHER. Asserts exactly one Telegram alert whose
     * text names the customer and contains the expected reason. On the old head
     * (c449faf2) the four multi-bubble callers hard-code REASON_OTHER, so the
     * reason assertion fails with the symptom.
     */
    private function assertTelegramAlertReason(string $reason): void
    {
        $alerts = Http::recorded(fn ($request) => str_contains($request->url(), 'api.telegram.org'));

        $this->assertCount(1, $alerts, 'Exactly one Telegram alert per failure event.');

        foreach ($alerts as [$request, $response]) {
            $text = json_decode((string) $request->body(), true)['text'] ?? '';

            $this->assertStringContainsString(self::CUSTOMER_NAME, $text);
            $this->assertStringNotContainsString(self::LINE_USER, $text);
            $this->assertStringContainsString(
                $reason,
                $text,
                'The alert must carry the real failure reason, not REASON_OTHER.'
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

    // =========================================================================
    // fix4 (2026-12-30) criterion 1 — the FOUR multi-bubble alert sites must
    // carry the REAL reason, not REASON_OTHER. Each site is built through the
    // container with the REAL alert service; LINE fails with 429 or a timeout;
    // the test asserts exactly one Telegram alert whose text carries the real
    // reason. On the old head (c449faf2) every multi-bubble caller hard-codes
    // REASON_OTHER, so the reason assertion fails with the symptom.
    // =========================================================================

    /**
     * Bubbles enabled on a bot (settings relation), delimiter '|||'.
     */
    private function enableBubbles(Bot $bot): void
    {
        $bot->setRelation('settings', new BotSetting([
            'multiple_bubbles_enabled' => true,
            'multiple_bubbles_min' => 1,
            'multiple_bubbles_max' => 5,
            'multiple_bubbles_delimiter' => '|||',
            'wait_multiple_bubbles_enabled' => false,
        ]));
    }

    // -------------------------------------------------------------------------
    // Site 2: AggregatedMessageDeliveryService — multi-bubble, no token → push
    // -------------------------------------------------------------------------

    public function test_aggregated_multi_bubble_429_alerts_quota_reason_via_container(): void
    {
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $this->enableBubbles($bot);
        $this->fakeLineQuotaFull();

        $botMessage = Message::factory()->make([
            'sender' => 'bot',
            'type' => 'text',
            'content' => 'Bubble one|||Bubble two',
        ]);

        $service = $this->app->make(AggregatedMessageDeliveryService::class);
        $service->deliver($bot, $conversation, $botMessage, self::LINE_USER, null);

        $this->assertTelegramAlertReason(LineReplyAlertService::REASON_QUOTA_FULL);
    }

    public function test_aggregated_multi_bubble_timeout_alerts_unknown_reason_via_container(): void
    {
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $this->enableBubbles($bot);
        $this->fakeLineTimeout();

        $botMessage = Message::factory()->make([
            'sender' => 'bot',
            'type' => 'text',
            'content' => 'Bubble one|||Bubble two',
        ]);

        $service = $this->app->make(AggregatedMessageDeliveryService::class);
        $service->deliver($bot, $conversation, $botMessage, self::LINE_USER, null);

        $this->assertTelegramAlertReason(LineReplyAlertService::REASON_UNKNOWN);
    }

    // -------------------------------------------------------------------------
    // Site 3: LineWebhookOutputService — multi-bubble text reply, with token
    // -------------------------------------------------------------------------

    public function test_output_service_multi_bubble_429_alerts_quota_reason_via_container(): void
    {
        Event::fake();
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $this->enableBubbles($bot);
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
            'content' => 'Bubble one|||Bubble two',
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
        $ctx->response = ResponseEnvelope::text('ignored');
        $ctx->metadata['bot_message'] = $botMessage;
        $ctx->metadata['is_new_conversation'] = false;

        $service->dispatch($ctx);

        $this->assertTelegramAlertReason(LineReplyAlertService::REASON_QUOTA_FULL);
    }

    public function test_output_service_multi_bubble_timeout_alerts_unknown_reason_via_container(): void
    {
        Event::fake();
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $this->enableBubbles($bot);
        $this->fakeLineTimeout();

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
            'content' => 'Bubble one|||Bubble two',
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
        $ctx->response = ResponseEnvelope::text('ignored');
        $ctx->metadata['bot_message'] = $botMessage;
        $ctx->metadata['is_new_conversation'] = false;

        $service->dispatch($ctx);

        $this->assertTelegramAlertReason(LineReplyAlertService::REASON_UNKNOWN);
    }

    // -------------------------------------------------------------------------
    // Site 4: VisionHandler — multi-bubble image reply, with token
    // -------------------------------------------------------------------------

    public function test_vision_handler_multi_bubble_429_alerts_quota_reason_via_container(): void
    {
        Event::fake();
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $bot->update([
            'status' => 'active',
            'primary_chat_model' => 'openai/gpt-4o',
            'fallback_chat_model' => null,
        ]);
        $this->enableBubbles($bot);
        $this->fakeLineQuotaFull();

        $openRouter = Mockery::mock(OpenRouterService::class);
        $openRouter->shouldReceive('chatWithVision')->once()->andReturn([
            'content' => 'Bubble one|||Bubble two',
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

        $handler->analyze(
            lineService: app(LINEService::class),
            conversation: $conversation,
            userMessage: $userMessage,
            imageUrl: 'https://storage.example.com/images/img_001.jpg',
            userId: self::LINE_USER,
            replyToken: 'rt_test',
        );

        $this->assertTelegramAlertReason(LineReplyAlertService::REASON_QUOTA_FULL);
    }

    public function test_vision_handler_multi_bubble_timeout_alerts_unknown_reason_via_container(): void
    {
        Event::fake();
        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $bot->update([
            'status' => 'active',
            'primary_chat_model' => 'openai/gpt-4o',
            'fallback_chat_model' => null,
        ]);
        $this->enableBubbles($bot);
        $this->fakeLineTimeout();

        $openRouter = Mockery::mock(OpenRouterService::class);
        $openRouter->shouldReceive('chatWithVision')->once()->andReturn([
            'content' => 'Bubble one|||Bubble two',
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

        $handler->analyze(
            lineService: app(LINEService::class),
            conversation: $conversation,
            userMessage: $userMessage,
            imageUrl: 'https://storage.example.com/images/img_001.jpg',
            userId: self::LINE_USER,
            replyToken: 'rt_test',
        );

        $this->assertTelegramAlertReason(LineReplyAlertService::REASON_UNKNOWN);
    }

    // -------------------------------------------------------------------------
    // Site 1: ProcessLINEWebhook — legacy path (pipeline flags off) drives the
    // job through to bubble delivery. The alert is the REAL container-resolved
    // LineReplyAlertService (app(LineReplyAlertService::class) inside
    // deliverBubbles), so this also proves the site is wired through the
    // container, not a null default.
    // -------------------------------------------------------------------------

    /**
     * Run the ProcessLINEWebhook legacy path to bubble delivery with bubbles
     * enabled. LINE fails via the caller's fake (429 or timeout); the job's
     * post-alert side effects (broadcast / stats / timing) are faked or mocked
     * so they cannot mask the alert under test.
     */
    private function runLegacyWebhookJobWithBubbles(): void
    {
        config([
            'line_webhook.pipeline_enabled' => false,
            'webhook_pipeline_v2.enabled' => false,
        ]);

        Event::fake();

        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $this->enableBubbles($bot);

        $lineEvent = [
            'type' => 'message',
            'replyToken' => 'rt_test',
            'source' => ['type' => 'user', 'userId' => self::LINE_USER],
            'message' => ['id' => 'msg_wv_001', 'type' => 'text', 'text' => 'สวัสดี'],
            'webhookEventId' => 'wv_001',
            'deliveryContext' => ['isRedelivery' => false],
            'timestamp' => time() * 1000,
        ];

        $aiService = Mockery::mock(AIService::class);
        $aiService->shouldReceive('generateAndSaveResponse')->andReturnUsing(
            fn ($bot, $conv, $userMessage, $timing = null) => $conv->messages()->create([
                'sender' => 'bot',
                'content' => 'Bubble one|||Bubble two',
                'type' => 'text',
            ])
        );

        $rateLimit = Mockery::mock(RateLimitService::class);
        $rateLimit->shouldReceive('checkRateLimit')->andReturn(['allowed' => true]);
        $rateLimit->shouldReceive('incrementCounters')->andReturnNull();

        $aggregation = Mockery::mock(MessageAggregationService::class);
        $aggregation->shouldReceive('isEnabled')->andReturnFalse();

        $responseHours = Mockery::mock(ResponseHoursService::class);
        $responseHours->shouldReceive('checkResponseHours')->andReturn(['allowed' => true]);

        $circuitBreaker = Mockery::mock(CircuitBreakerService::class);
        $circuitBreaker->shouldReceive('execute')->andReturnUsing(
            fn (string $service, callable $operation, ?callable $fallback = null) => $operation()
        );

        $conversationContext = Mockery::mock(ConversationContextService::class);
        $conversationContext->shouldReceive('autoClearIfIdle')->andReturnTrue();
        $this->app->instance(ConversationContextService::class, $conversationContext);

        $flowPlugin = Mockery::mock(FlowPluginService::class);
        $flowPlugin->shouldReceive('executePlugins')->andReturnNull();
        $this->app->instance(FlowPluginService::class, $flowPlugin);

        $leadRecovery = Mockery::mock(LeadRecoveryService::class);
        $leadRecovery->shouldReceive('markCustomerResponded')->andReturnNull();
        $this->app->instance(LeadRecoveryService::class, $leadRecovery);

        // Pipeline services must NOT be called on the legacy path.
        $gating = Mockery::mock(LineWebhookGatingService::class);
        $gating->shouldNotReceive('check');
        $contextSvc = Mockery::mock(LineWebhookContextService::class);
        $contextSvc->shouldNotReceive('resolve');
        $responseSvc = Mockery::mock(LineWebhookResponseService::class);
        $responseSvc->shouldNotReceive('generate');
        $outputSvc = Mockery::mock(LineWebhookOutputService::class);
        $outputSvc->shouldNotReceive('dispatch');

        $job = new ProcessLINEWebhook($bot, $lineEvent);
        $job->handle(
            app(LINEService::class),
            $aiService,
            $rateLimit,
            $aggregation,
            $responseHours,
            $circuitBreaker,
            $gating,
            $contextSvc,
            $responseSvc,
            $outputSvc,
        );
    }

    public function test_webhook_job_multi_bubble_429_alerts_quota_reason_via_container(): void
    {
        $this->fakeLineQuotaFull();
        $this->runLegacyWebhookJobWithBubbles();

        $this->assertTelegramAlertReason(LineReplyAlertService::REASON_QUOTA_FULL);
    }

    public function test_webhook_job_multi_bubble_timeout_alerts_unknown_reason_via_container(): void
    {
        $this->fakeLineTimeout();
        $this->runLegacyWebhookJobWithBubbles();

        $this->assertTelegramAlertReason(LineReplyAlertService::REASON_UNKNOWN);
    }
}
