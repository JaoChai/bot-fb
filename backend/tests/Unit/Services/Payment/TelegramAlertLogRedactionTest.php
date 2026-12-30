<?php

namespace Tests\Unit\Services\Payment;

use App\Services\Payment\TelegramAlertBotService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * fix3 (2026-12-30) QA finding — criterion 5: the logs of
 * TelegramAlertBotService::call() and ::setWebhook() must not contain the
 * request URL, the bot token, or the raw exception message — only the method
 * name, the error type, and the HTTP status.
 *
 * The exception message CAN carry the full request URL (token included) —
 * measured by QA — so logging $e->getMessage() leaks the Telegram key.
 */
class TelegramAlertLogRedactionTest extends TestCase
{
    /**
     * Record every Log::warning call into $logged (by reference) so the
     * assertions below can inspect the exact context array.
     *
     * @param  array<int, array{0: string, 1: array<string, mixed>}>  $logged
     */
    private function captureWarnings(array &$logged): void
    {
        Log::shouldReceive('warning')
            ->atLeast()->once()
            ->withArgs(function ($message, $context) use (&$logged) {
                $logged[] = [$message, is_array($context) ? $context : []];

                return true;
            });
    }

    public function test_non_ok_response_log_has_no_body(): void
    {
        // Telegram answers 200 with ok:false — the only shape that reaches the
        // "non-OK response" log branch (a non-2xx status throws inside the
        // HTTP client before the branch is reached).
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => false,
                'error_code' => 400,
                'description' => 'Bad Request: can parse entities in message',
            ], 200),
        ]);

        $logged = [];
        $this->captureWarnings($logged);

        app(TelegramAlertBotService::class)->sendMessage('tg-token-SECRET', '999', 'hello');

        $branches = array_filter($logged, fn ($entry) => $entry[0] === 'Telegram alert API non-OK response');
        $this->assertNotEmpty($branches, 'The non-OK response branch must log a warning.');

        foreach ($branches as [$message, $context]) {
            $this->assertSame('sendMessage', $context['method'] ?? null);
            $this->assertSame(200, $context['status'] ?? null);
            $this->assertArrayNotHasKey('body', $context, 'The log must not carry the response body.');
            $this->assertStringNotContainsString('tg-token-SECRET', json_encode($context));
        }
    }

    public function test_call_exception_log_has_no_message_or_url(): void
    {
        Http::fake([
            'api.telegram.org/*' => function () {
                throw new ConnectionException('cURL error 7: Failed to connect to api.telegram.org port 443 — https://api.telegram.org/bot tg-token-SECRET/sendMessage');
            },
        ]);

        $logged = [];
        $this->captureWarnings($logged);

        app(TelegramAlertBotService::class)->sendMessage('tg-token-SECRET', '999', 'hello');

        $branches = array_filter($logged, fn ($entry) => $entry[0] === 'Telegram alert API call failed');
        $this->assertNotEmpty($branches, 'The call-failure branch must log a warning.');

        foreach ($branches as [$message, $context]) {
            $this->assertSame('sendMessage', $context['method'] ?? null);
            $this->assertSame(
                ConnectionException::class,
                $context['error'] ?? null,
                'The log must carry the error TYPE, not the raw message.'
            );
            $this->assertStringNotContainsString('tg-token-SECRET', json_encode($context));
            $this->assertStringNotContainsString('api.telegram.org', json_encode($context));
        }
    }

    public function test_set_webhook_exception_log_has_no_message_or_url(): void
    {
        Http::fake([
            'api.telegram.org/*' => function () {
                throw new ConnectionException('cURL error 7: Failed to connect to api.telegram.org port 443 — https://api.telegram.org/bot tg-token-SECRET/setWebhook');
            },
        ]);

        $logged = [];
        $this->captureWarnings($logged);

        app(TelegramAlertBotService::class)->setWebhook('tg-token-SECRET', 'https://example.com/hook', 'wh-secret');

        $branches = array_filter($logged, fn ($entry) => $entry[0] === 'Telegram alert setWebhook failed');
        $this->assertNotEmpty($branches, 'The setWebhook failure branch must log a warning.');

        foreach ($branches as [$message, $context]) {
            $this->assertSame(
                ConnectionException::class,
                $context['error'] ?? null,
                'The log must carry the error TYPE, not the raw message.'
            );
            $this->assertStringNotContainsString('tg-token-SECRET', json_encode($context));
            $this->assertStringNotContainsString('api.telegram.org', json_encode($context));
        }
    }

    // -------------------------------------------------------------------------
    // fix4 (2026-12-30) — criterion 4: when Telegram answers non-2xx, the HTTP
    // client's retry() exhausts its attempts and throws a RequestException, so
    // the failure lands in the "call failed" branch. That log must carry the
    // HTTP STATUS (method + type + status) — a non-2xx is otherwise indistinguishable
    // from a connection error, and the owner cannot tell a bad key (401) from
    // rate limiting (429). On the old head the branch logs only the type.
    // -------------------------------------------------------------------------

    public function test_call_non_2xx_log_has_method_type_and_status(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => false,
                'description' => 'Too Many Requests: retry after 42',
            ], 429),
        ]);

        $logged = [];
        $this->captureWarnings($logged);

        app(TelegramAlertBotService::class)->sendMessage('tg-token-SECRET', '999', 'hello');

        $branches = array_filter($logged, fn ($entry) => $entry[0] === 'Telegram alert API call failed');
        $this->assertNotEmpty($branches, 'A non-2xx response must hit the call-failure branch (retry throws).');

        foreach ($branches as [$message, $context]) {
            $this->assertSame('sendMessage', $context['method'] ?? null);
            $this->assertSame(429, $context['status'] ?? null, 'The log must carry the HTTP status code.');
            $this->assertSame(
                RequestException::class,
                $context['error'] ?? null,
                'The log must carry the error TYPE, not the raw message.'
            );
            $this->assertStringNotContainsString('tg-token-SECRET', json_encode($context));
            $this->assertStringNotContainsString('api.telegram.org', json_encode($context));
            $this->assertArrayNotHasKey('body', $context, 'The log must not carry the response body.');
        }
    }
}
