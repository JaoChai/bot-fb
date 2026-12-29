<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\SlipVerification;
use App\Models\User;
use App\Services\Payment\OrderReconstruction;
use App\Services\Payment\SlipVerificationResult;
use App\Services\Payment\SlipVerificationService;
use App\Services\Payment\TelegramAlertBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SlipVerificationAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_sends_telegram_alert_with_fail_reason(): void
    {
        $user = User::factory()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);
        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งออเดอร์',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'tg-token', 'chat_id' => '-100123'],
        ]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: false, failReason: 'amount_mismatch',
            amount: 1000.0, transRef: 'TR1', expectedAmount: 1500.0,
        );

        app(SlipVerificationService::class)->notifyAdmin($bot->fresh(), null, $result);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api.telegram.org/bottg-token/sendMessage')
                && str_contains($request['text'], '⚠️ <b>ระบบตรวจสลิปไม่ได้ — รบกวนตรวจมือ</b>')
                && str_contains($request['text'], '<b>ยอดไม่ตรงกับออเดอร์</b>')
                && str_contains($request['text'], '<code>1,000</code>')
                && str_contains($request['text'], '<code>1,500</code>');
        });
    }

    public function test_alert_uses_conversation_current_flow_over_bot_default_flow(): void
    {
        $user = User::factory()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);

        // Bot's default flow has NO telegram plugin.
        $defaultFlow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $defaultFlow->id]);

        // Conversation's current flow (a different flow) has the enabled telegram plugin.
        $currentFlow = Flow::factory()->create(['bot_id' => $bot->id]);
        FlowPlugin::create([
            'flow_id' => $currentFlow->id,
            'type' => 'telegram',
            'name' => 'แจ้งออเดอร์',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'tg-token-2', 'chat_id' => '-100456'],
        ]);

        $profile = CustomerProfile::factory()->create(['display_name' => 'สมชาย']);
        $conversation = Conversation::factory()->create([
            'bot_id' => $bot->id,
            'customer_profile_id' => $profile->id,
            'current_flow_id' => $currentFlow->id,
        ]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: false, failReason: 'no_pending_order',
            transRef: 'TR2',
        );

        app(SlipVerificationService::class)->notifyAdmin($bot->fresh(), $conversation, $result);

        Http::assertSent(function ($request) use ($conversation) {
            return str_contains($request->url(), 'api.telegram.org/bottg-token-2/sendMessage')
                && str_contains($request['text'], '⚠️ <b>ระบบตรวจสลิปไม่ได้ — รบกวนตรวจมือ</b>')
                && str_contains($request['text'], "👤 สมชาย · แชท #{$conversation->id}")
                && str_contains($request['text'], '<b>ไม่พบออเดอร์ค้างชำระในบทสนทนา</b>');
        });
    }

    public function test_no_telegram_plugin_does_not_throw(): void
    {
        $bot = Bot::factory()->create();
        Http::fake();

        app(SlipVerificationService::class)->notifyAdmin($bot, null, new SlipVerificationResult(
            isSlip: true, passed: false, failReason: 'fake',
        ));

        Http::assertNothingSent();
        $this->addToAssertionCount(1); // ไม่ throw = ผ่าน
    }

    public function test_alert_attaches_confirm_button_for_nonfraud(): void
    {
        [$bot, $conversation, $plugin] = $this->makeBotWithTelegramPlugin();

        $captured = null;
        $this->mock(TelegramAlertBotService::class, function ($m) use (&$captured) {
            $m->shouldReceive('sendMessage')->once()
                ->andReturnUsing(function ($token, $chatId, $text, $keyboard) use (&$captured) {
                    $captured = $keyboard;

                    return [];
                });
        });

        $result = new SlipVerificationResult(
            isSlip: true, passed: false, failReason: 'unreadable',
            amount: null, expectedAmount: 590.0,
        );

        app(SlipVerificationService::class)->notifyAdmin($bot, $conversation, $result);

        $this->assertNotNull($captured);
        $this->assertSame('pc|'.$conversation->id.'|590', $captured[0][0]['callback_data']);
        $this->assertStringContainsString('ยืนยันรับเงิน', $captured[0][0]['text']);
    }

    public function test_alert_shows_two_buttons_when_amounts_differ(): void
    {
        [$bot, $conversation, $plugin] = $this->makeBotWithTelegramPlugin();

        $captured = null;
        $this->mock(TelegramAlertBotService::class, function ($m) use (&$captured) {
            $m->shouldReceive('sendMessage')->once()
                ->andReturnUsing(function ($t, $c, $tx, $kb) use (&$captured) {
                    $captured = $kb;

                    return [];
                });
        });

        $result = new SlipVerificationResult(
            isSlip: true, passed: false, failReason: 'amount_mismatch',
            amount: 600.0, expectedAmount: 590.0,
        );

        app(SlipVerificationService::class)->notifyAdmin($bot, $conversation, $result);

        $this->assertCount(2, $captured);
        $this->assertSame('pc|'.$conversation->id.'|590', $captured[0][0]['callback_data']);
        $this->assertSame('pc|'.$conversation->id.'|600', $captured[1][0]['callback_data']);
    }

    public function test_successful_reconstruction_sends_a_silent_alert_without_buttons(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: true, amount: 1100.0, transRef: 'TR1',
            expectedAmount: 1100.0, orderSummary: 'Nolimit Level Up+ Personal',
            orderSource: 'llm',
        );

        app(SlipVerificationService::class)->notifyAdmin($bot, $conversation, $result);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return str_contains($body['text'], 'ระบบสรุปออเดอร์เองแล้ว')
                && str_contains($body['text'], 'Nolimit Level Up+ Personal')
                && ! isset($body['reply_markup']);
        });
    }

    public function test_ambiguous_result_offers_one_button_per_option(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $slip = SlipVerification::create([
            'bot_id' => $bot->id,
            'conversation_id' => $conversation->id,
            'amount' => 1100,
            'status' => 'needs_choice',
            'order_source' => 'llm',
            'reconstructed' => [
                'items' => [['name' => 'Nolimit Level Up+ Personal', 'total' => '1100', 'qty' => 1]],
                'alternatives' => [
                    [['name' => 'Nolimit Level Up+ Personal', 'total' => '1100', 'qty' => 1]],
                    [['name' => 'Nolimit Level Up+ BM', 'total' => '1100', 'qty' => 1]],
                ],
            ],
        ]);

        // notifyAdmin อ่าน alternatives จาก result.reconstruction ในหน่วยความจำ (ไม่ query DB ซ้ำแล้ว)
        // เลยต้องใส่ reconstruction เข้ามา mirror สิ่งที่ verify() สร้างจริง — เดิม result ไม่มี
        // reconstruction แล้วพึ่ง SlipVerification::find()->reconstructed (DB) ซึ่งโหลดเกินจำเป็น
        $result = new SlipVerificationResult(
            isSlip: true, passed: false, failReason: 'needs_choice',
            amount: 1100.0, transRef: 'TR2', orderSource: 'llm',
            reconstruction: new OrderReconstruction(
                items: [['name' => 'Nolimit Level Up+ Personal', 'total' => '1100', 'qty' => 1]],
                total: 1100.0,
                summary: 'Nolimit Level Up+ Personal',
                ambiguous: true,
                alternatives: [
                    [['name' => 'Nolimit Level Up+ Personal', 'total' => '1100', 'qty' => 1]],
                    [['name' => 'Nolimit Level Up+ BM', 'total' => '1100', 'qty' => 1]],
                ],
            ),
        );
        $result->slipVerificationId = $slip->id;

        app(SlipVerificationService::class)->notifyAdmin($bot, $conversation, $result);

        Http::assertSent(function ($request) use ($slip) {
            $keyboard = json_decode($request->data()['reply_markup'] ?? '[]', true);

            return count($keyboard['inline_keyboard'] ?? []) === 2
                && $keyboard['inline_keyboard'][0][0]['callback_data'] === "po|{$slip->id}|0"
                && str_contains($keyboard['inline_keyboard'][1][0]['text'], 'BM');
        });
    }

    public function test_single_option_needs_choice_card_warns_to_open_chat(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        // เคสหลายรายการกำกวม (personal 1 + bm 1 = 2,200): reconstruction คืน alternatives
        // ชุดเดียว (ไม่มีปุ่มสลับจริง) เพราะความเป็นไปได้บานปลาย → ต้องเตือนให้เปิดแชทตรวจ
        $slip = SlipVerification::create([
            'bot_id' => $bot->id,
            'conversation_id' => $conversation->id,
            'amount' => 2200,
            'status' => 'needs_choice',
            'order_source' => 'llm',
            'reconstructed' => [
                'items' => [
                    ['name' => 'Nolimit Level Up+ Personal', 'total' => '1100', 'qty' => 1],
                    ['name' => 'Nolimit Level Up+ BM', 'total' => '1100', 'qty' => 1],
                ],
                'alternatives' => [
                    [
                        ['name' => 'Nolimit Level Up+ Personal', 'total' => '1100', 'qty' => 1],
                        ['name' => 'Nolimit Level Up+ BM', 'total' => '1100', 'qty' => 1],
                    ],
                ],
            ],
        ]);

        // mirror verify(): reconstruction อยู่ใน result ตั้งแต่ต้น — notifyAdmin อ่านจากนี่ไม่ใช่ DB
        $result = new SlipVerificationResult(
            isSlip: true, passed: false, failReason: 'needs_choice',
            amount: 2200.0, transRef: 'TR4', orderSource: 'llm',
            expectedAmount: 2200.0,
            reconstruction: new OrderReconstruction(
                items: [
                    ['name' => 'Nolimit Level Up+ Personal', 'total' => '1100', 'qty' => 1],
                    ['name' => 'Nolimit Level Up+ BM', 'total' => '1100', 'qty' => 1],
                ],
                total: 2200.0,
                summary: 'Nolimit Level Up+ Personal, Nolimit Level Up+ BM',
                ambiguous: true,
                alternatives: [
                    [
                        ['name' => 'Nolimit Level Up+ Personal', 'total' => '1100', 'qty' => 1],
                        ['name' => 'Nolimit Level Up+ BM', 'total' => '1100', 'qty' => 1],
                    ],
                ],
            ),
        );
        $result->slipVerificationId = $slip->id;

        app(SlipVerificationService::class)->notifyAdmin($bot, $conversation, $result);

        Http::assertSent(function ($request) {
            $data = $request->data();
            $text = $data['text'];
            $keyboard = json_decode($data['reply_markup'] ?? '[]', true);

            // เตือนให้เปิดแชทตรวจก่อนกดยืนยัน + มีปุ่มเดียว (ไม่ใช่สองปุ่มซ้ำข้อความเหมือนกัน)
            return str_contains($text, 'ระบบไม่แน่ใจ')
                && str_contains($text, 'เปิดแชท')
                && count($keyboard['inline_keyboard'] ?? []) === 1;
        });
    }

    public function test_notify_admin_uses_html_and_escapes_dynamic_values(): void
    {
        $user = User::factory()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id, 'name' => 'Bot<x&']);
        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งออเดอร์',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'tg-token', 'chat_id' => '-100123'],
        ]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: false, failReason: 'amount_mismatch',
            amount: 1500.0, expectedAmount: 1800.0,
        );

        app(SlipVerificationService::class)->notifyAdmin($bot->fresh(), null, $result);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'sendMessage')
                && str_contains($request['text'], '<b>')
                && str_contains($request['text'], '&lt;');
        });
    }

    public function test_no_pending_order_alert_quotes_the_last_chat_messages(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $conversation->messages()->create(['sender' => 'user', 'content' => 'เอาเฟส 1 ตัวครับ', 'type' => 'text']);
        $conversation->messages()->create(['sender' => 'bot', 'content' => 'รับแบบผูกบัตรหรือเติมเงินครับ?', 'type' => 'text']);

        $result = new SlipVerificationResult(
            isSlip: true, passed: false, failReason: 'no_pending_order',
            amount: 1100.0, transRef: 'TR3',
        );

        app(SlipVerificationService::class)->notifyAdmin($bot, $conversation, $result);

        Http::assertSent(function ($request) {
            $text = $request->data()['text'];

            return str_contains($text, 'เอาเฟส 1 ตัวครับ')
                && str_contains($text, 'รับแบบผูกบัตรหรือเติมเงินครับ?');
        });
    }

    /**
     * เตรียม bot + flow + telegram plugin (enabled) + conversation ผูก bot ตาม pattern
     * ที่ใช้ใน test อื่นในไฟล์นี้ (token TOK, chat_id 999).
     *
     * @return array{0: Bot, 1: Conversation, 2: FlowPlugin}
     */
    // ── จุดแก้ 3 ของใบสั่ง: ปิดการ์ดเงียบซ้ำของ llm เฉพาะเมื่อ auto_send_mode = on ──

    public function test_notify_if_auto_reconstructed_skips_llm_card_when_auto_send_mode_on(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        // เปิดครบทั้งสามด่าน: mode on + auto_delivery_enabled + delivery.enabled —
        // งาน llm จะได้การ์ดจาก ProcessAutoDelivery แทน จึงปิดการ์ดเงียบได้ (จุดแก้ 3)
        $bot->update(['auto_send_mode' => 'on', 'auto_delivery_enabled' => true]);
        config(['delivery.enabled' => true]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: true, amount: 1100.0, transRef: 'TR-LLM-1',
            orderSource: 'llm',
        );

        app(SlipVerificationService::class)->notifyIfAutoReconstructed($bot, $conversation, $result);

        // โหมด on: ProcessAutoDelivery → SendDeliveryCard เป็นการ์ดใบเดียวพร้อมเหตุผลและปุ่ม
        // การ์ดเงียบ "ส่งของให้แล้ว ไม่ต้องทำอะไร" จะขัดแย้งจึงต้องถูกปิด (จุดแก้ 3)
        Http::assertNothingSent();
    }

    public function test_notify_if_auto_reconstructed_keeps_llm_card_when_auto_send_mode_off(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        $bot->update(['auto_send_mode' => 'off']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: true, amount: 1100.0, transRef: 'TR-LLM-2',
            orderSource: 'llm',
        );

        app(SlipVerificationService::class)->notifyIfAutoReconstructed($bot, $conversation, $result);

        // โหมด off = พฤติกรรมเดิม 100% (เกณฑ์ข้อ 1): การ์ดเงียบยังต้องออก
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage'));
    }

    public function test_notify_if_auto_reconstructed_keeps_llm_card_when_auto_send_mode_shadow(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        $bot->update(['auto_send_mode' => 'shadow']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: true, amount: 1100.0, transRef: 'TR-LLM-3',
            orderSource: 'llm',
        );

        app(SlipVerificationService::class)->notifyIfAutoReconstructed($bot, $conversation, $result);

        // โหมดซ้อมยังไม่ส่งของเอง → คนต้องได้การ์ดเดิมเพื่อตัดสินใจ (ไม่ชี้นำแต่ไม่ตัดข้อมูล)
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage'));
    }

    public function test_notify_if_auto_reconstructed_always_notifies_items_unreliable_even_in_on_mode(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        $bot->update(['auto_send_mode' => 'on']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: true, amount: 1100.0, transRef: 'TR-LLM-4',
            orderSource: 'llm', itemsUnreliable: true,
        );

        app(SlipVerificationService::class)->notifyIfAutoReconstructed($bot, $conversation, $result);

        // รายการเชื่อไม่ได้ = ไม่ได้สร้าง AccountDelivery เลย → ไม่มีการ์ดจาก Pipeline
        // → การ์ดเงียบนี้คือการแจ้งเตือนเพียงทางเดียว ต้องยังออกเสมอ (จุดแก้ 3)
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage'));
    }

    public function test_notify_if_auto_reconstructed_keeps_llm_card_when_auto_delivery_disabled(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        // จุดแก้ 1 ของใบสั่ง: เจ้าของปิด "ส่งของอัตโนมัติ" จากหน้าเว็บได้โดย mode ยังเป็น on —
        // createFromPayment คืนงานไม่สร้าง จึงไม่มีการ์ดจากฝั่งส่งของ การ์ดเดิมต้องยังออก
        $bot->update(['auto_send_mode' => 'on', 'auto_delivery_enabled' => false]);
        config(['delivery.enabled' => true]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: true, amount: 1100.0, transRef: 'TR-LLM-5',
            orderSource: 'llm',
        );

        app(SlipVerificationService::class)->notifyIfAutoReconstructed($bot, $conversation, $result);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage'));
    }

    public function test_notify_if_auto_reconstructed_keeps_llm_card_when_delivery_globally_disabled(): void
    {
        [$bot, $conversation] = $this->seedBotWithTelegramPlugin();
        // จุดแก้ 1: ปิดระบบส่งของทั้งระบบ (ACCOUNT_DELIVERY_ENABLED=false) —
        // ไม่มีงานส่งของเกิดขึ้นเลย การ์ดเงียบของ llm คือการแจ้งเพียงทางเดียว
        $bot->update(['auto_send_mode' => 'on', 'auto_delivery_enabled' => true]);
        config(['delivery.enabled' => false]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $result = new SlipVerificationResult(
            isSlip: true, passed: true, amount: 1100.0, transRef: 'TR-LLM-6',
            orderSource: 'llm',
        );

        app(SlipVerificationService::class)->notifyIfAutoReconstructed($bot, $conversation, $result);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage'));
    }

    private function makeBotWithTelegramPlugin(): array
    {
        $user = User::factory()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);
        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);
        $plugin = FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งออเดอร์',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'TOK', 'chat_id' => '999'],
        ]);
        $conversation = Conversation::factory()->create(['bot_id' => $bot->id]);

        return [$bot->fresh(), $conversation, $plugin];
    }

    /**
     * เตรียม bot + flow + telegram plugin (enabled) + conversation สำหรับเทสต์
     * การ์ดสรุปออเดอร์เอง/กำกวม (token tg-token, chat_id -100123).
     *
     * @return array{0: Bot, 1: Conversation}
     */
    private function seedBotWithTelegramPlugin(): array
    {
        $user = User::factory()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);
        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งออเดอร์',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'tg-token', 'chat_id' => '-100123'],
        ]);
        $conversation = Conversation::factory()->create(['bot_id' => $bot->id]);

        return [$bot->fresh(), $conversation];
    }
}
