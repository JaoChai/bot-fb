<?php

namespace Tests\Unit\Services\Chat;

use App\Models\Bot;
use App\Models\Conversation;
use App\Services\Chat\LineReplyAlertService;
use App\Services\Payment\TelegramAlertBotService;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * Owner alert for undelivered LINE replies: throttled per room, never
 * throws (an alert failure must never break the main job), and does not
 * burn the throttle slot when there is no Telegram target to send to.
 */
class LineReplyAlertServiceTest extends TestCase
{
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

    private function makeBot(): Bot
    {
        $bot = new Bot;
        $bot->setRawAttributes([
            'id' => 26,
            'user_id' => 1,
            'name' => 'Test Bot',
            'channel_type' => 'line',
        ]);

        return $bot;
    }

    private function makeConversation(string $externalCustomerId): Conversation
    {
        return Conversation::factory()->make([
            'id' => 100,
            'bot_id' => 26,
            'external_customer_id' => $externalCustomerId,
            'channel_type' => 'line',
        ]);
    }

    public function test_alerts_telegram_with_room_id(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->once()->andReturn(true);
        $telegram->shouldReceive('notifyLineUndelivered')->once()
            ->with(Mockery::type(Bot::class), 'U_room_123', 'push failed: 429');

        $service = new LineReplyAlertService($telegram);
        $service->notifyUndelivered(
            $this->makeBot(),
            $this->makeConversation('U_room_123'),
            'U_fallback',
            'push failed: 429'
        );

        $this->addToAssertionCount(1);
    }

    public function test_throttles_per_room_within_ttl(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        // Two failures in the same room inside the TTL → one alert.
        $telegram->shouldReceive('notifyLineUndelivered')->once();

        $service = new LineReplyAlertService($telegram);
        $conversation = $this->makeConversation('U_room_123');

        $service->notifyUndelivered($this->makeBot(), $conversation, 'U_x', 'reason 1');
        $service->notifyUndelivered($this->makeBot(), $conversation, 'U_x', 'reason 2');

        $this->addToAssertionCount(1);
    }

    public function test_different_rooms_are_not_throttled_together(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        $telegram->shouldReceive('notifyLineUndelivered')->twice();

        $service = new LineReplyAlertService($telegram);

        $service->notifyUndelivered($this->makeBot(), $this->makeConversation('U_room_a'), 'U_x', 'reason');
        $service->notifyUndelivered($this->makeBot(), $this->makeConversation('U_room_b'), 'U_x', 'reason');

        $this->addToAssertionCount(1);
    }

    public function test_never_throws_when_telegram_fails(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        $telegram->shouldReceive('notifyLineUndelivered')->andThrow(new \RuntimeException('telegram down'));

        $service = new LineReplyAlertService($telegram);

        // The alert must not break the main job — no exception escapes.
        $service->notifyUndelivered($this->makeBot(), $this->makeConversation('U_room_123'), 'U_x', 'reason');

        $this->addToAssertionCount(1);
    }

    public function test_no_target_skips_and_does_not_consume_throttle_slot(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        // First call: no target. Second call: target appears.
        $telegram->shouldReceive('hasAlertTarget')->andReturn(false, true);
        $telegram->shouldReceive('notifyLineUndelivered')->once();

        $service = new LineReplyAlertService($telegram);
        $conversation = $this->makeConversation('U_room_123');

        $service->notifyUndelivered($this->makeBot(), $conversation, 'U_x', 'reason 1');
        $service->notifyUndelivered($this->makeBot(), $conversation, 'U_x', 'reason 2');

        $this->addToAssertionCount(1);
    }
}
