<?php

namespace Tests\Feature;

use App\Jobs\ProcessAutoDelivery;
use App\Jobs\SendDeliveryCard;
use App\Models\AccountDelivery;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\ProductStock;
use App\Models\SlipVerification;
use App\Models\User;
use App\Services\Delivery\AccountDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\InteractsWithStockPool;
use Tests\TestCase;

class AccountDeliveryCreateTest extends TestCase
{
    use InteractsWithStockPool;
    use RefreshDatabase;

    private Bot $bot;

    private Conversation $conversation;

    private SlipVerification $slip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStockPool();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $user = User::factory()->owner()->create();
        $this->bot = Bot::factory()->create(['user_id' => $user->id, 'channel_type' => 'line']);
        $flow = Flow::factory()->create(['bot_id' => $this->bot->id]);
        $this->bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id, 'type' => 'telegram', 'name' => 'แจ้งออเดอร์',
            'enabled' => true, 'trigger_condition' => 'always',
            'config' => ['access_token' => 'TOK', 'chat_id' => '999'],
        ]);
        $this->bot = $this->bot->fresh();
        $this->conversation = Conversation::factory()->create(['bot_id' => $this->bot->id]);
        $this->slip = SlipVerification::create([
            'bot_id' => $this->bot->id, 'conversation_id' => $this->conversation->id,
            'amount' => 1299, 'status' => 'passed',
        ]);

        config(['delivery.enabled' => true]);
        $this->bot->update(['auto_delivery_enabled' => true]);

        ProductStock::create([
            'name' => 'Nolimit ส่วนตัว', 'slug' => 'nolimit-personal', 'aliases' => [],
            'in_stock' => true, 'display_order' => 1,
            'stock_code' => 'NLMP', 'delivery_method' => 'stock',
        ]);
        ProductStock::create([
            'name' => 'เพจ', 'slug' => 'page', 'aliases' => ['page'], 'in_stock' => true,
            'display_order' => 2, 'stock_code' => null, 'delivery_method' => 'support_link',
        ]);
    }

    private function create(array $items): ?AccountDelivery
    {
        return app(AccountDeliveryService::class)->createFromPayment(
            $this->bot, $this->conversation, $this->slip->id, 1299.0, $items,
        );
    }

    public function test_reserves_stock_and_records_items(): void
    {
        $this->seedAvailable(10, 'NLMP');
        $this->seedAvailable(11, 'NLMP');

        $delivery = $this->create([
            ['name' => 'Nolimit ส่วนตัว', 'total' => '2200', 'qty' => 2],
            ['name' => 'เพจ', 'total' => '199', 'qty' => 1],
        ]);

        $this->assertSame(AccountDelivery::STATUS_RESERVED, $delivery->status);
        $this->assertSame(0, DB::connection('mhha_acc')->table('items_available')->count());
        $this->assertSame(2, DB::connection('mhha_acc')->table('items_reserved')->count());
        $this->assertSame(2, $delivery->items()->where('kind', 'stock')->where('status', 'reserved')->count());
        $this->assertSame(1, $delivery->items()->where('kind', 'support_link')->count());

        // การ์ดถูกส่งเข้า Telegram พร้อมปุ่ม dv/dx
        Http::assertSent(function ($request) use ($delivery) {
            return str_contains($request->url(), 'sendMessage')
                && str_contains($request['reply_markup'] ?? '', "dv|{$delivery->id}|x")
                && str_contains($request['reply_markup'] ?? '', "dx|{$delivery->id}|x");
        });
    }

    public function test_zero_price_page_decoration_line_is_skipped_not_delivered(): void
    {
        $this->seedAvailable(10, 'NLMP');

        // สรุปยอดแทบทุกออเดอร์มีบรรทัด "บริการเสริม Page = 0 บาท" — parser จับเป็น item ที่ mapper
        // แมพ "page" เป็นสินค้าเพจ (support_link) แล้วส่งข้อความแจ้งรับเพจผิด ทั้งที่ลูกค้าซื้อแค่บัญชี.
        // ราคา 0 = ของประดับในสรุปยอด ไม่ใช่การซื้อ — ต้องถูกข้ามก่อนแมพ.
        $delivery = $this->create([
            ['name' => 'Nolimit ส่วนตัว', 'total' => '1100', 'qty' => 1],
            ['name' => 'บริการเสริม Page', 'total' => '0', 'qty' => 1],
        ]);

        $this->assertSame(AccountDelivery::STATUS_RESERVED, $delivery->status);
        // ห้ามสร้าง support_link สำหรับบรรทัดราคา 0
        $this->assertSame(0, $delivery->items()->where('kind', 'support_link')->count());
        // บัญชี stock ยังถูกจองปกติ ไม่ถูกชักนำไปด้วย
        $this->assertSame(1, $delivery->items()->where('kind', 'stock')->where('status', 'reserved')->count());
        $this->assertSame(1, DB::connection('mhha_acc')->table('items_reserved')->count());
    }

    public function test_priced_page_line_is_still_delivered_as_support_link(): void
    {
        $this->seedAvailable(10, 'NLMP');

        // ชื่อเดียวกับ test บน แต่ราคา 199 = ซื้อเพจจริง — guard ต้องข้ามเฉพาะราคา 0 ห้ามกินของจริง (กันแก้เกิน)
        $delivery = $this->create([
            ['name' => 'Nolimit ส่วนตัว', 'total' => '1100', 'qty' => 1],
            ['name' => 'บริการเสริม Page', 'total' => '199', 'qty' => 1],
        ]);

        $this->assertSame(AccountDelivery::STATUS_RESERVED, $delivery->status);
        $this->assertSame(1, $delivery->items()->where('kind', 'support_link')->count());
        $this->assertSame(1, $delivery->items()->where('kind', 'stock')->where('status', 'reserved')->count());
    }

    public function test_reserve_writes_bfb_prefixed_order_ref(): void
    {
        $this->seedAvailable(10, 'NLMP');

        $delivery = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1100']]);

        // order_ref ต้องมี prefix bfb: เพื่อแยกจากบอทเบิกภายนอกที่ใช้ items_reserved ร่วมกัน
        $ref = DB::connection('mhha_acc')->table('items_reserved')->value('order_ref');
        $this->assertSame("bfb:{$delivery->id}", $ref);
    }

    public function test_shortage_and_unmapped_are_recorded_not_guessed(): void
    {
        $this->seedAvailable(10, 'NLMP'); // มีชิ้นเดียว แต่สั่ง 2

        $delivery = $this->create([
            ['name' => 'Nolimit ส่วนตัว', 'total' => '2200', 'qty' => 2],
            ['name' => 'ของประหลาด', 'total' => '100'],
        ]);

        $this->assertSame(AccountDelivery::STATUS_RESERVED, $delivery->status);
        $this->assertSame(1, $delivery->items()->where('status', 'reserved')->count());
        $this->assertSame(1, $delivery->items()->where('status', 'shortage')->count());
        $this->assertSame(1, $delivery->items()->where('status', 'unmapped')->count());
    }

    public function test_qty_is_capped_to_max(): void
    {
        config(['delivery.max_qty' => 20]);
        $this->seedAvailable(10, 'NLMP');
        $this->seedAvailable(11, 'NLMP');

        // summary เพี้ยนสั่ง 999 — ต้องจองไม่เกินเพดาน 20 (2 reserved + 18 shortage)
        $delivery = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '999999', 'qty' => 999]]);

        $this->assertSame(20, $delivery->items()->count());
        $this->assertSame(2, DB::connection('mhha_acc')->table('items_reserved')->count());
    }

    public function test_nothing_deliverable_marks_failed(): void
    {
        $delivery = $this->create([['name' => 'ของประหลาด', 'total' => '100']]);

        $this->assertSame(AccountDelivery::STATUS_FAILED, $delivery->status);
    }

    public function test_duplicate_slip_verification_returns_null_without_reserving(): void
    {
        $this->seedAvailable(10, 'NLMP');
        $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1100']]);

        $second = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1100']]);

        $this->assertNull($second);
        $this->assertSame(1, DB::connection('mhha_acc')->table('items_reserved')->count());
    }

    public function test_duplicate_amount_creates_job_with_warning_instead_of_blocking(): void
    {
        $this->seedAvailable(10, 'NLMP');
        $this->seedAvailable(11, 'NLMP');

        // path แรก (เช่น manual confirm) — slip ใบที่ 1 ไม่มี trans_ref
        $first = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1299']]);
        $this->assertNotNull($first);

        // path ที่สอง — slip คนละใบ ยอดเดียวกัน conversation เดิม, เทียบ trans_ref ไม่ได้
        // ระบบไม่รู้ว่าเป็นเงินก้อนเดิมหรือลูกค้าซื้อซ้ำ → ต้องสร้างงานแล้วให้เจ้าของตัดสิน
        $slip2 = SlipVerification::create([
            'bot_id' => $this->bot->id, 'conversation_id' => $this->conversation->id,
            'amount' => 1299, 'status' => 'manual_confirmed',
        ]);
        $second = app(AccountDeliveryService::class)->createFromPayment(
            $this->bot, $this->conversation, $slip2->id, 1299.0,
            [['name' => 'Nolimit ส่วนตัว', 'total' => '1299']],
        );

        $this->assertNotNull($second);
        $this->assertSame(AccountDelivery::STATUS_RESERVED, $second->status);
        $this->assertSame(2, DB::connection('mhha_acc')->table('items_reserved')->count());

        // การ์ดของงานที่ 2 ต้องบอกว่าซ้ำกับงานไหน + มีปุ่มให้ยกเลิกตามเดิม
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage')
            && str_contains($request['text'] ?? '', "ซ้ำกับงาน #{$first->id}")
            && str_contains($request['reply_markup'] ?? '', "dx|{$second->id}|x"));
    }

    public function test_first_delivery_card_has_no_duplicate_warning(): void
    {
        $this->seedAvailable(10, 'NLMP');

        $delivery = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1299']]);

        $this->assertNotNull($delivery);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage')
            && ! str_contains($request['text'] ?? '', 'ซ้ำกับงาน'));
    }

    public function test_second_delivery_with_different_amount_is_allowed(): void
    {
        $this->seedAvailable(10, 'NLMP');
        $this->seedAvailable(11, 'NLMP');

        $first = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1299']]);
        $this->assertNotNull($first);

        // ซื้อรอบใหม่ ยอดต่างกัน — ต้องไม่โดนบล็อก (ไม่ใช่ duplicate)
        $slip2 = SlipVerification::create([
            'bot_id' => $this->bot->id, 'conversation_id' => $this->conversation->id,
            'trans_ref' => 'TXN888', 'amount' => 550, 'status' => 'passed',
        ]);
        $second = app(AccountDeliveryService::class)->createFromPayment(
            $this->bot, $this->conversation, $slip2->id, 550.0,
            [['name' => 'Nolimit ส่วนตัว', 'total' => '550']],
        );

        $this->assertNotNull($second);
        $this->assertSame(2, DB::connection('mhha_acc')->table('items_reserved')->count());
    }

    public function test_repeat_purchase_with_different_trans_ref_is_allowed(): void
    {
        $this->seedAvailable(10, 'NLMP');
        $this->seedAvailable(11, 'NLMP');

        // ลูกค้าโอนจริงรอบแรก
        $slip1 = SlipVerification::create([
            'bot_id' => $this->bot->id, 'conversation_id' => $this->conversation->id,
            'trans_ref' => 'TXNAAA', 'amount' => 1299, 'status' => 'passed',
        ]);
        $first = app(AccountDeliveryService::class)->createFromPayment(
            $this->bot, $this->conversation, $slip1->id, 1299.0,
            [['name' => 'Nolimit ส่วนตัว', 'total' => '1299']],
        );
        $this->assertNotNull($first);

        // ลูกค้าสั่งชุดเดิมซ้ำในหน้าต่างกันซ้ำ (ยอดเท่ากัน แชทเดิม) แต่โอนจริงคนละครั้ง
        // — trans_ref คนละค่ายืนยันว่าเป็นคนละการโอน ห้ามถูกมองเป็น duplicate
        $slip2 = SlipVerification::create([
            'bot_id' => $this->bot->id, 'conversation_id' => $this->conversation->id,
            'trans_ref' => 'TXNBBB', 'amount' => 1299, 'status' => 'passed',
        ]);
        $second = app(AccountDeliveryService::class)->createFromPayment(
            $this->bot, $this->conversation, $slip2->id, 1299.0,
            [['name' => 'Nolimit ส่วนตัว', 'total' => '1299']],
        );

        $this->assertNotNull($second);
        $this->assertSame(2, DB::connection('mhha_acc')->table('items_reserved')->count());
    }

    public function test_returns_null_when_bot_auto_delivery_disabled(): void
    {
        $this->seedAvailable(10, 'NLMP');
        $this->bot->update(['auto_delivery_enabled' => false]);

        $delivery = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1,299 บาท']]);

        $this->assertNull($delivery);
        $this->assertDatabaseCount('account_deliveries', 0);
        $this->assertSame(1, $this->countAvailable('NLMP')); // ไม่แตะ stock
    }

    public function test_returns_null_when_master_env_disabled_even_if_bot_enabled(): void
    {
        $this->seedAvailable(10, 'NLMP');
        config(['delivery.enabled' => false]);

        $delivery = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1,299 บาท']]);

        $this->assertNull($delivery);
        $this->assertDatabaseCount('account_deliveries', 0);
    }

    public function test_card_uses_html_formatting_and_escapes_names(): void
    {
        $this->seedAvailable(10, 'NLMP');
        $customer = CustomerProfile::factory()->create([
            'display_name' => 'ลูกค้า <x&y>',
        ]);
        $this->conversation->update(['customer_profile_id' => $customer->id]);

        $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1,299 บาท']]);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), 'sendMessage')) {
                return false;
            }
            $text = $request['text'] ?? '';

            return str_contains($text, '<b>พร้อมส่งสินค้า</b>')
                && str_contains($text, 'ลูกค้า &lt;x&amp;y&gt;')       // escape แล้ว
                && str_contains($text, '<code>1,299</code>')
                && str_contains($text, '<blockquote>')
                && str_contains($text, '</blockquote>');
        });
    }

    private function countAvailable(string $code): int
    {
        return DB::connection('mhha_acc')->table('items_available')->where('name', $code)->count();
    }

    // ── การแยกเส้นทางตามโหมดส่งของแทนคน (แผน §1.4 ข้อ 1: 1 งาน = 1 การ์ด) ──────

    public function test_auto_send_mode_off_dispatches_send_delivery_card_not_process_auto_delivery(): void
    {
        Bus::fake();
        $this->seedAvailable(10, 'NLMP');
        $this->bot->update(['auto_send_mode' => 'off']);

        $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1100']]);

        Bus::assertDispatched(SendDeliveryCard::class);
        Bus::assertNotDispatched(ProcessAutoDelivery::class);
    }

    public function test_auto_send_mode_on_dispatches_process_auto_delivery_not_send_delivery_card(): void
    {
        Bus::fake();
        $this->seedAvailable(10, 'NLMP');
        $this->bot->update(['auto_send_mode' => 'on']);

        $delivery = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1100']]);

        $this->assertNotNull($delivery);
        $this->assertSame(AccountDelivery::STATUS_RESERVED, $delivery->status);
        // ProcessAutoDelivery เป็นผู้ยิงการ์ดจุดเดียวหลังตัดสินใจจบ (ไม่ยิง SendDeliveryCard ซ้ำตอนจอง)
        Bus::assertDispatched(ProcessAutoDelivery::class, fn ($job) => $job->deliveryId === $delivery->id);
        Bus::assertNotDispatched(SendDeliveryCard::class);
    }

    public function test_auto_send_mode_shadow_dispatches_process_auto_delivery(): void
    {
        Bus::fake();
        $this->seedAvailable(10, 'NLMP');
        $this->bot->update(['auto_send_mode' => 'shadow']);

        $delivery = $this->create([['name' => 'Nolimit ส่วนตัว', 'total' => '1100']]);

        Bus::assertDispatched(ProcessAutoDelivery::class, fn ($job) => $job->deliveryId === $delivery->id);
        Bus::assertNotDispatched(SendDeliveryCard::class);
    }

    public function test_failed_delivery_in_on_mode_still_dispatches_send_delivery_card(): void
    {
        Bus::fake();
        $this->bot->update(['auto_send_mode' => 'on']);
        // ไม่มีของจองได้ (สินค้าไม่รู้จัก) → สถานะ failed ไม่ใช่ทางเข้าด่าน reserved ของ ProcessAutoDelivery
        $delivery = $this->create([['name' => 'ของประหลาด', 'total' => '100']]);

        $this->assertNotNull($delivery);
        $this->assertSame(AccountDelivery::STATUS_FAILED, $delivery->status);
        Bus::assertDispatched(SendDeliveryCard::class);
        Bus::assertNotDispatched(ProcessAutoDelivery::class);
    }
}
