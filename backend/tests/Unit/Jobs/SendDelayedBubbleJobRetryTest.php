<?php

namespace Tests\Unit\Jobs;

use App\Jobs\SendDelayedBubbleJob;
use App\Models\Bot;
use App\Models\User;
use App\Services\LINEService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * fix3 (2026-12-30) QA findings — criteria 1 and 2:
 *
 * - A bubble job must reuse the SAME X-Line-Retry-Key on every attempt. The
 *   queue worker releases the ORIGINAL payload back onto the queue, so a key
 *   generated inside handle() changes on every attempt — LINE then treats the
 *   retry as a brand-new message (duplicate on timeout) instead of
 *   deduplicating it.
 * - A retry of an already-accepted request gets 409 + x-line-accepted-request-id:
 *   the job must count that as delivered (no failure, no owner alert). A 409
 *   WITHOUT the header still counts as a failure.
 *
 * Each attempt is simulated the way the queue actually does it: serialize the
 * job once (the payload the queue stores), then unserialize a FRESH copy per
 * attempt — so any property mutated inside handle() is correctly lost.
 *
 * @see https://developers.line.biz/en/docs/messaging-api/retrying-api-request/
 */
class SendDelayedBubbleJobRetryTest extends TestCase
{
    use RefreshDatabase;

    private const LINE_USER = 'U_secret_line_user';

    private function persistedBot(): Bot
    {
        $user = User::factory()->owner()->create();

        return Bot::factory()->active()->line()->create([
            'user_id' => $user->id,
            'name' => 'RetryBot',
            'channel_access_token' => 'line-access-token',
        ]);
    }

    /**
     * Run two attempts against the same stored payload. Attempt 1 always gets
     * a 500 (so the job must fail and be retried); attempt 2 gets whatever
     * $secondResponse returns.
     *
     * @param  \Closure  $secondResponse  fn (\Illuminate\Http\Client\Request): \Illuminate\Http\Client\Response
     * @return array{keys: array<int, string|null>, threw: array{0: bool, 1: bool}}
     */
    private function runTwoAttempts(Bot $bot, \Closure $secondResponse): array
    {
        $job = new SendDelayedBubbleJob($bot, self::LINE_USER, 'Hello bubble 2', 2, 3);
        $payload = serialize($job);

        $keys = [];
        $attempts = 0;
        $threw = [false, false];

        Http::fake([
            'api.line.me/*' => function ($request) use (&$keys, &$attempts, $secondResponse) {
                $keys[] = $request->header('X-Line-Retry-Key')[0] ?? null;
                $attempts++;

                return $attempts === 1
                    ? Http::response(['message' => 'Internal Server Error'], 500)
                    : $secondResponse($request);
            },
        ]);

        foreach ([0, 1] as $i) {
            try {
                unserialize($payload)->handle(app(LINEService::class));
            } catch (\Throwable) {
                $threw[$i] = true;
            }
        }

        return ['keys' => $keys, 'threw' => $threw];
    }

    /**
     * Criterion 1: the same bubble job uses the same retry key every attempt,
     * and the key is a UUID.
     */
    public function test_retry_reuses_the_same_uuid_key(): void
    {
        $result = $this->runTwoAttempts($this->persistedBot(), function () {
            return Http::response([], 200);
        });

        $this->assertCount(2, $result['keys']);
        $this->assertSame(
            $result['keys'][0],
            $result['keys'][1],
            'Both attempts must send the SAME X-Line-Retry-Key (queue retries re-run the stored payload).'
        );
        $this->assertTrue(Str::isUuid($result['keys'][0]), 'The retry key must be a UUID.');
        $this->assertFalse($result['threw'][1], 'Attempt 2 (HTTP 200) must succeed.');
    }

    /**
     * Criterion 2: attempt 1 times out / 5xx, attempt 2 gets 409 WITH
     * x-line-accepted-request-id → the job counts it as delivered: no exception
     * and NO owner alert.
     */
    public function test_409_with_accepted_request_id_counts_as_delivered(): void
    {
        $result = $this->runTwoAttempts($this->persistedBot(), function () {
            return Http::response(['message' => 'Conflict'], 409, ['x-line-accepted-request-id' => 'req-123']);
        });

        $this->assertTrue($result['threw'][0], 'Attempt 1 (500) must fail.');
        $this->assertFalse(
            $result['threw'][1],
            'A 409 with x-line-accepted-request-id means the first attempt was already accepted — the job must NOT fail.'
        );
        $this->assertSame($result['keys'][0], $result['keys'][1]);

        // Delivered → the owner must NOT be alerted.
        $telegram = Http::recorded(fn ($request) => str_contains($request->url(), 'api.telegram.org'));
        $this->assertCount(0, $telegram);
    }

    /**
     * Criterion 2: a 409 WITHOUT x-line-accepted-request-id still counts as a
     * failure (the job throws), but the retry key is still reused.
     */
    public function test_409_without_header_counts_as_failure(): void
    {
        $result = $this->runTwoAttempts($this->persistedBot(), function () {
            return Http::response(['message' => 'Conflict'], 409);
        });

        $this->assertTrue($result['threw'][0], 'Attempt 1 (500) must fail.');
        $this->assertTrue($result['threw'][1], 'A 409 without x-line-accepted-request-id must fail.');
        $this->assertSame(
            $result['keys'][0],
            $result['keys'][1],
            'The retry key must still be reused even when the 409 counts as a failure.'
        );
    }

    /**
     * Criterion 1: a job queued by OLDER code (payload has no retry-key
     * property) must still work and reuse one key across attempts — a stable
     * derived key, because a randomly generated key would change every attempt.
     */
    public function test_old_queued_job_reuses_a_stable_derived_key(): void
    {
        $bot = $this->persistedBot();
        $job = new SendDelayedBubbleJob($bot, self::LINE_USER, 'Hello bubble 2', 2, 3);

        // Jobs queued before the retry-key property existed carry no key in
        // their payload. Simulate that by clearing the property when it exists.
        if (property_exists($job, 'pushRetryKey')) {
            $job->pushRetryKey = null;
        }

        $payload = serialize($job);

        $keys = [];
        $attempts = 0;

        Http::fake([
            'api.line.me/*' => function ($request) use (&$keys, &$attempts) {
                $keys[] = $request->header('X-Line-Retry-Key')[0] ?? null;
                $attempts++;

                return $attempts === 1
                    ? Http::response(['message' => 'Internal Server Error'], 500)
                    : Http::response([], 200);
            },
        ]);

        foreach ([0, 1] as $i) {
            try {
                unserialize($payload)->handle(app(LINEService::class));
            } catch (\Throwable) {
                // attempt 1 fails on the 500; attempt 2 succeeds.
            }
        }

        $this->assertCount(2, $keys);
        $this->assertSame(
            $keys[0],
            $keys[1],
            'An old-generation job must reuse the same (derived) key across attempts.'
        );
        $this->assertTrue(Str::isUuid($keys[0]), 'The derived retry key must be a UUID.');
    }
}
