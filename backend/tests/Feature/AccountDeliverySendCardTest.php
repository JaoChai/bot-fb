<?php

namespace Tests\Feature;

use App\Models\AccountDelivery;
use App\Models\AccountDeliveryItem;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\SlipVerification;
use App\Models\User;
use App\Services\Delivery\AccountDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AccountDeliverySendCardTest extends TestCase
{
    use RefreshDatabase;

    private function makeDelivery(bool $withPlugin = true): AccountDelivery
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id, 'channel_type' => 'line']);
        $flow = Flow::factory()->create(['bot_id' => $bot->id]);
        $bot->update(['default_flow_id' => $flow->id]);

        if ($withPlugin) {
            FlowPlugin::create([
                'flow_id' => $flow->id, 'type' => 'telegram', 'name' => 'แจ้งออเดอร์',
                'enabled' => true, 'trigger_condition' => 'always',
                'config' => ['access_token' => 'TOK', 'chat_id' => '999'],
            ]);
        }

        $conv = Conversation::factory()->create(['bot_id' => $bot->id]);
        $slip = SlipVerification::create([
            'bot_id' => $bot->id, 'conversation_id' => $conv->id, 'amount' => 1100, 'status' => 'passed',
        ]);

        return AccountDelivery::create([
            'bot_id' => $bot->id, 'conversation_id' => $conv->id,
            'slip_verification_id' => $slip->id, 'status' => AccountDelivery::STATUS_RESERVED,
            'amount' => 1100,
        ]);
    }

    public function test_send_card_returns_true_when_telegram_accepts(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $sent = app(AccountDeliveryService::class)->sendCard($this->makeDelivery());

        $this->assertTrue($sent);
    }

    public function test_send_card_returns_false_when_telegram_is_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $sent = app(AccountDeliveryService::class)->sendCard($this->makeDelivery());

        $this->assertFalse($sent);
    }

    public function test_send_card_returns_false_when_flow_has_no_telegram_plugin(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $sent = app(AccountDeliveryService::class)->sendCard($this->makeDelivery(withPlugin: false));

        $this->assertFalse($sent);
        Http::assertNothingSent();
    }

    public function test_send_card_records_the_telegram_message_id(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response([
            'ok' => true, 'result' => ['message_id' => 8899],
        ])]);
        $delivery = $this->makeDelivery();

        $sent = app(AccountDeliveryService::class)->sendCard($delivery);

        $this->assertTrue($sent);
        $this->assertSame(8899, $delivery->fresh()->card_message_id);
    }

    public function test_send_card_leaves_message_id_null_when_telegram_is_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $delivery = $this->makeDelivery();

        $sent = app(AccountDeliveryService::class)->sendCard($delivery);

        $this->assertFalse($sent);
        $this->assertNull($delivery->fresh()->card_message_id);
    }

    public function test_delivered_auto_sent_notice_shows_items_and_amount_without_scores_or_buttons(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response([
            'ok' => true, 'result' => ['message_id' => 5544],
        ])]);
        $delivery = $this->makeDelivery();
        $delivery->items()->create([
            'product_name' => 'Nolimit ส่วนตัว', 'kind' => AccountDeliveryItem::KIND_STOCK,
            'qty' => 1, 'status' => AccountDeliveryItem::ST_DELIVERED, 'stock_item_id' => 4501,
        ]);
        $delivery->update([
            'status' => AccountDelivery::STATUS_DELIVERED,
            'amount' => 1500,
            'auto_send_decision' => AccountDelivery::DECISION_AUTO_SENT,
            // คะแนนเก็บในฐานอย่างเดียว — ห้ามขึ้นการ์ด (จุดแก้ 4 ของใบสั่ง)
            'auto_send_scores' => ['match' => 0.94, 'risk' => 0.05, 'ambiguous' => 0.03],
            'confirmed_by' => 'Auto',
            'delivered_at' => now(),
        ]);

        $sent = app(AccountDeliveryService::class)->sendCard($delivery->fresh()->load('items', 'conversation'));

        $this->assertTrue($sent);
        Http::assertSent(function ($request) {
            $text = $request['text'] ?? '';

            return str_contains($request->url(), 'sendMessage')
                && str_contains($text, 'ส่งของอัตโนมัติแล้ว')
                && str_contains($text, '1,500 บาท')
                && str_contains($text, 'Nolimit ส่วนตัว')
                && ! str_contains($text, 'Match')
                && ! str_contains($text, 'Risk')
                && ! str_contains($text, '0.94')
                && ! str_contains($text, '0.05')
                && ($request['reply_markup'] ?? null) === null;  // ไม่มีปุ่ม dv/dx
        });
        $this->assertSame(5544, $delivery->fresh()->card_message_id);
    }

    public function test_delivery_unknown_alert_has_no_buttons(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $delivery = $this->makeDelivery();
        $delivery->update(['status' => AccountDelivery::STATUS_DELIVERY_UNKNOWN]);

        $sent = app(AccountDeliveryService::class)->sendCard($delivery->fresh()->load('items', 'conversation'));

        $this->assertTrue($sent);
        Http::assertSent(function ($request) {
            // ผลกำกวม = ของอาจถึงลูกค้าแล้ว — ห้ามมีปุ่มยกเลิก/ส่งซ้ำบนการ์ดใบนี้
            return str_contains($request->url(), 'sendMessage')
                && ($request['reply_markup'] ?? null) === null;
        });
    }

    public function test_delivering_card_header_does_not_say_ready_to_send(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $delivery = $this->makeDelivery();
        $delivery->update(['status' => AccountDelivery::STATUS_DELIVERING]);

        app(AccountDeliveryService::class)->sendCard($delivery->fresh()->load('items', 'conversation'));

        // จุดแก้ 4 ของใบสั่ง: ของอาจกำลังถึง/ถึงลูกค้าแล้ว — หัวการ์ดห้ามชวนกดส่งซ้ำ
        Http::assertSent(function ($request) {
            $text = $request['text'] ?? '';

            return str_contains($request->url(), 'sendMessage')
                && ! str_contains($text, 'พร้อมส่งสินค้า')
                && str_contains($text, 'ยังไม่ยืนยันว่าส่งถึงลูกค้าหรือยัง');
        });
    }

    public function test_unknown_card_header_does_not_say_ready_to_send(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $delivery = $this->makeDelivery();
        $delivery->update(['status' => AccountDelivery::STATUS_DELIVERY_UNKNOWN]);

        app(AccountDeliveryService::class)->sendCard($delivery->fresh()->load('items', 'conversation'));

        // จุดแก้ 4 ของใบสั่ง: ผลกำกวม — หัวการ์ดห้ามบอก "พร้อมส่งสินค้า"
        Http::assertSent(function ($request) {
            $text = $request['text'] ?? '';

            return str_contains($request->url(), 'sendMessage')
                && ! str_contains($text, 'พร้อมส่งสินค้า')
                && str_contains($text, 'ยังไม่ยืนยันว่าส่งถึงลูกค้าหรือยัง');
        });
    }

    public function test_reserved_card_text_is_byte_identical_guard(): void
    {
        $delivery = $this->makeDelivery();
        $delivery->items()->create([
            'product_name' => 'Nolimit ส่วนตัว', 'kind' => AccountDeliveryItem::KIND_STOCK,
            'qty' => 1, 'status' => AccountDeliveryItem::ST_RESERVED, 'stock_item_id' => 4501,
        ]);
        $delivery = $delivery->fresh()->load('items', 'conversation');

        // เกณฑ์ข้อ 3 ของใบสั่งแก้ 1: การ์ดสถานะ reserved ต้องไม่เปลี่ยนแม้แต่ตัวอักษรเดียว
        // ข้อความด้านล่างคือสลับจากโค้ดก่อนแก้ — ถ้าใครเปลี่ยนหัว/รูปแบบการ์ดใบนี้เทสต์จะล้ม
        $expected = "🚚 <b>พร้อมส่งสินค้า</b> · งาน #{$delivery->id}\n"
            ."👤 <b>แชท #{$delivery->conversation_id}</b> · แชท #{$delivery->conversation_id}\n"
            ."💵 ยอด <code>1,100</code> บาท\n"
            .'<blockquote>📦 Nolimit ส่วนตัว — จองแล้ว (#4501)</blockquote>';

        $this->assertSame($expected, app(AccountDeliveryService::class)->cardTextForTesting($delivery));
    }

    public function test_delivered_card_header_does_not_say_ready_to_send(): void
    {
        // จุดแก้ 2 ของใบสั่งแก้ 2: งานที่ส่งสำเร็จแล้ว (ระบบส่งเอง) หัวการ์ดห้าม
        // บอก "พร้อมส่งสินค้า" (ชวนให้กดส่งซ้ำ) — เฉพาะสถานะนี้ที่เปลี่ยน หัวอื่นคงเดิม
        $delivery = $this->makeDelivery();
        $delivery->items()->create([
            'product_name' => 'Nolimit ส่วนตัว', 'kind' => AccountDeliveryItem::KIND_STOCK,
            'qty' => 1, 'status' => AccountDeliveryItem::ST_DELIVERED, 'stock_item_id' => 4501,
        ]);
        $delivery->update(['status' => AccountDelivery::STATUS_DELIVERED, 'confirmed_by' => 'Auto']);
        $delivery = $delivery->fresh()->load('items', 'conversation');

        $text = app(AccountDeliveryService::class)->cardTextForTesting($delivery);

        $this->assertStringNotContainsString('พร้อมส่งสินค้า', $text);
        $this->assertStringContainsString('ส่งแล้ว', $text);
    }
}
