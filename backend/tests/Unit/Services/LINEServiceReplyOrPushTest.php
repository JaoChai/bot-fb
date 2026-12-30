<?php

namespace Tests\Unit\Services;

use App\Exceptions\LINEException;
use App\Models\Bot;
use App\Services\LINEService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * replyOrPush() — the reply-first transport for the aggregation path
 * (2026-12-30 incident: LINE push monthly quota exhausted → 429 → the
 * customer got nothing).
 *
 * Contract:
 * - no token            → push (legacy behavior)
 * - token, reply OK     → reply (quota-free), push never touched
 * - token expired/used  → push ONCE (the reply was definitely rejected,
 *                         so no duplicate risk)
 * - timeout/connection  → ['method' => 'unknown'] and NO push: the reply
 *                         may have been delivered, a second send would
 *                         risk a duplicate
 * - other LINE errors   → rethrown
 */
class LINEServiceReplyOrPushTest extends TestCase
{
    protected LINEService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new LINEService;
    }

    /**
     * Create a bot instance without triggering encryption casts.
     */
    protected function createBotInstance(array $attributes = []): Bot
    {
        $bot = new Bot;
        $bot->setRawAttributes(array_merge([
            'id' => 1,
            'user_id' => 1,
            'name' => 'Test Bot',
            'channel_type' => 'line',
            'channel_access_token' => 'test_access_token',
            'channel_secret' => 'test_channel_secret',
        ], $attributes));

        return $bot;
    }

    public function test_reply_success_does_not_touch_push(): void
    {
        Http::fake([
            'api.line.me/v2/bot/message/reply' => Http::response([], 200),
            'api.line.me/v2/bot/message/push' => Http::response([], 200),
        ]);

        $result = $this->service->replyOrPush($this->createBotInstance(), 'rt_x', 'U_user', ['Hello']);

        $this->assertSame(['method' => 'reply', 'success' => true], $result);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/push'));
        Http::assertSentCount(1);
    }

    public function test_no_token_uses_push(): void
    {
        Http::fake([
            'api.line.me/v2/bot/message/push' => Http::response([], 200),
        ]);

        $result = $this->service->replyOrPush($this->createBotInstance(), null, 'U_user', ['Hello']);

        $this->assertSame(['method' => 'push', 'success' => true], $result);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/push'));
    }

    public function test_expired_reply_token_falls_back_to_push_once(): void
    {
        Http::fake([
            // Real shape per LINE docs: 400 {"message":"Invalid reply token"}
            'api.line.me/v2/bot/message/reply' => Http::response(['message' => 'Invalid reply token'], 400),
            'api.line.me/v2/bot/message/push' => Http::response([], 200),
        ]);

        $result = $this->service->replyOrPush($this->createBotInstance(), 'rt_expired', 'U_user', ['Hello']);

        $this->assertSame(['method' => 'push', 'success' => true], $result);
        // reply once + push once — the token was rejected, so the push is
        // the only send and cannot duplicate anything.
        Http::assertSentCount(2);
    }

    public function test_reply_timeout_returns_unknown_without_push(): void
    {
        Http::fake([
            'api.line.me/v2/bot/message/reply' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out');
            },
            'api.line.me/v2/bot/message/push' => Http::response([], 200),
        ]);

        $result = $this->service->replyOrPush($this->createBotInstance(), 'rt_x', 'U_user', ['Hello']);

        $this->assertSame(['method' => 'unknown', 'success' => false], $result);
        // a timed-out reply may have been delivered — pushing again risks a duplicate
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/push'));
    }

    public function test_push_timeout_returns_unknown(): void
    {
        Http::fake([
            'api.line.me/v2/bot/message/push' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out');
            },
        ]);

        $result = $this->service->replyOrPush($this->createBotInstance(), null, 'U_user', ['Hello']);

        $this->assertSame(['method' => 'unknown', 'success' => false], $result);
    }

    public function test_push_429_monthly_limit_throws_rate_limited(): void
    {
        Http::fake([
            // Real shape of the 2026-12-30 incident: 429 with the monthly
            // limit message (LINE docs: details omitted when empty).
            'api.line.me/v2/bot/message/push' => Http::response(
                ['message' => 'You have reached your monthly limit.'],
                429
            ),
        ]);

        try {
            $this->service->replyOrPush($this->createBotInstance(), null, 'U_user', ['Hello']);
            $this->fail('Expected LINEException for the monthly-limit 429');
        } catch (LINEException $e) {
            $this->assertTrue($e->isRateLimited());
            $this->assertStringContainsString('You have reached your monthly limit.', $e->getMessage());
        }
    }

    public function test_reply_429_rate_limit_is_reraised_without_push(): void
    {
        Http::fake([
            'api.line.me/v2/bot/message/reply' => Http::response(
                ['message' => 'The API rate limit has been exceeded. Try again later.'],
                429
            ),
            'api.line.me/v2/bot/message/push' => Http::response([], 200),
        ]);

        try {
            $this->service->replyOrPush($this->createBotInstance(), 'rt_x', 'U_user', ['Hello']);
            $this->fail('Expected LINEException for the reply 429');
        } catch (LINEException $e) {
            $this->assertTrue($e->isRateLimited());
        }

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/push'));
    }

    public function test_reply_5xx_is_reraised_without_push(): void
    {
        Http::fake([
            'api.line.me/v2/bot/message/reply' => Http::response(['message' => 'Internal server error'], 500),
            'api.line.me/v2/bot/message/push' => Http::response([], 200),
        ]);

        try {
            $this->service->replyOrPush($this->createBotInstance(), 'rt_x', 'U_user', ['Hello']);
            $this->fail('Expected LINEException for the reply 5xx');
        } catch (LINEException $e) {
            $this->assertSame(500, $e->getCode());
        }

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/push'));
    }

    public function test_reply_request_carries_no_retry_key(): void
    {
        // LINE docs: X-Line-Retry-Key is only valid for push / multicast /
        // narrowcast / broadcast — the reply endpoint must never receive it,
        // even when the caller passes a key for the push fallback.
        Http::fake([
            'api.line.me/v2/bot/message/reply' => Http::response([], 200),
        ]);

        $retryKey = $this->service->generateRetryKey();
        $result = $this->service->replyOrPush($this->createBotInstance(), 'rt_x', 'U_user', ['Hello'], $retryKey);

        $this->assertSame(['method' => 'reply', 'success' => true], $result);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/reply')
            && ! $request->hasHeader('X-Line-Retry-Key'));
    }

    public function test_push_fallback_keeps_retry_key(): void
    {
        // The push path (no token, or token expired) keeps the header.
        Http::fake([
            'api.line.me/v2/bot/message/push' => Http::response([], 200),
        ]);

        $retryKey = $this->service->generateRetryKey();
        $result = $this->service->replyOrPush($this->createBotInstance(), null, 'U_user', ['Hello'], $retryKey);

        $this->assertSame(['method' => 'push', 'success' => true], $result);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/push')
            && $request->hasHeader('X-Line-Retry-Key', $retryKey));
    }
}
