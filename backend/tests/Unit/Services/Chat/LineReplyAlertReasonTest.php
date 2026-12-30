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
}
