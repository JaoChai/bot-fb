<?php

namespace Tests\Unit\Jobs;

use App\Jobs\SendDelayedBubbleJob;
use App\Models\Bot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * fix5 (2026-12-30) QA round-2 finding 1: two DIFFERENT legacy queue jobs that
 * carry the SAME message must NOT collapse into a single LINE delivery.
 *
 * The old derivedRetryKey() built the retry key from bot|user|bubble|content,
 * so two separate jobs with identical content shared one key. LINE then
 * deduplicated the second job (409 + x-line-accepted-request-id) and the job
 * counted it as delivered — the customer silently received only ONE message.
 *
 * This test drives the REAL database queue and the REAL Laravel worker (it does
 * NOT call handle() directly): job A fails once and is retried, job B is a
 * distinct job with the same content. LINE remembers the keys it accepted and
 * answers 409 + accepted header on a repeat. The customer must receive BOTH
 * messages (no missing, no extra) and A's retry must reuse A's key.
 *
 * On 565a0bf4 the legacy path derives the key from the content, so all three
 * requests share one key: the customer gets 1 message and a 409 dedupe appears
 * — the assertions below fail with exactly that symptom.
 *
 * @see https://developers.line.biz/en/docs/messaging-api/retrying-api-request/
 */
class SendDelayedBubbleJobQueueWorkerTest extends TestCase
{
    use RefreshDatabase;

    private const LINE_USER = 'U_secret_line_user';

    private const CONTENT = 'Hello bubble 2';

    protected function setUp(): void
    {
        parent::setUp();

        // phpunit default is "sync"; the brief requires the real database queue.
        config(['queue.default' => 'database']);
    }

    private function persistedBot(): Bot
    {
        $user = User::factory()->owner()->create();

        return Bot::factory()->active()->line()->create([
            'user_id' => $user->id,
            'name' => 'QueueWorkerBot',
            'channel_access_token' => 'line-access-token',
        ]);
    }

    /**
     * Push a LEGACY job (payload carries no pushRetryKey) onto the database
     * queue through the real Bus dispatcher.
     */
    private function pushLegacyJob(Bot $bot): void
    {
        $job = new SendDelayedBubbleJob($bot, self::LINE_USER, self::CONTENT, 2, 3);
        $job->pushRetryKey = null; // jobs queued before the property existed
        dispatch($job)->onConnection('database')->onQueue('default');
    }

    /**
     * Run the real worker for exactly one job. The container registers a fully
     * built Worker singleton ("queue.worker") — the same one `queue:work` uses.
     */
    private function runWorker(): void
    {
        $worker = app('queue.worker');
        $worker->runNextJob('database', 'default', new WorkerOptions('default', 0, 128, 60, 0, 0));
    }

    public function test_distinct_legacy_jobs_with_same_content_both_deliver(): void
    {
        $bot = $this->persistedBot();

        $requests = [];   // ['key' => ?string, 'status' => int]
        $acceptedKeys = [];
        $first = true;

        Http::fake([
            'api.line.me/*' => function ($request) use (&$requests, &$acceptedKeys, &$first) {
                $key = $request->header('X-Line-Retry-Key')[0] ?? null;

                // The first LINE request (job A attempt 1) fails so A is retried.
                if ($first) {
                    $first = false;
                    $requests[] = ['key' => $key, 'status' => 500];

                    return Http::response(['message' => 'Internal Server Error'], 500);
                }

                // A key LINE already accepted → 409 + accepted header (dedupe).
                if (in_array($key, $acceptedKeys, true)) {
                    $requests[] = ['key' => $key, 'status' => 409];

                    return Http::response(['message' => 'Conflict'], 409, ['x-line-accepted-request-id' => 'req-dup']);
                }

                $acceptedKeys[] = $key;
                $requests[] = ['key' => $key, 'status' => 200];

                return Http::response([], 200);
            },
        ]);

        // Two DISTINCT legacy jobs, SAME content.
        $this->pushLegacyJob($bot);
        $this->pushLegacyJob($bot);

        // Attempt 1: job A pops first (oldest id), gets the 500, and is released
        // with its 2s backoff. Make the released retry available immediately so
        // the test does not sleep — test infrastructure, not part of the bug.
        $this->runWorker();
        DB::table('jobs')->update(['available_at' => now()->getTimestamp()]);

        // Job B, then A's retry.
        $this->runWorker();
        $this->runWorker();

        $statuses = array_column($requests, 'status');
        $keys = array_column($requests, 'key');

        // Three LINE requests total: A attempt 1, B, A retry.
        $this->assertCount(3, $requests, 'A fail + A retry + B = 3 LINE requests.');

        // The customer must receive BOTH messages: exactly two NEW deliveries
        // (HTTP 200). A 409-accepted is a dedupe, NOT a new message to the
        // customer — on 565a0bf4 only one 200 arrives and a 409 appears.
        $this->assertSame(
            2,
            count(array_filter($statuses, fn ($s) => $s === 200)),
            'Both messages must be delivered (two fresh 200s); a 409 dedupe means a job was swallowed.'
        );
        $this->assertSame(
            0,
            count(array_filter($statuses, fn ($s) => $s === 409)),
            'Distinct jobs must not collapse: no 409 dedupe may occur.'
        );

        // Two distinct keys: A's retry reuses A's key (seen twice), B has its
        // own. On 565a0bf4 every request shares the content-derived key (one
        // distinct key, seen three times).
        $this->assertCount(2, array_unique($keys), 'A and B must use different retry keys.');
        $frequencies = array_count_values($keys);
        sort($frequencies);
        $this->assertSame(
            [1, 2],
            array_values($frequencies),
            'One key must appear twice (the same job retry) and one once (the other job).'
        );

        // Both jobs succeeded → nobody is alerted, and the queue drains.
        $telegram = Http::recorded(fn ($request) => str_contains($request->url(), 'api.telegram.org'));
        $this->assertCount(0, $telegram, 'Delivered jobs must not alert the owner.');
        $this->assertSame(0, DB::table('jobs')->count(), 'The queue must drain.');
    }
}
