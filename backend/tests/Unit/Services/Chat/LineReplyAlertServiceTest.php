<?php

namespace Tests\Unit\Services\Chat;

use App\Models\Bot;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\User;
use App\Services\Chat\LineReplyAlertService;
use App\Services\Payment\TelegramAlertBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    use RefreshDatabase;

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

    // -------------------------------------------------------------------------
    // Criterion 5: the alert shows the CUSTOMER NAME (fallback: chat number)
    // — never the LINE user id, which the owner cannot look up in LINE OA.
    // -------------------------------------------------------------------------

    public function test_alert_label_uses_customer_name(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->once()->andReturn(true);
        $telegram->shouldReceive('notifyLineUndelivered')->once()
            ->withAndOthers(Mockery::type(Bot::class), 'คุณสมชาย', 'push failed: 429');

        $service = new LineReplyAlertService($telegram);
        $service->notifyUndelivered(
            $this->makeBot(),
            $this->makePersistedConversation('U_room_123', 'คุณสมชาย'),
            'U_room_123',
            'push failed: 429'
        );

        $this->addToAssertionCount(1);
    }

    public function test_alert_label_falls_back_to_chat_number_without_name(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->once()->andReturn(true);

        // Conversation whose profile has NO display_name → chat number label.
        // The id is auto-increment, so pin the expectation to the REAL id.
        $conversation = $this->makePersistedConversation('U_room_123', null);

        $telegram->shouldReceive('notifyLineUndelivered')->once()
            ->withAndOthers(Mockery::type(Bot::class), 'แชท #'.$conversation->id, 'push failed: 429');

        $service = new LineReplyAlertService($telegram);
        $service->notifyUndelivered(
            $this->makeBot(),
            $conversation,
            'U_room_123',
            'push failed: 429'
        );

        $this->addToAssertionCount(1);
    }

    public function test_alert_never_shows_the_line_user_id(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        $telegram->shouldReceive('notifyLineUndelivered')->twice()
            ->withAndOthers(
                Mockery::type(Bot::class),
                Mockery::on(fn ($label) => ! str_contains((string) $label, 'U_secret')
                    && ! str_contains((string) $label, 'U_another')),
                Mockery::type('string'),
            );

        $service = new LineReplyAlertService($telegram);

        // With a conversation (no profile) ...
        $service->notifyUndelivered(
            $this->makeBot(),
            $this->makePersistedConversation('U_secret', null),
            'U_secret',
            'reason 1'
        );
        // ... and without any conversation row at all.
        $service->notifyUndelivered(
            $this->makeBot(),
            null,
            'U_another',
            'reason 2'
        );

        $this->addToAssertionCount(1);
    }

    private function makePersistedConversation(string $externalCustomerId, ?string $displayName): Conversation
    {
        // The conversation row needs a real bot (FK) — the label logic reads
        // the conversation's profile, independent of the bot instance passed
        // to notifyUndelivered().
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->active()->line()->create(['user_id' => $user->id]);

        $profile = CustomerProfile::factory()->create([
            'channel_type' => 'line',
            'external_id' => $externalCustomerId,
            'display_name' => $displayName,
        ]);

        return Conversation::factory()->line()->create([
            'bot_id' => $bot->id,
            'customer_profile_id' => $profile->id,
            'external_customer_id' => $externalCustomerId,
            'channel_type' => 'line',
        ]);
    }

    public function test_throttles_per_room_within_ttl(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        // Two failures in the same room inside the TTL → one alert (the send
        // SUCCEEDS, so the throttle slot stays reserved).
        $telegram->shouldReceive('notifyLineUndelivered')->once()->andReturn(true);

        $service = new LineReplyAlertService($telegram);
        $conversation = $this->makeConversation('U_room_123');

        $service->notifyUndelivered($this->makeBot(), $conversation, 'U_x', 'reason 1');
        $service->notifyUndelivered($this->makeBot(), $conversation, 'U_x', 'reason 2');

        $this->addToAssertionCount(1);
    }

    /**
     * fix3 (2026-12-30) QA finding — criterion 3: when the Telegram send
     * FAILS, the throttle slot must be released so the next failure in the
     * same room can still alert. A failed alert must not silence the room for
     * 30 minutes. On the old head the slot is reserved before the send and
     * never released, so the second event is throttled and this test fails.
     */
    public function test_failed_telegram_send_releases_throttle_for_next_event(): void
    {
        $telegram = Mockery::mock(TelegramAlertBotService::class);
        $telegram->shouldReceive('hasAlertTarget')->andReturn(true);
        // First event: the Telegram send fails. Second event (same room): must
        // still be able to alert.
        $telegram->shouldReceive('notifyLineUndelivered')->twice()
            ->andReturn(false, true);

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
