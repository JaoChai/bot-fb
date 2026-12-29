<?php

namespace Tests\Feature\Delivery;

use App\Models\AccountDelivery;
use App\Models\AccountDeliveryItem;
use App\Models\Bot;
use App\Models\BotHoliday;
use App\Models\Conversation;
use App\Models\SlipVerification;
use App\Models\User;
use App\Services\Delivery\AutoDeliveryEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ด่านตายตัว (G1–G7) ของระบบส่งของแทนคน — โค้ดตัดสิน 100% ไม่ผ่านแม้ข้อเดียว
 * = ห้ามเรียก Decisions API และห้ามส่งเอง (แผน §1.2 ข, ตารางทางเข้า §1.3)
 */
class AutoDeliveryEligibilityTest extends TestCase
{
    use RefreshDatabase;

    private Bot $bot;

    private Conversation $conversation;

    private SlipVerification $slip;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->owner()->create();
        $this->bot = Bot::factory()->create(['user_id' => $user->id, 'channel_type' => 'line']);
        $this->conversation = Conversation::factory()->line()->create(['bot_id' => $this->bot->id]);
        $this->slip = SlipVerification::create([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'trans_ref' => 'TXN-TEST-1',
            'amount' => 1100,
            'status' => 'passed',
            'order_source' => 'summary',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $items  null = 1 บัญชีจองแล้ว
     */
    private function makeDelivery(?array $items = null, array $attrs = [], ?SlipVerification $slip = null): AccountDelivery
    {
        $delivery = AccountDelivery::create(array_merge([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'slip_verification_id' => ($slip ?? $this->slip)->id,
            'status' => AccountDelivery::STATUS_RESERVED,
            'amount' => 1100,
        ], $attrs));

        foreach ($items ?? [['kind' => AccountDeliveryItem::KIND_STOCK]] as $item) {
            $delivery->items()->create($item + [
                'product_name' => 'สินค้าทดสอบ',
                'qty' => 1,
                'status' => AccountDeliveryItem::ST_RESERVED,
            ]);
        }

        return $delivery->fresh()->load('items', 'slipVerification', 'bot', 'conversation');
    }

    /** สลิปใบที่สองบนแชทเดิม (unique(slip_verification_id) ต่องาน — 1 สลิป = 1 งาน) */
    private function makeSlip(array $attrs = []): SlipVerification
    {
        return SlipVerification::create(array_merge([
            'bot_id' => $this->bot->id,
            'conversation_id' => $this->conversation->id,
            'trans_ref' => 'TXN-TEST-'.Str::random(6),
            'amount' => 1100,
            'status' => 'passed',
            'order_source' => 'summary',
        ], $attrs));
    }

    private function evaluate(AccountDelivery $delivery, bool $hasDuplicateWarning = false): array
    {
        return app(AutoDeliveryEligibility::class)->evaluate($delivery, $hasDuplicateWarning);
    }

    // ── ทางผ่าน ─────────────────────────────────────────────────────────────

    public function test_passes_for_passed_summary_open_hours_stock_and_page_mix(): void
    {
        $delivery = $this->makeDelivery([
            ['kind' => AccountDeliveryItem::KIND_STOCK],
            ['kind' => AccountDeliveryItem::KIND_SUPPORT_LINK],
        ]);

        $result = $this->evaluate($delivery);

        $this->assertTrue($result['eligible']);
        $this->assertSame('ok', $result['reason']);
        $this->assertSame('', $result['label']);
    }

    public function test_page_only_items_are_eligible_because_page_does_not_touch_stock(): void
    {
        // จุดแก้ 1 ของใบสั่ง: PAGE = ส่งเองได้เมื่อผ่านทุกด่าน (ไม่มีสวิตช์ allow_support_link อีก)
        $delivery = $this->makeDelivery([
            ['kind' => AccountDeliveryItem::KIND_SUPPORT_LINK],
        ]);

        $result = $this->evaluate($delivery);

        $this->assertTrue($result['eligible']);
        $this->assertSame('ok', $result['reason']);
    }

    public function test_nine_stock_items_pass_the_auto_cap_boundary(): void
    {
        $items = array_fill(0, 9, ['kind' => AccountDeliveryItem::KIND_STOCK]);

        $this->assertTrue($this->evaluate($this->makeDelivery($items))['eligible']);
    }

    // ── G1: สลิป ────────────────────────────────────────────────────────────

    public function test_holds_for_order_source_confirm(): void
    {
        $this->slip->update(['order_source' => 'confirm']);

        $this->assertSame('order_source_confirm', $this->evaluate($this->makeDelivery())['reason']);
    }

    public function test_holds_for_order_source_llm(): void
    {
        $this->slip->update(['order_source' => 'llm']);

        $this->assertSame('order_source_llm', $this->evaluate($this->makeDelivery())['reason']);
    }

    public function test_holds_for_manual_confirmed_slip(): void
    {
        $this->slip->update(['status' => 'manual_confirmed', 'trans_ref' => null]);

        $this->assertSame('manual_confirmed', $this->evaluate($this->makeDelivery())['reason']);
    }

    public function test_holds_for_slip_not_passed_or_missing_trans_ref(): void
    {
        $this->slip->update(['status' => 'failed']);
        $this->assertSame('slip_not_passed', $this->evaluate($this->makeDelivery())['reason']);

        // สลิปใบใหม่ (1 สลิป = 1 งานตาม unique constraint) แต่ไม่มีเลขอ้างอิง
        $slip = $this->makeSlip(['trans_ref' => '']);
        $this->assertSame('slip_not_passed', $this->evaluate($this->makeDelivery(null, [], $slip))['reason']);
    }

    public function test_holds_for_unknown_order_source(): void
    {
        $this->slip->update(['order_source' => null]);

        $this->assertSame('order_source_unknown', $this->evaluate($this->makeDelivery())['reason']);
    }

    // ── G1b: อายุงาน — งานค้างคิวนานต้องไม่ส่งเอง (ใบสั่งแก้ 3) ─────────────────
    // นับจากเวลาที่สลิปผ่าน (created_at ของแถวสลิป) ถึงตอนตัดสิน เกินเพดาน = คน
    // อาจส่งของในแชทไปแล้วโดยไม่ได้กดปุ่ม → ให้คนเช็ค/กดแทน ห้ามวัดจากแถวงานส่งของ

    public function test_holds_when_slip_is_older_than_the_age_cap(): void
    {
        // สลิปผ่านมากว่า 20 นาที → เกินเพดาน 15 นาที → ให้คนกดแทน
        $this->slip->forceFill(['created_at' => now()->subMinutes(20)])->save();

        $result = $this->evaluate($this->makeDelivery());

        $this->assertFalse($result['eligible']);
        $this->assertSame('slip_too_old', $result['reason']);
    }

    public function test_passes_when_slip_age_is_within_the_age_cap(): void
    {
        // สลิปผ่านเมื่อ 10 นาที → ไม่เกินเพดาน → ผ่านด่าน (ตัวควบคุม)
        $this->slip->forceFill(['created_at' => now()->subMinutes(10)])->save();

        $this->assertTrue($this->evaluate($this->makeDelivery())['eligible']);
    }

    public function test_age_boundary_exactly_at_cap_passes_and_one_second_over_holds(): void
    {
        $now = Carbon::parse('2026-12-29 12:00:00');
        Carbon::setTestNow($now);

        $delivery = $this->makeDelivery(); // 1 สลิป = 1 งาน (unique) — สร้างครั้งเดียวแล้วเลื่อนเวลาสลิป

        // เกินพอดี 15 นาที = ไม่เกินเพดาน → ผ่านด่าน
        $this->slip->forceFill(['created_at' => $now->copy()->subMinutes(15)])->save();
        $this->assertTrue($this->evaluate($delivery->fresh()->load('slipVerification'))['eligible']);

        // 15 นาที + 1 วินาที = เกินเพดาน → ให้คน
        $this->slip->forceFill(['created_at' => $now->copy()->subMinutes(15)->subSecond()])->save();
        $this->assertSame('slip_too_old', $this->evaluate($delivery->fresh()->load('slipVerification'))['reason']);
    }

    public function test_holds_when_slip_has_no_created_at(): void
    {
        // ไม่มีเวลาของสลิป → ตัดสินความสดไม่ได้ → ให้คนกดแทน (fail-safe)
        $this->slip->forceFill(['created_at' => null])->save();

        $result = $this->evaluate($this->makeDelivery());

        $this->assertFalse($result['eligible']);
        $this->assertSame('slip_too_old', $result['reason']);
    }

    // ── G2: ยอดซ้ำ 30 นาที ──────────────────────────────────────────────────

    public function test_holds_for_duplicate_30m_warning(): void
    {
        $this->assertSame('duplicate_30m', $this->evaluate($this->makeDelivery(), true)['reason']);
    }

    // ── G3: รายการของ ───────────────────────────────────────────────────────

    public function test_holds_for_no_items(): void
    {
        $this->assertSame('no_items', $this->evaluate($this->makeDelivery([]))['reason']);
    }

    public function test_holds_for_shortage(): void
    {
        $delivery = $this->makeDelivery([
            ['kind' => AccountDeliveryItem::KIND_STOCK],
            ['kind' => AccountDeliveryItem::KIND_STOCK, 'status' => AccountDeliveryItem::ST_SHORTAGE],
        ]);

        $this->assertSame('shortage', $this->evaluate($delivery)['reason']);
    }

    public function test_holds_for_unmapped(): void
    {
        $delivery = $this->makeDelivery([
            ['kind' => AccountDeliveryItem::KIND_MANUAL, 'status' => AccountDeliveryItem::ST_UNMAPPED],
        ]);

        $this->assertSame('unmapped', $this->evaluate($delivery)['reason']);
    }

    public function test_holds_for_capped_qty(): void
    {
        $delivery = $this->makeDelivery([
            ['kind' => AccountDeliveryItem::KIND_STOCK, 'requested_qty' => 12],
        ]);

        $this->assertSame('qty_capped', $this->evaluate($delivery)['reason']);
    }

    public function test_holds_when_any_item_is_not_reserved(): void
    {
        $delivery = $this->makeDelivery([
            ['kind' => AccountDeliveryItem::KIND_STOCK],
            ['kind' => AccountDeliveryItem::KIND_STOCK, 'status' => AccountDeliveryItem::ST_RESERVING],
        ]);

        $this->assertSame('items_not_reserved', $this->evaluate($delivery)['reason']);
    }

    public function test_holds_when_manual_kind_item_is_reserved(): void
    {
        $delivery = $this->makeDelivery([
            ['kind' => AccountDeliveryItem::KIND_MANUAL],
        ]);

        $this->assertSame('manual_item', $this->evaluate($delivery)['reason']);
    }

    public function test_holds_when_item_kind_is_not_stock_or_support_link(): void
    {
        // QA ข้อ 4: ด่านตายตัวต้องรับเฉพาะชนิด stock และ support_link — ชนิดอื่น
        // (ข้อมูลผิดรูป) ต้องหยุดให้คนตรวจ ไม่ใช่ผ่านไปด้วย เพราะไม่รู้จักวิธีส่ง
        $delivery = $this->makeDelivery([
            ['kind' => 'mystery_kind'],
        ]);

        $result = $this->evaluate($delivery);

        $this->assertFalse($result['eligible']);
        $this->assertSame('unknown_item_kind', $result['reason']);
    }

    // ── G4: เพดานจำนวนบัญชี ────────────────────────────────────────────────

    public function test_holds_when_stock_qty_reaches_split_from_or_exceeds_auto_cap(): void
    {
        $items = array_fill(0, 10, ['kind' => AccountDeliveryItem::KIND_STOCK]);

        $this->assertSame('over_auto_qty_cap', $this->evaluate($this->makeDelivery($items))['reason']);
    }

    public function test_auto_cap_never_exceeds_split_from_minus_one(): void
    {
        config(['delivery.split_from' => 5]);
        $items = array_fill(0, 5, ['kind' => AccountDeliveryItem::KIND_STOCK]);

        // เพดานต้องถูกบังคับไม่เกิน split_from-1 = 4 แม้ค่าตั้งจะสูง
        $this->assertSame('over_auto_qty_cap', $this->evaluate($this->makeDelivery($items))['reason']);
    }

    // ── G5: ยอดเงิน ─────────────────────────────────────────────────────────

    public function test_holds_when_amount_exceeds_max_amount(): void
    {
        $this->slip->update(['amount' => 6000]);
        $delivery = $this->makeDelivery(null, ['amount' => 6000]);

        $this->assertSame('over_auto_amount_cap', $this->evaluate($delivery)['reason']);
    }

    public function test_holds_when_amount_mismatch_or_missing(): void
    {
        // ยอดงานไม่ตรงสลิป (ไม่มี settings = tolerance 0)
        $slip = $this->makeSlip(['amount' => 1200]);
        $this->assertSame('amount_invalid', $this->evaluate($this->makeDelivery(null, [], $slip))['reason']);

        // ยอดงานว่าง
        $slip2 = $this->makeSlip();
        $this->assertSame('amount_invalid', $this->evaluate($this->makeDelivery(null, ['amount' => null], $slip2))['reason']);

        // ยอดสลิปว่าง
        $slip3 = $this->makeSlip(['amount' => null]);
        $this->assertSame('amount_invalid', $this->evaluate($this->makeDelivery(null, [], $slip3))['reason']);
    }

    public function test_amount_within_tolerance_passes(): void
    {
        $delivery = $this->makeDelivery();
        $this->bot->settings()->create(['slip_amount_tolerance' => 50]);
        $this->slip->update(['amount' => 1140]);

        $this->assertTrue($this->evaluate($delivery->fresh()->load('slipVerification', 'bot.settings'))['eligible']);
    }

    // ── G6: ร้านเปิด ────────────────────────────────────────────────────────

    public function test_holds_when_shop_is_closed_or_holiday(): void
    {
        // วันหยุดครอบคลุมวันนี้ (ขอบกึ่งวันสองข้างกัน TimeZone ตีความต่างกัน)
        BotHoliday::create([
            'bot_id' => $this->bot->id,
            'name' => 'วันหยุดทดสอบ',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]);

        $this->assertSame('closed_hours', $this->evaluate($this->makeDelivery())['reason']);
    }

    // ── G7: แชท LINE ไม่ใช่ห้อง handover ───────────────────────────────────

    public function test_holds_when_conversation_is_not_line(): void
    {
        $this->conversation->update(['channel_type' => 'facebook']);
        $this->assertSame('non_line_channel', $this->evaluate($this->makeDelivery())['reason']);

        // external_customer_id เป็น NOT NULL ในฐาน — เคส "ไม่มี id ลูกค้า" คือสตริงว่าง
        $this->conversation->update(['channel_type' => 'line', 'external_customer_id' => '']);
        $slip = $this->makeSlip();
        $this->assertSame('non_line_channel', $this->evaluate($this->makeDelivery(null, [], $slip))['reason']);
    }

    public function test_holds_when_conversation_is_in_handover(): void
    {
        $this->conversation->update(['is_handover' => true]);

        $this->assertSame('handover_active', $this->evaluate($this->makeDelivery())['reason']);
    }

    // ── ป้ายเหตุผลภาษาไทย (จุดแก้ 6: ห้ามแสดงรหัสเหตุผล) ───────────────────

    public function test_label_for_maps_every_reason_to_short_thai_text_without_codes(): void
    {
        $reasons = [
            'manual_confirmed', 'slip_not_passed', 'order_source_confirm', 'order_source_llm',
            'order_source_unknown', 'slip_too_old', 'duplicate_30m', 'no_items', 'shortage', 'unmapped',
            'qty_capped', 'items_not_reserved', 'manual_item', 'unknown_item_kind', 'over_auto_qty_cap',
            'amount_invalid', 'over_auto_amount_cap', 'closed_hours', 'non_line_channel',
            'handover_active',
        ];

        foreach ($reasons as $reason) {
            $label = AutoDeliveryEligibility::labelFor($reason);

            $this->assertNotSame('', $label, "เหตุผล {$reason} ต้องมีป้ายภาษาไทย");
            $this->assertStringNotContainsString('_', $label, "ป้าย {$reason} ต้องไม่รักรหัสเหตุผล");
        }
    }

    public function test_evaluate_label_matches_label_for_the_reason_it_returned(): void
    {
        // ป้ายบนการ์ดต้องมาจากตารางเดียวกันกับเหตุผลที่ตัดสิน (จุดแก้ 6)
        $this->slip->update(['order_source' => 'llm']);
        $result = $this->evaluate($this->makeDelivery());

        $this->assertSame(AutoDeliveryEligibility::labelFor('order_source_llm'), $result['label']);
        $this->assertStringNotContainsString('order_source_llm', $result['label']);
    }
}
