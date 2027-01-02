<?php

namespace Tests\Unit\Jobs;

use App\Jobs\SendDelayedBubbleJob;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\User;
use App\Services\LINEService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class SendDelayedBubbleJobTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Create a bot instance without triggering encryption casts.
     * Uses setRawAttributes to bypass the EncryptedWithFallback cast.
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

    public function test_job_sends_push_message(): void
    {
        $bot = $this->createBotInstance();

        // The job uses pushFollowUp (outcome-based; handles the LINE 409
        // dedup) and a retry key fixed at dispatch time — a UUID, reused on
        // every attempt so a retry of an accepted request is deduplicated.
        $lineService = Mockery::mock(LINEService::class);
        $lineService->shouldReceive('pushFollowUp')
            ->once()
            ->with(
                $bot,
                'U_user_123',
                'Hello bubble 2',
                Mockery::on(fn ($key) => Str::isUuid((string) $key))
            )
            ->andReturn(['outcome' => 'accepted', 'status' => 200, 'request_id' => null]);

        $job = new SendDelayedBubbleJob(
            $bot,
            'U_user_123',
            'Hello bubble 2',
            2,
            3
        );

        $job->handle($lineService);

        // Mockery verifies the expectation, this ensures test has assertion
        $this->assertTrue(true);
    }

    public function test_job_has_correct_retry_configuration(): void
    {
        $bot = $this->createBotInstance();

        $job = new SendDelayedBubbleJob(
            $bot,
            'U_user_123',
            'Hello bubble',
            1,
            2
        );

        $this->assertEquals(2, $job->tries);
        $this->assertEquals(2, $job->backoff);
    }

    public function test_job_throws_exception_on_line_api_failure(): void
    {
        $bot = $this->createBotInstance();

        // pushFollowUp never throws — it reports the outcome. A retryable
        // outcome (5xx / timeout / connection error) makes the job throw so the
        // queue retries it with the SAME retry key.
        $lineService = Mockery::mock(LINEService::class);
        $lineService->shouldReceive('pushFollowUp')
            ->once()
            ->andReturn(['outcome' => 'retryable', 'status' => 500, 'request_id' => null]);

        $job = new SendDelayedBubbleJob(
            $bot,
            'U_user_123',
            'Hello bubble',
            2,
            3
        );

        $this->expectException(\Exception::class);
        $job->handle($lineService);
    }

    public function test_job_stores_all_properties_correctly(): void
    {
        $bot = $this->createBotInstance();

        $job = new SendDelayedBubbleJob(
            $bot,
            'U_user_123',
            'Test content',
            3,
            5
        );

        $this->assertEquals($bot->id, $job->bot->id);
        $this->assertEquals('U_user_123', $job->userId);
        $this->assertEquals('Test content', $job->bubbleContent);
        $this->assertEquals(3, $job->bubbleIndex);
        $this->assertEquals(5, $job->totalBubbles);
    }

    // -------------------------------------------------------------------------
    // Permanent failure → owner alert (2026-12-30 incident class: the bubble
    // never reached the customer and failed() only wrote a log — nobody knew)
    // -------------------------------------------------------------------------

    /**
     * Bot with an enabled telegram plugin (the owner-alert channel) plus a
     * conversation for the LINE user id the job was going to push to.
     */
    private function makeBotWithAlertTarget(string $userId, ?string $displayName): array
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->active()->line()->create([
            'user_id' => $user->id,
            'name' => 'AlertBot',
        ]);

        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งเตือน',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'TOK', 'chat_id' => '999'],
        ]);

        $profile = CustomerProfile::factory()->create([
            'channel_type' => 'line',
            'external_id' => $userId,
            'display_name' => $displayName,
        ]);
        $conversation = Conversation::factory()->line()->create([
            'bot_id' => $bot->id,
            'customer_profile_id' => $profile->id,
            'external_customer_id' => $userId,
            'channel_type' => 'line',
        ]);

        return [$bot, $conversation];
    }

    public function test_permanent_failure_alerts_owner_with_customer_name(): void
    {
        [$bot, $conversation] = $this->makeBotWithAlertTarget('U_secret_user_id', 'คุณลูกค้าชื่อเล่น');

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $job = new SendDelayedBubbleJob($bot, 'U_secret_user_id', 'Hello bubble 2', 2, 3);
        $job->failed(new \RuntimeException('LINE push quota exhausted'));

        // The alert names the customer — and never the LINE user id (the
        // owner cannot look a user id up in LINE OA).
        Http::assertSent(function ($request) {
            $text = json_decode((string) $request->body(), true)['text'] ?? '';

            return str_contains($request->url(), 'api.telegram.org')
                && str_contains($text, 'คุณลูกค้าชื่อเล่น')
                && ! str_contains($text, 'U_secret_user_id');
        });
    }

    public function test_permanent_failure_alert_falls_back_to_chat_number(): void
    {
        // No customer profile → the label is the chat number, still never
        // the LINE user id.
        [$bot, $conversation] = $this->makeBotWithAlertTarget('U_secret_user_id', null);
        $conversation->customer_profile_id = null;
        $conversation->save();

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $job = new SendDelayedBubbleJob($bot, 'U_secret_user_id', 'Hello bubble 2', 2, 3);
        $job->failed(new \RuntimeException('LINE push quota exhausted'));

        Http::assertSent(function ($request) use ($conversation) {
            $text = json_decode((string) $request->body(), true)['text'] ?? '';

            return str_contains($text, 'แชท #'.$conversation->id)
                && ! str_contains($text, 'U_secret_user_id');
        });
    }
}
