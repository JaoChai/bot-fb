<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Conversation;
use App\Models\User;
use App\Services\RedisHealthGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Task 2 — LINE webhook กับ "วันหยุดทีมงาน" (โค้ดที่รันจริง: legacy processEvent / NonTextHandler
 * เพราะ pipeline flags ปิดเป็นค่าเริ่มต้น)
 *
 * สัญญา (ตามแผน Tech Lead + ค่าแนะนำที่เจ้านายยืนยัน):
 * - ข้อความวันหยุดส่ง 1 ครั้ง/คน/ช่วงวันหยุด (dedupe แบบ atomic ร่วมกันข้าม text/image/sticker)
 * - ลูกค้าใหม่ที่ยังไม่มี Conversation ก็ถูกกันส่งซ้ำ (dedupe อยู่ตารางแยก)
 * - รูป/สลิป/สติกเกอร์ยังบันทึกลง messages + broadcast เหมือนเดิม แต่ข้าม Vision/EasySlip/Sticker reply
 * - ส่ง LINE ล้มเหลว = ลบแถว dedupe ที่จองไว้ ข้อความถัดไปลองส่งใหม่ได้
 * - วันหยุดส่งข้อความ 1 ครั้งแม้ห้องอยู่โหมด handover; นอกเวลาปกติยังข้าม handover เหมือนเดิม
 * - message ว่าง = เงียบ ไม่ส่ง ไม่จองแถว dedupe
 */
class LineHolidayWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Bot $bot;

    protected string $channelSecret = 'test_channel_secret_12345';

    /** จำนวนข้อความวันหยุดที่ยิงออก LINE reply/push จริง (จับจาก HTTP fake) */
    protected array $lineReplies = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->owner()->create();
        $this->bot = Bot::factory()->create([
            'user_id' => $this->user->id,
            'channel_type' => 'line',
            'status' => 'active',
            'channel_secret' => $this->channelSecret,
            'channel_access_token' => 'test_access_token',
            'webhook_url' => config('app.url').'/api/webhook/test_webhook_token_holiday',
        ]);

        DB::table('bot_settings')->insert([
            'bot_id' => $this->bot->id,
            'follow_up_enabled' => true,
            'follow_up_mode' => 'approve',
            'follow_up_started_at' => '2026-10-17 10:00:00',
            'follow_up_activation_message_id' => 0,
            'follow_up_activated_at' => '2026-10-17 10:00:00',
            'response_hours_enabled' => true,
            'response_hours' => json_encode([
                'mon' => [['start' => '09:00', 'end' => '18:00']],
                'tue' => [['start' => '09:00', 'end' => '18:00']],
                'wed' => [['start' => '09:00', 'end' => '18:00']],
                'thu' => [['start' => '09:00', 'end' => '18:00']],
                'fri' => [['start' => '09:00', 'end' => '18:00']],
                'sat' => [['start' => '09:00', 'end' => '18:00']],
                'sun' => [['start' => '09:00', 'end' => '18:00']],
            ], JSON_UNESCAPED_UNICODE),
            'response_hours_timezone' => 'Asia/Bangkok',
            'offline_message' => null,
            'created_at' => '2026-12-20 10:00:00',
            'updated_at' => '2026-12-20 10:00:00',
        ]);

        // เทสต์ต้องการให้ webhook job รัน inline (QUEUE_CONNECTION=sync):
        // QueueRouter::connection() จะเปลี่ยนไป 'database' เมื่อ RedisHealthGate คิดว่า Redis ลง
        // จึง bind stub ที่รายงานว่า Redis ขึ้น เพื่อให้ dispatch ใช้ default connection = sync
        $this->app->instance(RedisHealthGate::class, new class extends RedisHealthGate
        {
            public function isRedisUp(): bool
            {
                return true;
            }
        });
    }

    protected function generateSignature(string $body): string
    {
        return base64_encode(hash_hmac('sha256', $body, $this->channelSecret, true));
    }

    /** วันหยุดช่วงที่ครอบคลุม "วันนี้" เสมอ (เทสรันเวลาจริง) */
    private function addHolidayCoveringNow(?string $message = 'วันนี้ทีมงานหยุด จะกลับมาตอบใหม่วันถัดไปครับ'): int
    {
        $today = now('Asia/Bangkok')->format('Y-m-d');

        return (int) DB::table('bot_holidays')->insertGetId([
            'bot_id' => $this->bot->id,
            'name' => 'วันหยุดทดสอบ',
            'start_date' => now('Asia/Bangkok')->subDay()->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->addDays(3)->format('Y-m-d'),
            'message' => $message,
            'created_at' => $today.' 10:00:00',
            'updated_at' => $today.' 10:00:00',
        ]);
    }

    /** เปิด HTTP fake: จับข้อความ reply/push ออก LINE; รูป LINE content คืนไบต์ปลอม */
    private function fakeLineHttp(?bool &$failNextSend = null): void
    {
        $replies = &$this->lineReplies;
        $fail = &$failNextSend;

        Http::fake(function ($request) use (&$replies, &$fail) {
            $url = (string) $request->url();

            if (str_contains($url, '/bot/message/reply') || str_contains($url, '/bot/message/push')) {
                if ($fail === true) {
                    $fail = false;

                    return Http::response(['message' => 'Temporary failure'], 500);
                }

                $replies[] = $request->data();

                return Http::response(['sentMessage' => ['id' => 'ch_fake']], 200);
            }

            if (preg_match('#/bot/message/[^/]+/content#', $url)) {
                return Http::response('fake-image-bytes', 200, ['Content-Type' => 'image/jpeg']);
            }

            return Http::response([], 200);
        });
    }

    private function postTextWebhook(string $userId, string $text = 'สวัสดีครับ', string $replyToken = 'token_123'): void
    {
        $body = json_encode([
            'destination' => 'U1234567890',
            'events' => [
                [
                    'type' => 'message',
                    'replyToken' => $replyToken,
                    'source' => ['type' => 'user', 'userId' => $userId],
                    'message' => ['id' => 'msg_'.uniqid(), 'type' => 'text', 'text' => $text],
                ],
            ],
        ]);

        $this->postJson('/api/webhook/test_webhook_token_holiday', json_decode($body, true), [
            'X-Line-Signature' => $this->generateSignature($body),
        ])->assertStatus(200);
    }

    private function postImageWebhook(string $userId): void
    {
        $body = json_encode([
            'destination' => 'U1234567890',
            'events' => [
                [
                    'type' => 'message',
                    'replyToken' => 'token_img_'.uniqid(),
                    'source' => ['type' => 'user', 'userId' => $userId],
                    'message' => ['id' => 'img_'.uniqid(), 'type' => 'image'],
                ],
            ],
        ]);

        $this->postJson('/api/webhook/test_webhook_token_holiday', json_decode($body, true), [
            'X-Line-Signature' => $this->generateSignature($body),
        ])->assertStatus(200);
    }

    private function postStickerWebhook(string $userId): void
    {
        $body = json_encode([
            'destination' => 'U1234567890',
            'events' => [
                [
                    'type' => 'message',
                    'replyToken' => 'token_stk_'.uniqid(),
                    'source' => ['type' => 'user', 'userId' => $userId],
                    'message' => ['id' => 'stk_'.uniqid(), 'type' => 'sticker', 'packageId' => '1', 'stickerId' => '1'],
                ],
            ],
        ]);

        $this->postJson('/api/webhook/test_webhook_token_holiday', json_decode($body, true), [
            'X-Line-Signature' => $this->generateSignature($body),
        ])->assertStatus(200);
    }

    #[Test]
    public function test_new_customer_without_conversation_receives_holiday_message_once_across_multiple_texts(): void
    {
        $failNext = false;
        $this->fakeLineHttp($failNext);
        $holidayId = $this->addHolidayCoveringNow();
        $userId = 'U_new_customer_holiday';

        $this->postTextWebhook($userId, 'สอบถามราคาครับ');
        $this->postTextWebhook($userId, 'สอบถามราคาอีกครั้งครับ');

        $this->assertCount(1, $this->lineReplies, 'ลูกค้าใหม่พิมพ์ 2 ครั้ง ต้องได้ข้อความวันหยุดแค่ 1 ครั้ง');
        $this->assertSame('วันนี้ทีมงานหยุด จะกลับมาตอบใหม่วันถัดไปครับ', $this->lineReplies[0]['messages'][0]['text']);
        $this->assertSame(1, DB::table('bot_holiday_notifications')->where('bot_holiday_id', $holidayId)->count());
        $this->assertSame(
            $userId,
            DB::table('bot_holiday_notifications')->where('bot_holiday_id', $holidayId)->value('external_customer_id'),
        );
    }

    #[Test]
    public function test_dedupe_is_shared_across_text_image_and_sticker_in_same_holiday(): void
    {
        $failNext = false;
        $this->fakeLineHttp($failNext);
        $this->addHolidayCoveringNow();
        $userId = 'U_multi_types';

        $this->postTextWebhook($userId);
        $this->postImageWebhook($userId);
        $this->postStickerWebhook($userId);

        $this->assertCount(1, $this->lineReplies, 'text+image+sticker ต้องรวมกันส่งข้อความวันหยุดแค่ 1 ครั้ง');

        // รูปและสติกเกอร์ยังถูกบันทึกลง messages (กันสลิปหาย) — messages อ้างผ่าน conversation_id
        $saved = DB::table('messages')
            ->whereIn('conversation_id', fn ($q) => $q->select('id')->from('conversations')->where('bot_id', $this->bot->id))
            ->where('sender', 'user')
            ->whereIn('type', ['image', 'sticker'])
            ->count();
        $this->assertGreaterThanOrEqual(2, $saved, 'รูปและสติกเกอร์ต้องถูกบันทึกลง messages ไม่หาย');

        $this->assertSame(1, DB::table('bot_holiday_notifications')->count());
    }

    #[Test]
    public function test_different_holiday_period_sends_new_holiday_message_once(): void
    {
        $failNext = false;
        $this->fakeLineHttp($failNext);
        $userId = 'U_two_periods';

        // ช่วงเก่าจบไปแล้ว (มีแถวแจ้งเตือนค้างของช่วงเก่า) + ช่วงใหม่ครอบคลุมวันนี้
        $today = now('Asia/Bangkok')->format('Y-m-d');
        $oldId = (int) DB::table('bot_holidays')->insertGetId([
            'bot_id' => $this->bot->id,
            'name' => 'วันหยุดรอบก่อน',
            'start_date' => now('Asia/Bangkok')->subDays(10)->format('Y-m-d'),
            'end_date' => now('Asia/Bangkok')->subDays(8)->format('Y-m-d'),
            'message' => 'ข้อความช่วงเก่า',
            'created_at' => $today.' 10:00:00',
            'updated_at' => $today.' 10:00:00',
        ]);
        DB::table('bot_holiday_notifications')->insert([
            'bot_holiday_id' => $oldId,
            'bot_id' => $this->bot->id,
            'channel_type' => 'line',
            'external_customer_id' => $userId,
            'conversation_id' => null,
            'notified_at' => now(),
        ]);

        $newId = $this->addHolidayCoveringNow('ข้อความช่วงใหม่');

        $this->postTextWebhook($userId);

        $this->assertCount(1, $this->lineReplies);
        $this->assertSame('ข้อความช่วงใหม่', $this->lineReplies[0]['messages'][0]['text'], 'ช่วงวันหยุดใหม่ต้องส่งข้อความของช่วงใหม่');
        $this->assertSame(1, DB::table('bot_holiday_notifications')->where('bot_holiday_id', $newId)->count());
        $this->assertSame(2, DB::table('bot_holiday_notifications')->count(), 'แถวเก่าคงอยู่ + แถวใหม่ของช่วงใหม่');
    }

    #[Test]
    public function test_failed_line_send_releases_dedupe_slot_so_next_message_retries(): void
    {
        $failNext = true;
        $this->fakeLineHttp($failNext);
        $holidayId = $this->addHolidayCoveringNow();
        $userId = 'U_send_failure';

        // ครั้งแรก: LINE API ล้มเหลว → ต้องคืนแถว dedupe
        $this->postTextWebhook($userId);
        $this->assertCount(0, $this->lineReplies, 'ส่งล้มเหลว = ไม่นับเป็นการส่งสำเร็จ');
        $this->assertSame(0, DB::table('bot_holiday_notifications')->where('bot_holiday_id', $holidayId)->count(), 'ส่งล้มต้องลบแถวจองคืน');

        // ครั้งที่สอง: LINE ปกติ → ส่งได้ 1 ครั้ง
        $this->postTextWebhook($userId);
        $this->assertCount(1, $this->lineReplies);
        $this->assertSame(1, DB::table('bot_holiday_notifications')->where('bot_holiday_id', $holidayId)->count());
    }

    #[Test]
    public function test_silent_holiday_with_null_message_sends_nothing_and_writes_no_dedupe_row(): void
    {
        $failNext = false;
        $this->fakeLineHttp($failNext);
        $this->addHolidayCoveringNow(message: null);
        $userId = 'U_silent_holiday';

        $this->postTextWebhook($userId);

        $this->assertCount(0, $this->lineReplies);
        $this->assertSame(0, DB::table('bot_holiday_notifications')->count());
    }

    #[Test]
    public function test_holiday_sends_once_even_for_handover_conversation(): void
    {
        $failNext = false;
        $this->fakeLineHttp($failNext);
        $this->addHolidayCoveringNow();
        $userId = 'U_handover_holiday';

        Conversation::factory()->line()->handover()->create([
            'bot_id' => $this->bot->id,
            'external_customer_id' => $userId,
            'status' => 'handover',
        ]);

        $this->postTextWebhook($userId);

        $this->assertCount(1, $this->lineReplies, 'วันหยุด: ห้อง handover ก็ได้รับข้อความวันหยุด 1 ครั้ง (ค่าแนะนำที่เจ้านายยืนยัน)');
    }

    #[Test]
    public function test_regular_outside_hours_still_skips_handover_conversation(): void
    {
        $failNext = false;
        $this->fakeLineHttp($failNext);
        $userId = 'U_handover_outside_hours';

        Conversation::factory()->line()->handover()->create([
            'bot_id' => $this->bot->id,
            'external_customer_id' => $userId,
            'status' => 'handover',
        ]);

        // ไม่มีวันหยุด + slot วันนี้เป็น 00:00-00:00 = นอกเวลาทำการทั้งวัน → ห้อง handover ยังถูกข้าม
        DB::table('bot_settings')->where('bot_id', $this->bot->id)->update([
            'response_hours' => json_encode([
                'mon' => [['start' => '00:00', 'end' => '00:00']],
                'tue' => [['start' => '00:00', 'end' => '00:00']],
                'wed' => [['start' => '00:00', 'end' => '00:00']],
                'thu' => [['start' => '00:00', 'end' => '00:00']],
                'fri' => [['start' => '00:00', 'end' => '00:00']],
                'sat' => [['start' => '00:00', 'end' => '00:00']],
                'sun' => [['start' => '00:00', 'end' => '00:00']],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $this->postTextWebhook($userId);

        $this->assertCount(0, $this->lineReplies, 'นอกเวลาปกติ: ห้อง handover ยังถูกข้ามเหมือนเดิม');
    }
}
