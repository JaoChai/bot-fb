<?php

namespace Tests\Unit\Services;

use App\Exceptions\LINEException;
use App\Jobs\SendDelayedBubbleJob;
use App\Models\Bot;
use App\Models\BotSetting;
use App\Services\LINEService;
use App\Services\MultipleBubblesService;
use App\Services\PaymentFlexService;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * sendBubblesAsReplyBatch() — the quota-free batch path for the aggregation
 * route: when a reply token exists, ALL bubbles (up to LINE's 5-message
 * reply limit) go out in ONE reply request instead of reply + push per
 * bubble. Beyond 5 bubbles the remainder keeps the legacy path.
 */
class MultipleBubblesServiceBatchReplyTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    protected function createPaymentFlexMock(): PaymentFlexService
    {
        $mock = Mockery::mock(PaymentFlexService::class);
        $mock->shouldReceive('tryConvertToFlex')
            ->andReturnUsing(fn (string $bubble) => $bubble);

        return $mock;
    }

    protected function createBotWithSettings(array $settingsOverrides = []): Bot
    {
        $bot = new Bot;
        $bot->setRawAttributes([
            'id' => 1,
            'user_id' => 1,
            'name' => 'Test Bot',
            'channel_type' => 'line',
            'channel_access_token' => 'test_access_token',
            'channel_secret' => 'test_channel_secret',
        ]);

        $settings = new BotSetting(array_merge([
            'bot_id' => $bot->id,
            'multiple_bubbles_enabled' => true,
            'multiple_bubbles_min' => 1,
            'multiple_bubbles_max' => 3,
            'multiple_bubbles_delimiter' => '|||',
            'wait_multiple_bubbles_enabled' => true,
            'wait_multiple_bubbles_ms' => 1500,
        ], $settingsOverrides));

        $bot->setRelation('settings', $settings);

        return $bot;
    }

    public function test_token_batch_sends_all_bubbles_in_one_reply(): void
    {
        Queue::fake();

        $bot = $this->createBotWithSettings(['wait_multiple_bubbles_ms' => 1000]);

        $lineService = Mockery::mock(LINEService::class);
        $lineService->shouldReceive('generateRetryKey')->andReturn('rk');
        $lineService->shouldReceive('replyOrPush')->once()
            ->with($bot, 'rt_x', 'U_user_123', ['B1', 'B2', 'B3'], 'rk')
            ->andReturn(['method' => 'reply', 'success' => true]);
        $lineService->shouldNotReceive('push');
        $lineService->shouldNotReceive('replyWithFallback');

        $service = new MultipleBubblesService($lineService, $this->createPaymentFlexMock());

        $result = $service->sendBubblesAsReplyBatch($bot, 'U_user_123', 'rt_x', ['B1', 'B2', 'B3']);

        $this->assertTrue($result);
        // One reply request — no delayed jobs, no extra pushes.
        Queue::assertNothingPushed();
    }

    public function test_batch_preserves_order_and_content(): void
    {
        Queue::fake();

        $bot = $this->createBotWithSettings();

        $lineService = Mockery::mock(LINEService::class);
        $lineService->shouldReceive('generateRetryKey')->andReturn('rk');
        $lineService->shouldReceive('replyOrPush')->once()
            ->with(
                Mockery::any(),
                Mockery::any(),
                Mockery::any(),
                Mockery::on(fn (array $messages) => $messages === ['1st', '2nd', '3rd', '4th', '5th']),
                Mockery::any()
            )
            ->andReturn(['method' => 'reply', 'success' => true]);

        $service = new MultipleBubblesService($lineService, $this->createPaymentFlexMock());

        $result = $service->sendBubblesAsReplyBatch(
            $bot,
            'U_user_123',
            'rt_x',
            ['1st', '2nd', '3rd', '4th', '5th']
        );

        $this->assertTrue($result);
    }

    public function test_six_bubbles_reply_first_five_then_legacy_for_remainder(): void
    {
        Queue::fake();

        // Delay disabled → the remainder bubble goes straight to push.
        $bot = $this->createBotWithSettings(['wait_multiple_bubbles_enabled' => false]);

        $lineService = Mockery::mock(LINEService::class);
        $lineService->shouldReceive('generateRetryKey')->andReturn('rk');
        $lineService->shouldReceive('replyOrPush')->once()
            ->with($bot, 'rt_x', 'U_user_123', ['B1', 'B2', 'B3', 'B4', 'B5'], 'rk')
            ->andReturn(['method' => 'reply', 'success' => true]);
        $lineService->shouldReceive('push')->once()
            ->with($bot, 'U_user_123', ['B6'], 'rk')
            ->andReturn(true);

        $service = new MultipleBubblesService($lineService, $this->createPaymentFlexMock());

        $result = $service->sendBubblesAsReplyBatch(
            $bot,
            'U_user_123',
            'rt_x',
            ['B1', 'B2', 'B3', 'B4', 'B5', 'B6']
        );

        $this->assertTrue($result);
        Queue::assertNothingPushed();
    }

    public function test_six_bubbles_with_delay_dispatches_remainder_job(): void
    {
        Queue::fake();

        $bot = $this->createBotWithSettings(['wait_multiple_bubbles_ms' => 1000]);

        $lineService = Mockery::mock(LINEService::class);
        $lineService->shouldReceive('generateRetryKey')->andReturn('rk');
        $lineService->shouldReceive('replyOrPush')->once()
            ->with($bot, 'rt_x', 'U_user_123', ['B1', 'B2', 'B3', 'B4', 'B5'], 'rk')
            ->andReturn(['method' => 'reply', 'success' => true]);
        $lineService->shouldNotReceive('push');

        $service = new MultipleBubblesService($lineService, $this->createPaymentFlexMock());

        $result = $service->sendBubblesAsReplyBatch(
            $bot,
            'U_user_123',
            'rt_x',
            ['B1', 'B2', 'B3', 'B4', 'B5', 'B6']
        );

        $this->assertTrue($result);

        // Bubble 6 (0-based index 5) keeps the legacy cumulative delay: 5 × 1000 ms.
        Queue::assertPushed(SendDelayedBubbleJob::class, 1);
        Queue::assertPushed(SendDelayedBubbleJob::class, function ($job) {
            return $job->bubbleContent === 'B6'
                && $job->bubbleIndex === 6
                && $job->totalBubbles === 6;
        });
    }

    public function test_unknown_result_returns_false_without_any_push(): void
    {
        Queue::fake();

        $bot = $this->createBotWithSettings();

        $lineService = Mockery::mock(LINEService::class);
        $lineService->shouldReceive('generateRetryKey')->andReturn('rk');
        $lineService->shouldReceive('replyOrPush')->once()
            ->andReturn(['method' => 'unknown', 'success' => false]);
        $lineService->shouldNotReceive('push');

        $service = new MultipleBubblesService($lineService, $this->createPaymentFlexMock());

        $result = $service->sendBubblesAsReplyBatch($bot, 'U_user_123', 'rt_x', ['B1', 'B2']);

        $this->assertFalse($result);
        // The reply may have been delivered — retrying would risk a duplicate.
        Queue::assertNothingPushed();
    }

    public function test_exception_returns_false(): void
    {
        Queue::fake();

        $bot = $this->createBotWithSettings();

        $lineService = Mockery::mock(LINEService::class);
        $lineService->shouldReceive('generateRetryKey')->andReturn('rk');
        $lineService->shouldReceive('replyOrPush')->once()->andThrow(
            new LINEException('Failed to send LINE push: You have reached your monthly limit.', 429)
        );

        $service = new MultipleBubblesService($lineService, $this->createPaymentFlexMock());

        $result = $service->sendBubblesAsReplyBatch($bot, 'U_user_123', 'rt_x', ['B1', 'B2']);

        $this->assertFalse($result);
        Queue::assertNothingPushed();
    }

    public function test_empty_bubbles_returns_false(): void
    {
        $bot = $this->createBotWithSettings();
        $lineService = Mockery::mock(LINEService::class);
        $service = new MultipleBubblesService($lineService, $this->createPaymentFlexMock());

        $result = $service->sendBubblesAsReplyBatch($bot, 'U_user_123', 'rt_x', []);

        $this->assertFalse($result);
    }
}
