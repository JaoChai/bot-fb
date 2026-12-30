<?php

namespace Tests\Unit\Services\Chat;

use App\Exceptions\LINEException;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\User;
use App\Services\Chat\LineReplyAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * fix5 (2026-12-30) QA round-2 finding 2: the owner alert must not contradict
 * itself. On 565a0bf4 notifyLineUndelivered() hard-coded the header
 * "LINE ข้อความถึงลูกค้าไม่สำเร็จ" and the footer "กรุณาตอบลูกค้าผ่าน LINE OA
 * เอง" for EVERY reason — so the unknown-result alert (timeout / 5xx) told the
 * owner the send failed and to reply themselves, even though the message may
 * have been delivered (replying again would duplicate it).
 *
 * These tests compare the FULL Telegram text verbatim for all four reasons and
 * count the requests (exactly one per event). On 565a0bf4 the unknown alert has
 * the wrong header/footer and the 429 reason is not trimmed — they fail.
 */
class LineReplyAlertTextTest extends TestCase
{
    use RefreshDatabase;

    private const LINE_USER = 'U_secret_line_user';

    private const CUSTOMER_NAME = 'คุณสมชาย';

    private const BOT_NAME = 'AlertBot';

    private const FOOTER = 'เปิดแชทใน LINE OA ดูก่อน ถ้าลูกค้ายังไม่ได้คำตอบครบ ค่อยตอบเอง';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Cache::flush();
    }

    /**
     * A bot with an enabled telegram plugin and a conversation whose customer
     * profile carries a display name (the owner-facing room label).
     */
    private function makeBotWithAlertTarget(): array
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->active()->line()->create([
            'user_id' => $user->id,
            'name' => self::BOT_NAME,
        ]);
        $bot->forceFill([
            'channel_access_token' => 'line-access-token',
            'channel_secret' => 'line-channel-secret',
        ])->save();

        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งเตือน',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'tg-token', 'chat_id' => '-100999'],
        ]);

        $profile = CustomerProfile::factory()->create([
            'channel_type' => 'line',
            'external_id' => self::LINE_USER,
            'display_name' => self::CUSTOMER_NAME,
        ]);
        $conversation = Conversation::factory()->line()->create([
            'bot_id' => $bot->id,
            'customer_profile_id' => $profile->id,
            'external_customer_id' => self::LINE_USER,
            'channel_type' => 'line',
            'status' => 'active',
            'is_handover' => false,
            'last_message_at' => now(),
        ]);

        return [$bot, $conversation];
    }

    /**
     * Trigger the alert through the REAL services (no telegram mock) and assert
     * the FULL recorded Telegram text equals $expected, exactly one request.
     */
    private function assertFullAlertText(string $expected): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        [$bot, $conversation] = $this->makeBotWithAlertTarget();
        $alerts = app(LineReplyAlertService::class);

        // The reason is decided by the caller via reasonFor(); here we exercise
        // the assembly by passing the same reason the failure path would.
        $alerts->notifyUndelivered($bot, $conversation, self::LINE_USER, $this->reasonUnderTest);

        $telegram = Http::recorded(fn ($request) => str_contains($request->url(), 'api.telegram.org'));
        $this->assertCount(1, $telegram, 'Exactly one Telegram alert per failure event.');

        $text = json_decode((string) $telegram[0][0]->body(), true)['text'] ?? '';
        $this->assertSame($expected, $text, 'The full alert text must match verbatim.');
    }

    private string $reasonUnderTest;

    public function test_unknown_result_alert_header_and_footer_do_not_invite_a_duplicate_reply(): void
    {
        // timeout / connection failure → unknown result.
        $this->reasonUnderTest = LineReplyAlertService::reasonFor(
            new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds')
        );

        $expected = '🚨 <b>LINE ไม่รู้ว่าข้อความถึงลูกค้าหรือไม่</b> ('.self::BOT_NAME.")\n"
            .'ห้อง: '.self::CUSTOMER_NAME."\n"
            .'เหตุผล: '.LineReplyAlertService::REASON_UNKNOWN."\n"
            .self::FOOTER;

        $this->assertFullAlertText($expected);
    }

    public function test_quota_full_alert_uses_trimmed_reason_and_original_header(): void
    {
        $this->reasonUnderTest = LineReplyAlertService::reasonFor(
            new LINEException('You have reached your monthly limit.', 429)
        );

        $expected = '🚨 <b>LINE ข้อความถึงลูกค้าไม่สำเร็จ</b> ('.self::BOT_NAME.")\n"
            .'ห้อง: '.self::CUSTOMER_NAME."\n"
            .'เหตุผล: LINE ไม่รับข้อความ (429) ส่วนใหญ่เกิดจากโควต้าเดือนนี้เต็ม'."\n"
            .self::FOOTER;

        $this->assertFullAlertText($expected);
    }

    public function test_rejected_alert_keeps_original_header_and_status_reason(): void
    {
        $this->reasonUnderTest = LineReplyAlertService::reasonFor(
            new LINEException('Bad Request', 400)
        );

        $expected = '🚨 <b>LINE ข้อความถึงลูกค้าไม่สำเร็จ</b> ('.self::BOT_NAME.")\n"
            .'ห้อง: '.self::CUSTOMER_NAME."\n"
            .'เหตุผล: LINE ปฏิเสธการส่ง (HTTP 400)'."\n"
            .self::FOOTER;

        $this->assertFullAlertText($expected);
    }

    public function test_other_alert_keeps_original_header_and_footer(): void
    {
        $this->reasonUnderTest = LineReplyAlertService::reasonFor(
            new \RuntimeException('something else')
        );

        $expected = '🚨 <b>LINE ข้อความถึงลูกค้าไม่สำเร็จ</b> ('.self::BOT_NAME.")\n"
            .'ห้อง: '.self::CUSTOMER_NAME."\n"
            .'เหตุผล: '.LineReplyAlertService::REASON_OTHER."\n"
            .self::FOOTER;

        $this->assertFullAlertText($expected);
    }
}
