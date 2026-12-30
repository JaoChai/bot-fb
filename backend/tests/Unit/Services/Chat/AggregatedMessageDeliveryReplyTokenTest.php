<?php

namespace Tests\Unit\Services\Chat;

use App\Exceptions\LINEException;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Chat\AggregatedMessageDeliveryService;
use App\Services\Chat\LineReplyAlertService;
use App\Services\LINEService;
use App\Services\MultipleBubblesService;
use App\Services\PaymentFlexService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * The aggregated delivery must use the triggering message's reply token
 * (quota-free) everywhere — plain text, payment flex cards and multi-bubble
 * — and must alert the owner when the reply cannot be delivered.
 *
 * 2026-12-30 incident: delivery always pushed; when the monthly push quota
 * was exhausted every reply died with 429 and the owner heard nothing.
 */
class AggregatedMessageDeliveryReplyTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function models(string $content = 'Hello'): array
    {
        $bot = Bot::factory()->make(['id' => 26, 'status' => 'active', 'channel_type' => 'line']);
        $conversation = Conversation::factory()->make([
            'id' => 100,
            'bot_id' => 26,
            'external_customer_id' => 'U_test',
            'channel_type' => 'line',
        ]);
        $message = Message::factory()->fromBot()->make([
            'id' => 200,
            'conversation_id' => 100,
            'content' => $content,
        ]);

        return [$bot, $conversation, $message];
    }

    public function test_plain_text_with_token_uses_reply_not_push(): void
    {
        [$bot, $conversation, $message] = $this->models('Plain reply');

        $line = Mockery::mock(LINEService::class);
        $line->shouldReceive('generateRetryKey')->once()->andReturn('rk-1');
        $line->shouldReceive('replyOrPush')->once()
            ->with($bot, 'rt_x', 'U_test', ['Plain reply'], 'rk-1')
            ->andReturn(['method' => 'reply', 'success' => true]);
        $line->shouldNotReceive('push');

        $bubbles = Mockery::mock(MultipleBubblesService::class);
        $bubbles->shouldReceive('isEnabled')->once()->with($bot)->andReturn(false);

        $payment = Mockery::mock(PaymentFlexService::class);
        $payment->shouldReceive('tryConvertToFlex')->once()->with('Plain reply', $conversation)->andReturn('Plain reply');

        $alerts = Mockery::mock(LineReplyAlertService::class);
        $alerts->shouldNotReceive('notifyUndelivered');

        (new AggregatedMessageDeliveryService($line, $bubbles, $payment, $alerts))
            ->deliver($bot, $conversation, $message, 'U_test', 'rt_x');

        $this->addToAssertionCount(1);
    }

    public function test_flex_card_with_token_uses_reply_not_push(): void
    {
        [$bot, $conversation, $message] = $this->models('Pay now');
        $flex = ['type' => 'flex', 'altText' => 'Payment'];

        $line = Mockery::mock(LINEService::class);
        $line->shouldReceive('generateRetryKey')->once()->andReturn('rk-flex');
        $line->shouldReceive('replyOrPush')->once()
            ->with($bot, 'rt_x', 'U_test', [$flex], 'rk-flex')
            ->andReturn(['method' => 'reply', 'success' => true]);
        $line->shouldNotReceive('push');

        $bubbles = Mockery::mock(MultipleBubblesService::class);
        $bubbles->shouldNotReceive('isEnabled');

        $payment = Mockery::mock(PaymentFlexService::class);
        $payment->shouldReceive('tryConvertToFlex')->once()->with('Pay now', $conversation)->andReturn($flex);

        $alerts = Mockery::mock(LineReplyAlertService::class);
        $alerts->shouldNotReceive('notifyUndelivered');

        (new AggregatedMessageDeliveryService($line, $bubbles, $payment, $alerts))
            ->deliver($bot, $conversation, $message, 'U_test', 'rt_x');

        $this->addToAssertionCount(1);
    }

    public function test_bubbles_with_token_pass_token_and_batch_flag(): void
    {
        [$bot, $conversation, $message] = $this->models('B1|||B2');

        $line = Mockery::mock(LINEService::class);
        $line->shouldNotReceive('push');
        $line->shouldNotReceive('replyOrPush');

        $bubbles = Mockery::mock(MultipleBubblesService::class);
        $bubbles->shouldReceive('isEnabled')->once()->with($bot)->andReturn(true);
        $bubbles->shouldReceive('parseIntoBubbles')->once()->with('B1|||B2', $bot)->andReturn(['B1', 'B2']);
        $bubbles->shouldReceive('sendBubblesAsReplyBatch')->once()
            ->withAndOthers($bot, 'U_test', 'rt_x', ['B1', 'B2'], $conversation)
            ->andReturn(true);
        $bubbles->shouldNotReceive('sendBubbles');

        $payment = Mockery::mock(PaymentFlexService::class);
        $payment->shouldReceive('tryConvertToFlex')->once()->with('B1|||B2', $conversation)->andReturn('B1|||B2');

        $alerts = Mockery::mock(LineReplyAlertService::class);
        $alerts->shouldNotReceive('notifyUndelivered');

        (new AggregatedMessageDeliveryService($line, $bubbles, $payment, $alerts))
            ->deliver($bot, $conversation, $message, 'U_test', 'rt_x');

        $this->addToAssertionCount(1);
    }

    public function test_no_token_keeps_legacy_push_path(): void
    {
        [$bot, $conversation, $message] = $this->models('Plain reply');

        $line = Mockery::mock(LINEService::class);
        $line->shouldReceive('generateRetryKey')->once()->andReturn('rk-text');
        $line->shouldReceive('push')->once()->with($bot, 'U_test', ['Plain reply'], 'rk-text');
        $line->shouldNotReceive('replyOrPush');

        $bubbles = Mockery::mock(MultipleBubblesService::class);
        $bubbles->shouldReceive('isEnabled')->once()->with($bot)->andReturn(false);

        $payment = Mockery::mock(PaymentFlexService::class);
        $payment->shouldReceive('tryConvertToFlex')->once()->andReturn('Plain reply');

        $alerts = Mockery::mock(LineReplyAlertService::class);
        $alerts->shouldNotReceive('notifyUndelivered');

        (new AggregatedMessageDeliveryService($line, $bubbles, $payment, $alerts))
            ->deliver($bot, $conversation, $message, 'U_test');

        $this->addToAssertionCount(1);
    }

    public function test_unknown_reply_result_alerts_and_fails_without_push(): void
    {
        [$bot, $conversation, $message] = $this->models('Plain reply');

        $line = Mockery::mock(LINEService::class);
        $line->shouldReceive('generateRetryKey')->once()->andReturn('rk-1');
        $line->shouldReceive('replyOrPush')->once()->andReturn(['method' => 'unknown', 'success' => false]);
        $line->shouldNotReceive('push');

        $bubbles = Mockery::mock(MultipleBubblesService::class);
        $bubbles->shouldReceive('isEnabled')->once()->andReturn(false);

        $payment = Mockery::mock(PaymentFlexService::class);
        $payment->shouldReceive('tryConvertToFlex')->once()->andReturn('Plain reply');

        $alerts = Mockery::mock(LineReplyAlertService::class);
        $alerts->shouldReceive('notifyUndelivered')->once()
            ->with($bot, $conversation, 'U_test', Mockery::type('string'));

        try {
            (new AggregatedMessageDeliveryService($line, $bubbles, $payment, $alerts))
                ->deliver($bot, $conversation, $message, 'U_test', 'rt_x');
            $this->fail('Expected an exception for the unknown reply result');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unknown', $e->getMessage());
        }
    }

    public function test_bubble_failure_alerts_owner_even_when_exception_is_swallowed(): void
    {
        [$bot, $conversation, $message] = $this->models('B1|||B2');

        $line = Mockery::mock(LINEService::class);
        $line->shouldNotReceive('push');

        $bubbles = Mockery::mock(MultipleBubblesService::class);
        $bubbles->shouldReceive('isEnabled')->once()->andReturn(true);
        $bubbles->shouldReceive('parseIntoBubbles')->once()->andReturn(['B1', 'B2']);
        // MultipleBubblesService swallows per-bubble exceptions and reports
        // failure by return value only — the owner must still be alerted.
        $bubbles->shouldReceive('sendBubblesAsReplyBatch')->once()->andReturn(false);

        $payment = Mockery::mock(PaymentFlexService::class);
        $payment->shouldReceive('tryConvertToFlex')->once()->andReturn('B1|||B2');

        $alerts = Mockery::mock(LineReplyAlertService::class);
        $alerts->shouldReceive('notifyUndelivered')->once()
            ->with($bot, $conversation, 'U_test', Mockery::type('string'));

        (new AggregatedMessageDeliveryService($line, $bubbles, $payment, $alerts))
            ->deliver($bot, $conversation, $message, 'U_test', 'rt_x');

        $this->addToAssertionCount(1);
    }

    public function test_push_failure_on_legacy_path_alerts_and_reraises(): void
    {
        [$bot, $conversation, $message] = $this->models('Plain reply');

        $line = Mockery::mock(LINEService::class);
        $line->shouldReceive('generateRetryKey')->once()->andReturn('rk-text');
        $line->shouldReceive('push')->once()->andThrow(
            new LINEException('Failed to send LINE push: You have reached your monthly limit.', 429)
        );

        $bubbles = Mockery::mock(MultipleBubblesService::class);
        $bubbles->shouldReceive('isEnabled')->once()->andReturn(false);

        $payment = Mockery::mock(PaymentFlexService::class);
        $payment->shouldReceive('tryConvertToFlex')->once()->andReturn('Plain reply');

        $alerts = Mockery::mock(LineReplyAlertService::class);
        $alerts->shouldReceive('notifyUndelivered')->once()
            ->with($bot, $conversation, 'U_test', Mockery::type('string'));

        try {
            (new AggregatedMessageDeliveryService($line, $bubbles, $payment, $alerts))
                ->deliver($bot, $conversation, $message, 'U_test');
            $this->fail('Expected the LINEException to propagate');
        } catch (LINEException $e) {
            $this->assertTrue($e->isRateLimited());
        }
    }

    public function test_incident_regression_reply_succeeds_where_push_would_429(): void
    {
        // Real LINEService + the real 429 shape from the 2026-12-30 incident.
        // Old code always pushed → 429 → the customer got nothing.
        // New code replies with the token → quota-free → delivery succeeds.
        Http::fake([
            'api.line.me/v2/bot/message/reply' => Http::response([], 200),
            'api.line.me/v2/bot/message/push' => Http::response(
                ['message' => 'You have reached your monthly limit.'],
                429
            ),
        ]);

        $bot = new Bot;
        $bot->setRawAttributes([
            'id' => 26,
            'user_id' => 1,
            'name' => 'Test Bot',
            'channel_type' => 'line',
            'channel_access_token' => 'test_access_token',
            'channel_secret' => 'test_channel_secret',
        ]);
        $conversation = Conversation::factory()->make([
            'id' => 100,
            'bot_id' => 26,
            'external_customer_id' => 'U_test',
            'channel_type' => 'line',
        ]);
        $message = Message::factory()->fromBot()->make([
            'id' => 200,
            'conversation_id' => 100,
            'content' => 'Plain reply',
        ]);

        $bubbles = Mockery::mock(MultipleBubblesService::class);
        $bubbles->shouldReceive('isEnabled')->once()->andReturn(false);

        $payment = Mockery::mock(PaymentFlexService::class);
        $payment->shouldReceive('tryConvertToFlex')->once()->andReturn('Plain reply');

        $alerts = Mockery::mock(LineReplyAlertService::class);
        $alerts->shouldNotReceive('notifyUndelivered');

        (new AggregatedMessageDeliveryService(new LINEService, $bubbles, $payment, $alerts))
            ->deliver($bot, $conversation, $message, 'U_test', 'rt_x');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/reply'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/push'));
    }
}
