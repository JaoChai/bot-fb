<?php

namespace Tests\Unit\Services\Chat;

use App\Exceptions\LineDeliveryUnknownException;
use App\Exceptions\LINEException;
use App\Services\Chat\LineReplyAlertService;
use Illuminate\Http\Client\ConnectionException;
use Tests\TestCase;

/**
 * fix3 (2026-12-30) QA finding — criterion 4: the owner alert must use a
 * controlled Thai reason, never raw LINE / exception text. At minimum these
 * categories are distinct:
 *   - quota full (LINE 429)
 *   - unknown result (timeout / connection failure) — tells the owner to check
 *     the chat before replying again
 *   - LINE rejected with an HTTP status
 *   - anything else
 *
 * NOTE: this test targets the new reasonFor() API, so on the old head it fails
 * with "undefined method/class" (red). The symptom-level red for criterion 4
 * is LineReplyAlertContainerWiringTest (raw LINE text leaking into the alert).
 */
class LineReplyAlertReasonTest extends TestCase
{
    public function test_quota_full_maps_to_controlled_reason_without_raw_line_text(): void
    {
        $reason = LineReplyAlertService::reasonFor(
            new LINEException('Failed to send LINE push: You have reached your monthly limit.', 429)
        );

        $this->assertSame(LineReplyAlertService::REASON_QUOTA_FULL, $reason);
        $this->assertStringNotContainsString('You have reached your monthly limit', $reason);
    }

    public function test_line_rejection_maps_to_reason_with_status(): void
    {
        $reason = LineReplyAlertService::reasonFor(
            new LINEException('Failed to send LINE push: The request body has invalid characters.', 400)
        );

        $this->assertStringContainsString('400', $reason);
        $this->assertStringNotContainsString('invalid characters', $reason);
    }

    public function test_connection_failure_maps_to_unknown_reason(): void
    {
        $reason = LineReplyAlertService::reasonFor(
            new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds')
        );

        $this->assertSame(LineReplyAlertService::REASON_UNKNOWN, $reason);
    }

    public function test_unknown_delivery_result_maps_to_unknown_reason(): void
    {
        $reason = LineReplyAlertService::reasonFor(
            new LineDeliveryUnknownException('LINE reply result unknown (timeout)')
        );

        $this->assertSame(LineReplyAlertService::REASON_UNKNOWN, $reason);
    }

    public function test_other_errors_map_to_other_reason_without_raw_data(): void
    {
        $reason = LineReplyAlertService::reasonFor(
            new \RuntimeException('secret U_secret_line_user data leaked here')
        );

        $this->assertSame(LineReplyAlertService::REASON_OTHER, $reason);
        $this->assertStringNotContainsString('U_secret_line_user', $reason);
        $this->assertStringNotContainsString('leaked', $reason);
    }

    // -------------------------------------------------------------------------
    // fix4 (2026-12-30) — criterion 2: LINE 5xx must map to "unknown result",
    // NOT "rejected". LINE's own docs (developers.line.biz retrying-api-request)
    // say a 5xx may have been accepted, so the owner must be told to check the
    // chat before replying again — the same guidance as a timeout.
    // -------------------------------------------------------------------------

    public function test_line_5xx_maps_to_unknown_reason_not_rejected(): void
    {
        foreach ([500, 502, 503] as $status) {
            $reason = LineReplyAlertService::reasonFor(
                new LINEException('Failed to send LINE reply: Internal Server Error', $status)
            );

            $this->assertSame(
                LineReplyAlertService::REASON_UNKNOWN,
                $reason,
                "LINE {$status} may have been accepted — must map to unknown, not rejected."
            );
        }
    }

    // -------------------------------------------------------------------------
    // fix5 — criterion 3: the 429 reason is trimmed to "LINE ไม่รับข้อความ (429)
    // ส่วนใหญ่เกิดจากโควต้าเดือนนี้เต็ม" — the trailing "ข้อความนี้ส่งไม่ถึงลูกค้า"
    // is removed because the full-alert footer now carries the "did not reach /
    // check the chat first" guidance. On 565a0bf4 the reason still carries the
    // untrimmed trailing clause, so this fails with that symptom.
    // -------------------------------------------------------------------------

    public function test_quota_full_429_reason_is_trimmed(): void
    {
        $reason = LineReplyAlertService::reasonFor(
            new LINEException('Failed to send LINE push: You have reached your monthly limit.', 429)
        );

        $this->assertSame(
            'LINE ไม่รับข้อความ (429) ส่วนใหญ่เกิดจากโควต้าเดือนนี้เต็ม',
            $reason,
            'The 429 reason must be the trimmed quota-full phrase.'
        );
        $this->assertStringNotContainsString(
            'ส่งไม่ถึงลูกค้า',
            $reason,
            'The trailing "did not reach the customer" clause is removed (the footer carries it now).'
        );
    }
}
