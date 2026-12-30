<?php

namespace Tests\Unit\Jobs;

use App\Jobs\ProcessAggregatedMessages;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AIService;
use App\Services\Chat\AggregatedMessageDeliveryService;
use App\Services\ConversationResponseLease;
use App\Services\MessageAggregationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * The aggregation job must carry the triggering message's reply token from
 * the webhook dispatch point all the way to delivery — and old queued jobs
 * (payloads serialized before the deploy, without a token) must keep working
 * with the legacy push path.
 */
class ProcessAggregatedMessagesReplyTokenTest extends TestCase
{
    use RefreshDatabase;

    protected Bot $bot;

    protected Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Cache::flush();

        $this->bot = Bot::factory()->active()->line()->create();
        $this->conversation = Conversation::factory()->line()->create([
            'bot_id' => $this->bot->id,
            'external_customer_id' => 'U_test',
            'is_handover' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function userMessage(string $content): Message
    {
        return Message::factory()->fromUser()->create([
            'conversation_id' => $this->conversation->id,
            'content' => $content,
        ]);
    }

    private function startGroup(Message $message): array
    {
        $group = app(MessageAggregationService::class)
            ->startOrContinueAggregation($this->conversation, $message, 1500);

        $this->assertNotNull($group, 'aggregation accepted the message');

        return $group;
    }

    private function aiReplyingOnce(): AIService&Mockery\MockInterface
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('generateResponse')->once()->andReturn([
            'content' => 'Bot reply',
            'model' => 'test/model',
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            'cost' => 0.001,
            'rag_metadata' => [],
            'order_payload' => null,
        ]);

        return $ai;
    }

    public function test_constructor_stores_reply_token(): void
    {
        $job = new ProcessAggregatedMessages($this->bot, $this->conversation, 'g1', 'U_test', 1500, 'rt_x');

        $this->assertSame('rt_x', $job->replyToken);
        $this->assertSame(1500, $job->intendedDebounceMs);
    }

    public function test_old_payload_without_reply_token_key_unserializes_and_still_delivers(): void
    {
        $group = $this->startGroup($this->userMessage('hello'));

        // A job queued by the pre-deploy build (df3c6a08) has NO replyToken
        // property at all — its serialized payload simply lacks the key.
        // Reproduce that exact payload: build the job, drop the property so
        // serialize() omits it (uninitialized typed properties are skipped),
        // then round-trip through a REAL serialize/unserialize.
        $job = new ProcessAggregatedMessages($this->bot, $this->conversation, $group['group_id'], 'U_test', 1500, 'rt_gone');
        unset($job->replyToken);

        $payload = serialize($job);
        $this->assertStringNotContainsString('replyToken', $payload, 'the old-shape payload must not carry the token key');

        $restored = unserialize($payload);

        // On the buggy build (replyToken declared as a constructor-promoted
        // property) this access throws "Error: Typed property ...::$replyToken
        // must not be accessed before initialization" — the real production
        // symptom: the job dies AFTER the reply row was saved, the customer
        // gets nothing and no alert goes out (handle() catches \Exception
        // only, so the Error escapes unalerted).
        $this->assertNull($restored->replyToken);

        // The restored old-shape job must still deliver — via the legacy push
        // path (null token), exactly like a df3c6a08-queued job would.
        // NOTE: unserialize() recreates the bot/conversation as NEW model
        // instances, so match by TYPE (not the setUp instances) and pin the
        // two arguments that prove the contract: the LINE user id and the
        // null reply token (legacy push path).
        $delivery = Mockery::mock(AggregatedMessageDeliveryService::class);
        $delivery->shouldReceive('deliver')->once()
            ->with(
                Mockery::type(Bot::class),
                Mockery::type(Conversation::class),
                Mockery::type(Message::class),
                'U_test',
                null,
            );

        $restored->handle(app(MessageAggregationService::class), $this->aiReplyingOnce(), $delivery);
    }

    public function test_job_passes_reply_token_to_delivery(): void
    {
        $group = $this->startGroup($this->userMessage('hello'));

        $delivery = Mockery::mock(AggregatedMessageDeliveryService::class);
        $delivery->shouldReceive('deliver')->once()
            ->with($this->bot, $this->conversation, Mockery::type(Message::class), 'U_test', 'rt_x');

        $job = new ProcessAggregatedMessages($this->bot, $this->conversation, $group['group_id'], 'U_test', 1500, 'rt_x');
        $job->handle(app(MessageAggregationService::class), $this->aiReplyingOnce(), $delivery);
    }

    public function test_job_without_token_delivers_with_null(): void
    {
        $group = $this->startGroup($this->userMessage('hello'));

        $delivery = Mockery::mock(AggregatedMessageDeliveryService::class);
        $delivery->shouldReceive('deliver')->once()
            ->with($this->bot, $this->conversation, Mockery::type(Message::class), 'U_test', null);

        $job = new ProcessAggregatedMessages($this->bot, $this->conversation, $group['group_id'], 'U_test');
        $job->handle(app(MessageAggregationService::class), $this->aiReplyingOnce(), $delivery);
    }

    public function test_lease_redispatch_preserves_reply_token(): void
    {
        Queue::fake();

        $group = $this->startGroup($this->userMessage('hello'));

        $leases = Mockery::mock(ConversationResponseLease::class);
        $leases->shouldReceive('acquire')->once()->andReturn(null);
        $leases->shouldReceive('secondsRemaining')->once()->andReturn(200);

        $job = new ProcessAggregatedMessages($this->bot, $this->conversation, $group['group_id'], 'U_test', 1500, 'rt_x');
        $job->handle(
            app(MessageAggregationService::class),
            Mockery::mock(AIService::class)->shouldIgnoreMissing(),
            Mockery::mock(AggregatedMessageDeliveryService::class),
            $leases
        );

        Queue::assertPushed(ProcessAggregatedMessages::class, function ($pushed) use ($group) {
            return $pushed->replyToken === 'rt_x'
                && $pushed->groupId === $group['group_id']
                && $pushed->leaseWaitAttempts === 1;
        });
    }
}
