<?php

namespace Tests\Unit\Services;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\ProductStock;
use App\Services\Payment\FlexMessageBuilder;
use App\Services\Payment\PaymentMessageDetector;
use App\Services\PaymentFlexService;
use App\Services\VipPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentFlexServiceTest extends TestCase
{
    use RefreshDatabase;

    private PaymentFlexService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new PaymentFlexService(
            new PaymentMessageDetector,
            new FlexMessageBuilder,
            app(VipPricingService::class),
        );
    }

    #[Test]
    public function test_detects_payment_message(): void
    {
        $text = <<<'TEXT'
        สรุปรายการสั่งซื้อ
        1. Nolimit Level Up+ BM (800 x 2) = 1,600 บาท

        รวมยอดโอน: 1,600 บาท

        โอนเข้าบัญชี
        ธนาคารกสิกรไทย (KBANK)
        223-3-24880-3
        หจก. มั่งมีทรัพย์ขายของออนไลน์
        TEXT;

        $this->assertTrue($this->service->isPaymentMessage($text));
    }

    #[Test]
    public function test_detects_payment_with_ยอดรวม_fallback(): void
    {
        $text = "ยอดรวม: 1,100 บาท\n223-3-24880-3";

        $this->assertTrue($this->service->isPaymentMessage($text));
    }

    #[Test]
    public function test_detects_payment_with_รวมเป็นเงิน_fallback(): void
    {
        $text = "รวมเป็นเงิน: 2,200 บาท\n223-3-24880-3";

        $this->assertTrue($this->service->isPaymentMessage($text));
    }

    #[Test]
    public function test_parses_payment_with_ยอดรวม(): void
    {
        $text = "ยอดรวม: 1,100 บาท\n223-3-24880-3";

        $data = $this->service->parsePaymentData($text);

        $this->assertNotNull($data);
        $this->assertEquals('1,100', $data['total']);
    }

    #[Test]
    public function test_does_not_detect_normal_message(): void
    {
        $this->assertFalse($this->service->isPaymentMessage('สวัสดีครับ ยินดีต้อนรับ'));
        $this->assertFalse($this->service->isPaymentMessage('สินค้าราคา 800 บาทครับ'));
        // Has bank account but no total keyword
        $this->assertFalse($this->service->isPaymentMessage('เลขบัญชี 223-3-24880-3'));
        // Has total keyword but no bank account
        $this->assertFalse($this->service->isPaymentMessage('รวมยอดโอน: 1,600 บาท'));
    }

    #[Test]
    public function test_parses_single_item_order(): void
    {
        $text = <<<'TEXT'
        1. Nolimit Level Up+ BM 800 บาท

        รวมยอดโอน: 800 บาท
        223-3-24880-3
        TEXT;

        $data = $this->service->parsePaymentData($text);

        $this->assertNotNull($data);
        $this->assertCount(1, $data['items']);
        $this->assertEquals('Nolimit Level Up+ BM', $data['items'][0]['name']);
        $this->assertEquals('800', $data['items'][0]['total']);
        $this->assertEquals('800', $data['total']);
    }

    #[Test]
    public function test_parses_multi_item_order(): void
    {
        $text = <<<'TEXT'
        1. Nolimit Level Up+ BM (800 x 2) = 1,600 บาท
        2. Nolimit Level Up+ Personal 900 บาท

        รวมยอดโอน: 2,500 บาท
        223-3-24880-3
        TEXT;

        $data = $this->service->parsePaymentData($text);

        $this->assertNotNull($data);
        $this->assertCount(2, $data['items']);

        // First item with qty
        $this->assertEquals('Nolimit Level Up+ BM', $data['items'][0]['name']);
        $this->assertEquals('1,600', $data['items'][0]['total']);
        $this->assertEquals('800', $data['items'][0]['price']);
        $this->assertEquals(2, $data['items'][0]['qty']);

        // Second item without qty
        $this->assertEquals('Nolimit Level Up+ Personal', $data['items'][1]['name']);
        $this->assertEquals('900', $data['items'][1]['total']);
        $this->assertArrayNotHasKey('price', $data['items'][1]);

        $this->assertEquals('2,500', $data['total']);
    }

    #[Test]
    public function test_parses_items_without_bullets(): void
    {
        // Format drift 2026-07-10: gpt-5.6-luna เขียนรายการโดยไม่มี bullet นำหน้า
        // (ข้อความจริงจากแชท — ทำให้ order summary กลายเป็น "-")
        $text = <<<'TEXT'
        สรุปรายการที่พี่สั่งซื้อครับ:

        Nolimit Level Up+ Personal (ผูกบัตร) 1 ตัว x 1,100 = 1,100 บาท
        บริการเสริม Page = 0 บาท

        รวมยอดโอน: 1,100 บาท ✅

        รบกวนโอนเข้าบัญชี:
        ธนาคารกสิกรไทย (KBANK)
        223-3-24880-3
        TEXT;

        $data = $this->service->parsePaymentData($text);

        $this->assertNotNull($data);
        $this->assertEquals('1,100', $data['total']);
        $this->assertCount(2, $data['items']);

        $this->assertEquals('Nolimit Level Up+ Personal (ผูกบัตร)', $data['items'][0]['name']);
        $this->assertEquals('1,100', $data['items'][0]['total']);
        $this->assertEquals('1,100', $data['items'][0]['price']);
        $this->assertEquals(1, $data['items'][0]['qty']);

        $this->assertEquals('บริการเสริม Page', $data['items'][1]['name']);
        $this->assertEquals('0', $data['items'][1]['total']);
    }

    #[Test]
    public function test_fallback_skips_discount_and_fee_lines(): void
    {
        $text = <<<'TEXT'
        Nolimit Level Up+ BM 1 ตัว x 800 = 800 บาท
        ส่วนลด = 100 บาท
        ค่าธรรมเนียม = 0 บาท

        รวมยอดโอน: 700 บาท
        223-3-24880-3
        TEXT;

        $data = $this->service->parsePaymentData($text);

        $this->assertNotNull($data);
        $this->assertCount(1, $data['items']);
        $this->assertEquals('Nolimit Level Up+ BM', $data['items'][0]['name']);
    }

    #[Test]
    public function test_bulleted_items_take_priority_over_fallback(): void
    {
        $text = <<<'TEXT'
        1. Nolimit Level Up+ BM (800 x 2) = 1,600 บาท

        รวมยอดโอน: 1,600 บาท
        223-3-24880-3
        TEXT;

        $data = $this->service->parsePaymentData($text);

        $this->assertNotNull($data);
        $this->assertCount(1, $data['items']);
        $this->assertEquals('Nolimit Level Up+ BM', $data['items'][0]['name']);
        $this->assertEquals(2, $data['items'][0]['qty']);
    }

    #[Test]
    public function test_parses_total_amount_variants(): void
    {
        // "รวมยอดโอน" variant
        $data1 = $this->service->parsePaymentData("รวมยอดโอน: 1,600 บาท\n223-3-24880-3");
        $this->assertNotNull($data1);
        $this->assertEquals('1,600', $data1['total']);

        // "สรุปยอดโอน" variant
        $data2 = $this->service->parsePaymentData("สรุปยอดโอน 800 บาท\n223-3-24880-3");
        $this->assertNotNull($data2);
        $this->assertEquals('800', $data2['total']);

        // "ยอดโอน" variant
        $data3 = $this->service->parsePaymentData("ยอดโอน: 2,500 บาท\n223-3-24880-3");
        $this->assertNotNull($data3);
        $this->assertEquals('2,500', $data3['total']);

        // "สรุปยอด" variant (without โอน)
        $data4 = $this->service->parsePaymentData("สรุปยอด 500 บาท\n223-3-24880-3");
        $this->assertNotNull($data4);
        $this->assertEquals('500', $data4['total']);
    }

    #[Test]
    public function test_builds_valid_flex_structure(): void
    {
        $data = [
            'items' => [
                ['name' => 'Nolimit Level Up+ BM', 'total' => '800', 'price' => '800', 'qty' => 1],
            ],
            'total' => '800',
        ];

        $flex = $this->service->buildFlexMessage($data);

        $this->assertEquals('flex', $flex['type']);
        $this->assertStringContains('สรุปรายการสั่งซื้อ', $flex['altText']);
        $this->assertStringContains('800 บาท', $flex['altText']);
        $this->assertEquals('bubble', $flex['contents']['type']);
        $this->assertArrayHasKey('header', $flex['contents']);
        $this->assertArrayHasKey('body', $flex['contents']);
        $this->assertArrayHasKey('footer', $flex['contents']);
    }

    #[Test]
    public function test_flex_contains_bank_info(): void
    {
        $data = [
            'items' => [],
            'total' => '1,600',
        ];

        $flex = $this->service->buildFlexMessage($data);
        $json = json_encode($flex, JSON_UNESCAPED_UNICODE);

        $this->assertStringContains('223-3-24880-3', $json);
        $this->assertStringContains('ธนาคารกสิกรไทย', $json);
        $this->assertStringContains('หจก. มั่งมีทรัพย์ขายของออนไลน์', $json);
    }

    #[Test]
    public function test_flex_has_clipboard_button(): void
    {
        $data = [
            'items' => [],
            'total' => '800',
        ];

        $flex = $this->service->buildFlexMessage($data);
        $json = json_encode($flex, JSON_UNESCAPED_UNICODE);

        $this->assertStringContains('clipboard', $json);
        $this->assertStringContains('2233248803', $json);
        $this->assertStringContains('คัดลอกเลขบัญชี', $json);
    }

    #[Test]
    public function test_fallback_to_text_on_parse_failure(): void
    {
        // Has bank account + keyword but no parseable total pattern
        $text = "รวมยอดโอน ไม่ระบุ\n223-3-24880-3";

        $result = $this->service->tryConvertToFlex($text);

        $this->assertIsString($result);
        $this->assertEquals($text, $result);
    }

    #[Test]
    public function test_fallback_to_text_on_non_payment(): void
    {
        $text = 'สวัสดีครับ ยินดีต้อนรับสู่ร้าน Captain Ad';

        $result = $this->service->tryConvertToFlex($text);

        $this->assertIsString($result);
        $this->assertEquals($text, $result);
    }

    #[Test]
    public function test_try_convert_returns_flex_for_payment(): void
    {
        $text = <<<'TEXT'
        สรุปรายการสั่งซื้อ
        1. Nolimit Level Up+ BM (800 x 2) = 1,600 บาท

        รวมยอดโอน: 1,600 บาท

        โอนเข้าบัญชี
        ธนาคารกสิกรไทย (KBANK)
        223-3-24880-3
        หจก. มั่งมีทรัพย์ขายของออนไลน์

        ⚠️ ไม่รับโอนเงินจากทรูมันนี่วอลเล็ท

        โอนแล้วรบกวนส่งสลิปมาเลยนะครับ 🙏
        TEXT;

        $result = $this->service->tryConvertToFlex($text);

        $this->assertIsArray($result);
        $this->assertEquals('flex', $result['type']);
        $this->assertEquals('bubble', $result['contents']['type']);
    }

    #[Test]
    public function test_total_only_without_items_creates_flex(): void
    {
        $text = "รวมยอดโอน: 800 บาท\nโอนเข้าบัญชี 223-3-24880-3";

        $result = $this->service->tryConvertToFlex($text);

        $this->assertIsArray($result);
        $this->assertEquals('flex', $result['type']);

        // Body should have no item rows, just total + bank info
        $body = $result['contents']['body'];
        // First element should be the total box (no separator before it since no items)
        $this->assertEquals('box', $body['contents'][0]['type']);
        $this->assertEquals('horizontal', $body['contents'][0]['layout']);
    }

    // ────────────────────────────────────────────────────────
    // Step 2: Confirm Message Tests
    // ────────────────────────────────────────────────────────

    #[Test]
    public function test_detects_confirm_message(): void
    {
        $text = <<<'TEXT'
        สรุปรายการสั่งซื้อ
        1. Nolimit Level Up+ BM 800 บาท

        รวม: 800 บาท

        หากถูกต้อง กรุณาพิมพ์ "ยืนยัน" เพื่อดำเนินการต่อครับ
        TEXT;

        $this->assertTrue($this->service->isConfirmMessage($text));
    }

    #[Test]
    public function test_does_not_detect_payment_as_confirm(): void
    {
        // Step 4: has bank account → should NOT be detected as confirm
        $text = "รวม: 800 บาท\nยืนยัน\n223-3-24880-3";

        $this->assertFalse($this->service->isConfirmMessage($text));
    }

    #[Test]
    public function test_does_not_detect_verify_as_confirm(): void
    {
        // Step 5: has เงินเข้าแล้ว
        $text = "เงินเข้าแล้ว 800 บาท\nรวม: 800 บาท\nยืนยัน\n[ยืนยันชำระเงิน]";

        $this->assertFalse($this->service->isConfirmMessage($text));

        // Step 5: has tag only
        $text2 = "รวม: 800 บาท\nยืนยัน\n[ยืนยันชำระเงิน]";

        $this->assertFalse($this->service->isConfirmMessage($text2));
    }

    #[Test]
    public function test_does_not_detect_terms_as_confirm(): void
    {
        // Step 3: has ข้อตกลง
        $text = "รวม: 800 บาท\nยืนยัน\nข้อตกลงการใช้บริการ";

        $this->assertFalse($this->service->isConfirmMessage($text));

        // Step 3 fallback: has เงื่อนไข
        $text2 = "รวม: 800 บาท\nยืนยัน\nเงื่อนไขการใช้บริการ";

        $this->assertFalse($this->service->isConfirmMessage($text2));
    }

    #[Test]
    public function test_parses_confirm_data_with_items(): void
    {
        $text = <<<'TEXT'
        1. Nolimit Level Up+ BM (800 x 2) = 1,600 บาท
        2. Nolimit Level Up+ Personal 900 บาท

        รวม: 2,500 บาท
        TEXT;

        $data = $this->service->parseConfirmData($text);

        $this->assertNotNull($data);
        $this->assertEquals('2,500', $data['total']);
        $this->assertCount(2, $data['items']);
        $this->assertEquals('Nolimit Level Up+ BM', $data['items'][0]['name']);
        $this->assertEquals('1,600', $data['items'][0]['total']);
        $this->assertEquals('800', $data['items'][0]['price']);
        $this->assertEquals(2, $data['items'][0]['qty']);
        $this->assertEquals('Nolimit Level Up+ Personal', $data['items'][1]['name']);
        $this->assertEquals('900', $data['items'][1]['total']);
    }

    #[Test]
    public function test_parses_confirm_data_items_without_bullets(): void
    {
        $text = <<<'TEXT'
        สรุปรายการครับ:
        Nolimit Level Up+ BM 2 ตัว x 800 = 1,600 บาท

        รวมทั้งหมด: 1,600 บาท
        กรุณาพิมพ์ ยืนยัน
        TEXT;

        $data = $this->service->parseConfirmData($text);

        $this->assertNotNull($data);
        $this->assertEquals('1,600', $data['total']);
        $this->assertCount(1, $data['items']);
        $this->assertEquals('Nolimit Level Up+ BM', $data['items'][0]['name']);
        $this->assertEquals('800', $data['items'][0]['price']);
        $this->assertEquals(2, $data['items'][0]['qty']);
    }

    #[Test]
    public function test_parses_confirm_data_total_only(): void
    {
        $text = "รวม: 800 บาท\nกรุณาพิมพ์ ยืนยัน";

        $data = $this->service->parseConfirmData($text);

        $this->assertNotNull($data);
        $this->assertEquals('800', $data['total']);
        $this->assertEmpty($data['items']);
    }

    #[Test]
    public function test_detects_confirm_with_total_variants(): void
    {
        // รวมทั้งหมด
        $text1 = "รวมทั้งหมด: 1,600 บาท\nกรุณาพิมพ์ ยืนยัน";
        $this->assertTrue($this->service->isConfirmMessage($text1));
        $data1 = $this->service->parseConfirmData($text1);
        $this->assertNotNull($data1);
        $this->assertEquals('1,600', $data1['total']);

        // รวมยอด
        $text2 = "รวมยอด: 800 บาท\nยืนยัน";
        $this->assertTrue($this->service->isConfirmMessage($text2));
        $data2 = $this->service->parseConfirmData($text2);
        $this->assertNotNull($data2);
        $this->assertEquals('800', $data2['total']);

        // รวมเป็นเงิน
        $text3 = "รวมเป็นเงิน 2,500 บาท\nยืนยัน";
        $this->assertTrue($this->service->isConfirmMessage($text3));
        $data3 = $this->service->parseConfirmData($text3);
        $this->assertNotNull($data3);
        $this->assertEquals('2,500', $data3['total']);

        // ยอดรวม (รวม อยู่ข้างใน — match ได้เลย)
        $text4 = "ยอดรวม: 900 บาท\nยืนยัน";
        $this->assertTrue($this->service->isConfirmMessage($text4));
    }

    #[Test]
    public function test_parse_confirm_returns_null_without_total(): void
    {
        $text = "สรุปรายการ\nกรุณาพิมพ์ ยืนยัน";

        $data = $this->service->parseConfirmData($text);

        $this->assertNull($data);
    }

    #[Test]
    public function test_builds_confirm_flex_structure(): void
    {
        $data = [
            'items' => [
                ['name' => 'Nolimit Level Up+ BM', 'total' => '800'],
            ],
            'total' => '800',
        ];

        $flex = $this->service->buildConfirmFlexMessage($data);

        $this->assertEquals('flex', $flex['type']);
        $this->assertStringContains('ยืนยันรายการสั่งซื้อ', $flex['altText']);
        $this->assertStringContains('800 บาท', $flex['altText']);
        $this->assertEquals('bubble', $flex['contents']['type']);
        $this->assertArrayHasKey('header', $flex['contents']);
        $this->assertArrayHasKey('body', $flex['contents']);
        $this->assertArrayHasKey('footer', $flex['contents']);

        // Header should be orange
        $this->assertEquals('#FF6B00', $flex['contents']['header']['backgroundColor']);

        // Body should have subheader text
        $json = json_encode($flex, JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('กรุณาตรวจสอบความถูกต้อง', $json);
        $this->assertStringContains('Nolimit Level Up+ BM', $json);
        $this->assertStringContains('800 บาท', $json);
    }

    #[Test]
    public function test_confirm_flex_has_message_button(): void
    {
        $data = [
            'items' => [],
            'total' => '800',
        ];

        $flex = $this->service->buildConfirmFlexMessage($data);
        $json = json_encode($flex, JSON_UNESCAPED_UNICODE);

        // Button should be message action type (not URI, not clipboard)
        $this->assertStringContains('"type":"message"', $json);
        $this->assertStringContains('"text":"ยืนยัน"', $json);
        $this->assertStringContains('ยืนยันรายการ', $json);
    }

    #[Test]
    public function test_confirm_flex_vip_has_gold_header(): void
    {
        $data = [
            'items' => [['name' => 'Nolimit Level Up+ BM', 'total' => '800']],
            'total' => '800',
        ];

        $flex = $this->service->buildConfirmFlexMessage($data, true);

        $this->assertEquals('#D4A017', $flex['contents']['header']['backgroundColor']);
        $headerJson = json_encode($flex['contents']['header'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('👑 VIP', $headerJson);
        $this->assertStringContains('ยืนยันรายการสั่งซื้อ', $headerJson);

        // Button should also be gold
        $footerJson = json_encode($flex['contents']['footer'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('#D4A017', $footerJson);
    }

    #[Test]
    public function test_confirm_flex_displays_vip_price_benefit(): void
    {
        $message = '👑 ทางร้านมอบสิทธิ VIP ราคา 1,000 บาท/ตัว (ราคาปกติ 1,100 บาท)';
        $data = [
            'items' => [['name' => 'Nolimit Level Up+ Personal', 'total' => '1000']],
            'total' => '1000',
            'vip_benefit' => $message,
        ];

        $flex = $this->service->buildConfirmFlexMessage($data, true);

        $this->assertStringContainsString($message, json_encode($flex, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    #[Test]
    public function test_try_convert_returns_flex_for_confirm(): void
    {
        $text = <<<'TEXT'
        สรุปรายการสั่งซื้อ
        1. Nolimit Level Up+ BM 800 บาท

        รวม: 800 บาท

        หากถูกต้อง กรุณาพิมพ์ "ยืนยัน" เพื่อดำเนินการต่อครับ
        TEXT;

        $result = $this->service->tryConvertToFlex($text);

        $this->assertIsArray($result);
        $this->assertEquals('flex', $result['type']);
        $this->assertEquals('bubble', $result['contents']['type']);
        $this->assertEquals('#FF6B00', $result['contents']['header']['backgroundColor']);
    }

    #[Test]
    public function test_try_convert_returns_flex_for_confirm_vip(): void
    {
        ProductStock::create([
            'name' => 'Nolimit Level Up+ BM',
            'slug' => 'bm',
            'stock_code' => 'NLMBM',
            'aliases' => ['BM'],
            'in_stock' => true,
            'display_order' => 1,
            'price' => 1100,
            'vip_price' => 1000,
        ]);

        $conversation = new Conversation;
        $conversation->memory_notes = [
            ['type' => 'memory', 'source' => 'vip_auto', 'content' => 'ลูกค้า VIP ประจำ'],
        ];

        $text = <<<'TEXT'
        สรุปรายการสั่งซื้อ
        1. Nolimit Level Up+ BM 1,000 บาท

        รวม: 1,000 บาท

        หากถูกต้อง กรุณาพิมพ์ "ยืนยัน" เพื่อดำเนินการต่อครับ
        TEXT;

        $result = $this->service->tryConvertToFlex($text, $conversation);

        $this->assertIsArray($result);
        $this->assertEquals('flex', $result['type']);
        $this->assertEquals('#D4A017', $result['contents']['header']['backgroundColor']);
        $headerJson = json_encode($result['contents']['header'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('👑 VIP', $headerJson);
        $this->assertStringContainsString(
            'ทางร้านมอบสิทธิ VIP ราคา 1,000 บาท/ตัว (ราคาปกติ 1,100 บาท)',
            json_encode($result['contents']['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    // ────────────────────────────────────────────────────────
    // Step 2.5: Support Delay Warning Tests
    // ────────────────────────────────────────────────────────

    #[Test]
    public function test_detects_support_delay_message(): void
    {
        $text = "ขอแจ้งให้ทราบก่อนนะครับพี่ ช่วงนี้ทีม Support อาจใช้เวลาซัพพอร์ตนานกว่าปกติหน่อยครับ หากบัญชีมีปัญหาต้องรอคิวนิดนึง ถ้าพี่รับเงื่อนไขตรงนี้ได้ ผมจะดำเนินการจำหน่ายให้ครับผม\n[แจ้งเตือน Support]";

        $this->assertTrue($this->service->isSupportDelayMessage($text));
    }

    #[Test]
    public function test_detects_support_delay_without_tag(): void
    {
        // Real LLM output: no [แจ้งเตือน Support] tag — fallback detection
        $text = 'ช่วงนี้ทีม Support อาจใช้เวลาซัพพอร์ตนานกว่าปกติหน่อยครับ หากบัญชีมีปัญหาต้องรอคิวนิดนึง ถ้าพี่รับเงื่อนไขตรงนี้ได้ ผมจะดำเนินการจำหน่ายให้ครับผม พิมพ์ "ตกลง" ได้เลยครับ';

        $this->assertTrue($this->service->isSupportDelayMessage($text));
    }

    #[Test]
    public function test_detects_support_delay_fallback_with_rอคิว(): void
    {
        $text = 'ทีม Support อาจต้องรอคิวหน่อยครับ พิมพ์ "ตกลง" ได้เลยครับ';

        $this->assertTrue($this->service->isSupportDelayMessage($text));
    }

    #[Test]
    public function test_does_not_detect_support_delay_in_normal_text(): void
    {
        $this->assertFalse($this->service->isSupportDelayMessage('สวัสดีครับ ยินดีต้อนรับ'));
        $this->assertFalse($this->service->isSupportDelayMessage('ทีม Support พร้อมดูแลครับ'));
        $this->assertFalse($this->service->isSupportDelayMessage('แจ้งเตือน'));
        // Has support delay but no "ตกลง" — not a support delay message
        $this->assertFalse($this->service->isSupportDelayMessage('ซัพพอร์ตนานกว่าปกติ'));
        // Has "ตกลง" but no support delay context
        $this->assertFalse($this->service->isSupportDelayMessage('พิมพ์ ตกลง ได้เลยครับ'));
    }

    #[Test]
    public function test_builds_support_delay_flex_normal(): void
    {
        $flex = $this->service->buildSupportDelayFlexMessage(false);

        $this->assertEquals('flex', $flex['type']);
        $this->assertStringContains('แจ้งระยะเวลา Support', $flex['altText']);
        $this->assertEquals('bubble', $flex['contents']['type']);

        // Header should be orange
        $this->assertEquals('#FF6B00', $flex['contents']['header']['backgroundColor']);
        $headerJson = json_encode($flex['contents']['header'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('⏰', $headerJson);
        $this->assertStringNotContains('VIP', $headerJson);

        // Body should have warning text and info box
        $json = json_encode($flex['contents']['body'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('ทีม Support อาจใช้เวลาซัพพอร์ตนานกว่าปกติ', $json);
        $this->assertStringContains('รับเงื่อนไข', $json);

        // Footer should have only ตกลง button (no ยังไม่ตกลง)
        $footerJson = json_encode($flex['contents']['footer'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('ตกลง', $footerJson);
        $this->assertStringNotContains('ยังไม่ตกลง', $footerJson);
        $this->assertStringContains('"type":"message"', $footerJson);
    }

    #[Test]
    public function test_builds_support_delay_flex_vip(): void
    {
        $flex = $this->service->buildSupportDelayFlexMessage(true);

        $this->assertEquals('flex', $flex['type']);

        // Header should be gold
        $this->assertEquals('#D4A017', $flex['contents']['header']['backgroundColor']);
        $headerJson = json_encode($flex['contents']['header'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('👑 VIP', $headerJson);

        // Body should have VIP greeting and priority note
        $json = json_encode($flex['contents']['body'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('ขอบคุณที่อุดหนุนเสมอ', $json);
        $this->assertStringContains('VIP จะได้รับการดูแลเป็นลำดับต้นๆ', $json);

        // Footer should have only ตกลง button (no ยังไม่ตกลง)
        $footerJson = json_encode($flex['contents']['footer'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('ตกลง', $footerJson);
        $this->assertStringNotContains('ยังไม่ตกลง', $footerJson);
    }

    #[Test]
    public function test_try_convert_returns_flex_for_support_delay(): void
    {
        $text = "ขอแจ้งให้ทราบก่อนนะครับพี่ ช่วงนี้ทีม Support อาจใช้เวลาซัพพอร์ตนานกว่าปกติ\n[แจ้งเตือน Support]";

        $result = $this->service->tryConvertToFlex($text);

        $this->assertIsArray($result);
        $this->assertEquals('flex', $result['type']);
        $this->assertEquals('#FF6B00', $result['contents']['header']['backgroundColor']);
    }

    #[Test]
    public function test_try_convert_returns_vip_flex_for_support_delay(): void
    {
        $conversation = new Conversation;
        $conversation->memory_notes = [
            ['type' => 'memory', 'source' => 'vip_auto', 'content' => 'ลูกค้า VIP ประจำ'],
        ];

        $text = "ขอแจ้งให้ทราบก่อนนะครับพี่ ช่วงนี้ทีม Support อาจใช้เวลาซัพพอร์ตนานกว่าปกติ\n[แจ้งเตือน Support]";

        $result = $this->service->tryConvertToFlex($text, $conversation);

        $this->assertIsArray($result);
        $this->assertEquals('flex', $result['type']);
        $this->assertEquals('#D4A017', $result['contents']['header']['backgroundColor']);
        $headerJson = json_encode($result['contents']['header'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('👑 VIP', $headerJson);
    }

    // ────────────────────────────────────────────────────────
    // Step 3: Terms Message Tests
    // ────────────────────────────────────────────────────────

    #[Test]
    public function test_detects_terms_message(): void
    {
        $text = "📋 ก่อนชำระเงิน รบกวนอ่านข้อตกลงครับ\n🔗 https://terms.adsvance.xyz/\nพิมพ์ 'ยอมรับ' หลังอ่านจบครับ";

        $this->assertTrue($this->service->isTermsMessage($text));
    }

    #[Test]
    public function test_detects_terms_with_เงื่อนไข_and_url(): void
    {
        // "เงื่อนไข" alone is too broad — but with URL it triggers via URL fallback
        $text = "รบกวนอ่านเงื่อนไขก่อนนะครับ\nhttps://terms.adsvance.xyz/\nพิมพ์ 'ยอมรับ' หลังอ่านจบ";

        $this->assertTrue($this->service->isTermsMessage($text));
    }

    #[Test]
    public function test_does_not_detect_terms_with_เงื่อนไข_alone(): void
    {
        // "เงื่อนไข" without URL is too broad — should NOT trigger
        $text = 'เงื่อนไขการจัดส่ง ยอมรับได้ค่ะ';

        $this->assertFalse($this->service->isTermsMessage($text));
    }

    #[Test]
    public function test_detects_terms_with_url_fallback(): void
    {
        // LLM omits both "ข้อตกลง" and "เงื่อนไข" but includes TERMS_URL
        $text = "อ่านก่อนนะครับ\nhttps://terms.adsvance.xyz/\nพิมพ์ 'ยอมรับ'";

        $this->assertTrue($this->service->isTermsMessage($text));
    }

    #[Test]
    public function test_detects_terms_message_with_new_terms_url_only(): void
    {
        // Message carrying only the new terms URL (no "ข้อตกลง"/"เงื่อนไข")
        // must still be detected via the URL fallback.
        $text = "ขอให้อ่านตามลิงก์นี้ก่อนนะครับ https://terms.adsvance.xyz/ แล้วพิมพ์ 'ยอมรับ' หลังอ่านจบ";

        $this->assertTrue($this->service->isTermsMessage($text));
    }

    #[Test]
    public function test_does_not_detect_terms_without_keyword(): void
    {
        // Has "ยอมรับ" but no "ข้อตกลง"/"เงื่อนไข"/URL → not a terms message
        $text = "รบกวนอ่านก่อนนะครับ\nพิมพ์ 'ยอมรับ' หลังอ่านจบ";

        $this->assertFalse($this->service->isTermsMessage($text));
    }

    #[Test]
    public function test_does_not_detect_terms_for_payment(): void
    {
        // Has "ยอมรับ" + "ข้อตกลง" BUT also has bank account → should be Step 4
        $text = "ข้อตกลง ยอมรับ\n223-3-24880-3\nรวมยอดโอน: 800 บาท";

        $this->assertFalse($this->service->isTermsMessage($text));
    }

    #[Test]
    public function test_does_not_detect_terms_for_verify(): void
    {
        // Has "ยอมรับ" BUT also has "เงินเข้าแล้ว" → should be Step 5
        $text = "ข้อตกลง ยอมรับ\nเงินเข้าแล้ว 800 บาท";

        $this->assertFalse($this->service->isTermsMessage($text));
    }

    #[Test]
    public function test_does_not_detect_terms_for_verify_tag(): void
    {
        // Has "ยอมรับ" + "ข้อตกลง" BUT also has [ยืนยันชำระเงิน] tag → should be Step 5
        $text = 'ข้อตกลง ยอมรับ [ยืนยันชำระเงิน]';

        $this->assertFalse($this->service->isTermsMessage($text));
    }

    #[Test]
    public function test_builds_terms_flex_structure(): void
    {
        $flex = $this->service->buildTermsFlexMessage();

        $this->assertEquals('flex', $flex['type']);
        $this->assertStringContains('ข้อตกลง', $flex['altText']);
        $this->assertEquals('bubble', $flex['contents']['type']);
        $this->assertArrayHasKey('header', $flex['contents']);
        $this->assertArrayHasKey('body', $flex['contents']);
        $this->assertArrayHasKey('footer', $flex['contents']);

        // Header should be blue
        $this->assertEquals('#0367D3', $flex['contents']['header']['backgroundColor']);

        // Footer should have URI button with fixed terms.adsvance.xyz URL
        $json = json_encode($flex, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContains('uri', $json);
        $this->assertStringContains('terms.adsvance.xyz', $json);
        $this->assertStringContains('อ่านข้อตกลง', $json);
    }

    #[Test]
    public function test_builds_terms_flex_button_links_to_terms_adsvance_xyz(): void
    {
        $flex = $this->service->buildTermsFlexMessage();

        $uri = null;
        array_walk_recursive($flex['contents'], function ($value, $key) use (&$uri): void {
            if ($key === 'uri') {
                $uri = $value;
            }
        });

        $this->assertSame('https://terms.adsvance.xyz/', $uri);
    }

    #[Test]
    public function test_builds_terms_flex_shows_identity_verification_notice_before_separator(): void
    {
        $flex = $this->service->buildTermsFlexMessage();
        $bodyContents = $flex['contents']['body']['contents'];

        $notice = '📌 กฎใหม่: FB อาจขอยืนยันตัวตน/ผู้รับผลประโยชน์ (ความโปร่งใส) หลังยิงแอด — วิธีการทั้งหมดทีมงาน Support จัดการให้ รวมในราคาบัญชีแล้ว ไม่มีค่าใช้จ่ายเพิ่ม';

        $introIndex = null;
        $noticeBoxIndex = null;
        $noticeBox = null;
        $noticeTextNode = null;
        foreach ($bodyContents as $index => $node) {
            if (($node['type'] ?? null) === 'text' && ($node['text'] ?? null) === 'รบกวนอ่านข้อตกลงก่อนนะครับ') {
                $introIndex = $index;
            }
            if (($node['type'] ?? null) !== 'box') {
                continue;
            }
            foreach ($node['contents'] ?? [] as $child) {
                if (($child['type'] ?? null) === 'text' && ($child['text'] ?? null) === $notice) {
                    $noticeBoxIndex = $index;
                    $noticeBox = $node;
                    $noticeTextNode = $child;
                    break 2;
                }
            }
        }

        $this->assertNotNull($noticeBoxIndex, 'Terms body must contain the identity-verification notice');

        // Amber box styling, mirroring the existing blue info-box pattern
        $this->assertEquals('#FFF4E5', $noticeBox['backgroundColor']);
        $this->assertEquals('md', $noticeBox['cornerRadius']);
        $this->assertEquals('md', $noticeBox['paddingAll']);
        $this->assertEquals('lg', $noticeBox['margin']);

        // Text node requirements
        $this->assertEquals('sm', $noticeTextNode['size']);
        $this->assertEquals('#B45309', $noticeTextNode['color']);
        $this->assertTrue($noticeTextNode['wrap']);

        // Buyer must read the notice before tapping "อ่านข้อตกลง" and typing "ยอมรับ":
        // after the intro line, before the separator.
        $this->assertNotNull($introIndex, 'Terms body must keep its intro line');
        $this->assertGreaterThan($introIndex, $noticeBoxIndex);

        $separatorIndex = null;
        foreach ($bodyContents as $index => $node) {
            if (($node['type'] ?? null) === 'separator') {
                $separatorIndex = $index;
                break;
            }
        }
        $this->assertNotNull($separatorIndex, 'Terms body must keep its separator');
        $this->assertLessThan($separatorIndex, $noticeBoxIndex);

        // Support-managed policy (owner rule 2026-12-02): the notice must never
        // tell customers to use their own documents, imply a paid add-on, or
        // suggest they file the verification themselves; JSON stays within
        // LINE's 30,000-byte Flex payload limit.
        $encodedUtf8 = json_encode($flex, JSON_UNESCAPED_UNICODE);
        foreach (['ใช้เอกสาร', 'มีค่าบริการ', 'ยื่นเอง'] as $bannedPhrase) {
            $this->assertStringNotContainsString($bannedPhrase, $encodedUtf8);
        }
        $this->assertLessThan(30000, strlen(json_encode($flex)));
    }

    #[Test]
    public function test_try_convert_returns_flex_for_terms(): void
    {
        $text = "📋 ก่อนชำระเงิน รบกวนอ่านข้อตกลงครับ\n🔗 https://terms.adsvance.xyz/\nพิมพ์ 'ยอมรับ' หลังอ่านจบครับ";

        $result = $this->service->tryConvertToFlex($text);

        $this->assertIsArray($result);
        $this->assertEquals('flex', $result['type']);
        $this->assertEquals('bubble', $result['contents']['type']);
        $this->assertEquals('#0367D3', $result['contents']['header']['backgroundColor']);
    }

    // ────────────────────────────────────────────────────────
    // Step 3: Identity-verification notice on cart contents
    // (Page/เฟสไก่ cannot run ads — a Page/เฟสไก่-only order hides the notice)
    // ────────────────────────────────────────────────────────

    private function termsText(): string
    {
        return "📋 ก่อนชำระเงิน รบกวนอ่านข้อตกลงครับ\n🔗 https://terms.adsvance.xyz/\nพิมพ์ 'ยอมรับ' หลังอ่านจบครับ";
    }

    private function flexJson(array $flex): string
    {
        return json_encode($flex, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function conversationWithBotMessage(string $content): Conversation
    {
        return $this->conversationWithBotMessages([$content]);
    }

    /**
     * Seed bot messages oldest → newest (the idv scan reads latest id first).
     *
     * @param  list<string>  $contents
     */
    private function conversationWithBotMessages(array $contents): Conversation
    {
        $conversation = Conversation::factory()->create();
        foreach ($contents as $content) {
            Message::factory()->create([
                'conversation_id' => $conversation->id,
                'sender' => 'bot',
                'type' => 'text',
                'content' => $content,
            ]);
        }

        return $conversation;
    }

    /**
     * Real catalogue rows (slugs/aliases from ProductStockSeeder, prices from
     * the 2026-07-31 price migration: Personal/BM 1100, Page 199, G3D 50).
     */
    private function seedCatalogue(): void
    {
        ProductStock::create([
            'name' => 'Nolimit Level Up+ Personal',
            'slug' => 'personal',
            'aliases' => ['Personal'],
            'in_stock' => false,
            'display_order' => 0,
            'stock_code' => 'NLMP',
            'delivery_method' => 'stock',
            'price' => 1100,
        ]);
        ProductStock::create([
            'name' => 'Nolimit Level Up+ BM',
            'slug' => 'bm',
            'aliases' => ['BM'],
            'in_stock' => false,
            'display_order' => 1,
            'stock_code' => 'NLMBM',
            'delivery_method' => 'stock',
            'price' => 1100,
        ]);
        ProductStock::create([
            'name' => 'Page',
            'slug' => 'page',
            'aliases' => ['เพจ', 'fanpage'],
            'in_stock' => true,
            'display_order' => 2,
            'price' => 199,
        ]);
        ProductStock::create([
            'name' => 'G3D',
            'slug' => 'g3d',
            'aliases' => ['ไก่'],
            'in_stock' => true,
            'display_order' => 3,
            'price' => 50,
        ]);
    }

    #[Test]
    public function test_terms_flex_hides_idv_notice_for_page_only_order(): void
    {
        $this->seedCatalogue();
        $conversation = $this->conversationWithBotMessage(
            'เพิ่ม Page 1 เพจ ลงตะกร้าแล้วครับ รวม 199 บาทครับ ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ'
        );

        $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

        $this->assertIsArray($result);
        $this->assertStringNotContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_hides_idv_notice_for_g3d_only_order(): void
    {
        // Real prod cart text (owner quote, 2026-11-10)
        $this->seedCatalogue();
        $conversation = $this->conversationWithBotMessage(
            'เพิ่มเฟสไก่ (G3D) 1 ตัว ลงตะกร้าแล้วครับ รวม 50 บาทครับ ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ'
        );

        $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

        $this->assertIsArray($result);
        $this->assertStringNotContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_hides_idv_notice_for_page_and_g3d_order(): void
    {
        $this->seedCatalogue();
        $conversation = $this->conversationWithBotMessage(
            'เพิ่ม Page 1 เพจ และเฟสไก่ (G3D) 1 ตัว ลงตะกร้าแล้วครับ รวม 249 บาทครับ ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ'
        );

        $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

        $this->assertIsArray($result);
        $this->assertStringNotContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_for_mixed_order(): void
    {
        // Real prod cart text (owner quote, 2026-11-10): Nolimit runs ads → notice stays
        $this->seedCatalogue();
        $fuller = $this->conversationWithBotMessage(
            'Nolimit Level Up+ Personal (เติมเงิน) 1 ตัว = 1,000 บาท Page 1 ตัว = 199 บาท รวม 1,199 บาท ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ'
        );

        $result = $this->service->tryConvertToFlex($this->termsText(), $fuller);

        $this->assertIsArray($result);
        $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result));

        // Verbatim owner quote (truncated "รวม 1,199") — unparseable → safe default: show
        $verbatim = $this->conversationWithBotMessage(
            'Nolimit Level Up+ Personal (เติมเงิน) 1 ตัว = 1,000 บาท Page 1 ตัว = 199 บาท รวม 1,199'
        );

        $result = $this->service->tryConvertToFlex($this->termsText(), $verbatim);

        $this->assertIsArray($result);
        $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_without_conversation(): void
    {
        $result = $this->service->tryConvertToFlex($this->termsText());

        $this->assertIsArray($result);
        $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_when_newest_confirm_adds_nolimit_after_page_cart(): void
    {
        // Reviewer round-1 case A: newest cart message adds Nolimit (unreadable names,
        // no qty). The scan must stop there — falling through to the older Page-only
        // cart would hide the notice for an order that runs ads.
        $this->seedCatalogue();
        $conversation = $this->conversationWithBotMessages([
            'เพิ่ม Page 1 เพจ ลงตะกร้าแล้วครับ รวม 199 บาทครับ ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ',
            'เพิ่ม Nolimit Level Up+ BM ลงตะกร้าแล้วครับ รวม 1,299 บาทครับ ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ',
        ]);

        $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

        $this->assertIsArray($result);
        $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_when_page_upsell_total_carries_earlier_nolimit(): void
    {
        // Reviewer round-1 case B: the Page one-liner names only the Page just added,
        // but its total (1,299) still carries the earlier Nolimit. Price parity must
        // fail (1 × 199 ≠ 1,299) → notice stays.
        $this->seedCatalogue();
        $conversation = $this->conversationWithBotMessages([
            'เพิ่ม Nolimit Level Up+ BM 1 ตัว ลงตะกร้าแล้วครับ รวม 1,100 บาทครับ ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ',
            'เพิ่ม Page 1 เพจ ลงตะกร้าแล้วครับ รวม 1,299 บาทครับ ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ',
        ]);

        $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

        $this->assertIsArray($result);
        $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_when_newest_confirm_is_switch_to_nolimit(): void
    {
        // Reviewer round-1 case F: "เปลี่ยนเป็น Nolimit แทน" supersedes the earlier
        // Page-only summary. The newest confirm is unreadable → show; no fall-through
        // to the older Page cart.
        $this->seedCatalogue();
        $conversation = $this->conversationWithBotMessages([
            'Page x1 - 199 บาท รวม 199 บาท ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ',
            'เปลี่ยนเป็น Nolimit Level Up+ BM แทนแล้วครับ รวม 1,100 บาท ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ',
        ]);

        $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

        $this->assertIsArray($result);
        $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_hides_idv_notice_when_complete_page_cart_matches_total(): void
    {
        $this->seedCatalogue();
        foreach ([
            "1. Page = 199 บาท\nรวม: 199 บาท",
            "- Page x2 - 398 บาท\nรวม 398 บาท",
            "- Page x1 - 199 บาท\n- G3D x1 - 50 บาท\nรวม 249 บาท",
            'เพิ่ม Page 1 เพจ ลงตะกร้าแล้วครับ ราคา 199 บาท รวมทั้งหมด 199 บาท',
        ] as $cart) {
            $conversation = $this->conversationWithBotMessage(
                $cart.' ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ'
            );

            $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

            $this->assertIsArray($result);
            $this->assertStringNotContainsString('📌 กฎใหม่', $this->flexJson($result), $cart);
        }
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_when_upsell_unit_price_precedes_cart_total(): void
    {
        $this->seedCatalogue();
        // G1–G3: the 199-baht unit price must not replace the 1,299-baht cart total.
        foreach ([
            'เพิ่ม Page 1 เพจ ราคา 199 บาท ลงตะกร้าแล้วครับ รวม 1,299 บาท',
            'เพิ่ม Page 1 เพจ ลงตะกร้าแล้วครับ ราคา 199 บาท รวมทั้งหมด 1,299 บาท',
            'เพิ่ม Page 1 เพจ (ราคา 199 บาท) ลงตะกร้าแล้วครับ รวม 1,299 บาท',
        ] as $latest) {
            $conversation = $this->conversationWithBotMessages([
                'เพิ่ม Nolimit Level Up+ BM 1 ตัว ลงตะกร้าแล้วครับ รวม 1,100 บาท ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ',
                $latest.' ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ',
            ]);

            $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

            $this->assertIsArray($result);
            $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result), $latest);
        }
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_when_numbered_items_do_not_cover_cart_total(): void
    {
        $this->seedCatalogue();
        $conversation = $this->conversationWithBotMessages([
            'เพิ่ม Nolimit Level Up+ BM 1 ตัว ลงตะกร้าแล้วครับ รวม 1,100 บาท ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ',
            "เพิ่มลงตะกร้าแล้วครับ\n1. Page = 199 บาท\nรวม: 1,299 บาท ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ",
        ]);

        $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

        $this->assertIsArray($result);
        $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_when_primary_item_exceeds_catalogue_price(): void
    {
        $this->seedCatalogue();
        // X1/X8/X12: generic Nolimit has no catalogue alias. Subtotals alone match
        // 1,299, but one Page costs 199, so this is not proof of a Page-only cart.
        foreach ([
            "- Nolimit + Page x1 - 1,299 บาท\nรวม 1,299 บาท",
            "- Nolimit พร้อม Page x1 - 1,299 บาท\nรวม 1,299 บาท",
            "- Nolimit เติมเงิน + เพจ - 1,299 บาท\nรวม 1,299 บาท",
        ] as $cart) {
            $conversation = $this->conversationWithBotMessage(
                $cart.' ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ'
            );

            $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

            $this->assertIsArray($result);
            $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result), $cart);
        }
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_when_primary_item_catalogue_price_is_missing(): void
    {
        $this->seedCatalogue();
        ProductStock::where('slug', 'page')->update(['price' => null]);
        $conversation = $this->conversationWithBotMessage(
            "- Page x1 - 199 บาท\nรวม 199 บาท ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ"
        );

        $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

        $this->assertIsArray($result);
        $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    #[Test]
    public function test_terms_flex_shows_idv_notice_when_one_item_name_matches_multiple_products(): void
    {
        $this->seedCatalogue();
        $conversation = $this->conversationWithBotMessage(
            "- Nolimit BM + Page x1 - 199 บาท\nรวม 199 บาท ถูกต้องไหมครับ? พิมพ์ “ยืนยัน” ได้เลยครับ"
        );

        $result = $this->service->tryConvertToFlex($this->termsText(), $conversation);

        $this->assertIsArray($result);
        $this->assertStringContainsString('📌 กฎใหม่', $this->flexJson($result));
    }

    // ────────────────────────────────────────────────────────
    // Step 5: Verify Success Message Tests
    // ────────────────────────────────────────────────────────

    #[Test]
    public function test_detects_verify_success_message(): void
    {
        $text = "เงินเข้าแล้ว 1,600 บาท ✅\nออเดอร์:\n• Nolimit Level Up+ BM ×2\nส่งใน 5-10 นาที 📦\nขอบคุณครับ 🙏\n[ยืนยันชำระเงิน]";

        $this->assertTrue($this->service->isVerifySuccessMessage($text));

        // Decimal amount (e.g. 50.00)
        $textDecimal = "เงินเข้าแล้ว 50.00 บาท ✅\nออเดอร์:\n- G3D x1\nส่งใน 5-10 นาที\nขอบคุณครับ\n[ยืนยันชำระเงิน]";
        $this->assertTrue($this->service->isVerifySuccessMessage($textDecimal));
    }

    #[Test]
    public function test_detects_verify_without_tag(): void
    {
        // LLM omits [ยืนยันชำระเงิน] tag — should still detect from content
        $text = "เงินเข้าแล้ว 1,600 บาท ✅\nขอบคุณครับ 🙏";

        $this->assertTrue($this->service->isVerifySuccessMessage($text));
    }

    #[Test]
    public function test_does_not_detect_verify_without_amount(): void
    {
        // Has tag but no amount pattern
        $text = 'ยืนยันแล้ว [ยืนยันชำระเงิน]';

        $this->assertFalse($this->service->isVerifySuccessMessage($text));
    }

    #[Test]
    public function test_parses_verify_data(): void
    {
        $text = "เงินเข้าแล้ว 1,600 บาท ✅\nออเดอร์:\n• Nolimit Level Up+ BM ×2\n• Nolimit Personal\nส่งใน 5-10 นาที 📦\nขอบคุณครับ 🙏\n[ยืนยันชำระเงิน]";

        $data = $this->service->parseVerifyData($text);

        $this->assertNotNull($data);
        $this->assertEquals('1,600', $data['amount']);
        $this->assertCount(2, $data['items']);
        $this->assertEquals('Nolimit Level Up+ BM ×2', $data['items'][0]);
        $this->assertEquals('Nolimit Personal', $data['items'][1]);
        $this->assertEquals('5-10 นาที 📦', $data['delivery']);
    }

    #[Test]
    public function test_parses_verify_data_minimal(): void
    {
        $text = "เงินเข้าแล้ว 800 บาท ✅\nขอบคุณครับ 🙏\n[ยืนยันชำระเงิน]";

        $data = $this->service->parseVerifyData($text);

        $this->assertNotNull($data);
        $this->assertEquals('800', $data['amount']);
        $this->assertEmpty($data['items']);
        $this->assertNull($data['delivery']);
    }

    #[Test]
    public function test_parses_verify_data_decimal_amount(): void
    {
        $text = "เงินเข้าแล้ว 50.00 บาท ✅\nออเดอร์:\n- G3D x1\nส่งใน 5-10 นาที\nขอบคุณครับ\n[ยืนยันชำระเงิน]";

        $data = $this->service->parseVerifyData($text);

        $this->assertNotNull($data);
        $this->assertEquals('50.00', $data['amount']);
        $this->assertCount(1, $data['items']);
        $this->assertEquals('G3D x1', $data['items'][0]);
    }

    #[Test]
    public function test_builds_verify_flex_structure(): void
    {
        $data = [
            'amount' => '1,600',
            'items' => ['Nolimit Level Up+ BM ×2'],
            'delivery' => '5-10 นาที',
        ];

        $flex = $this->service->buildVerifyFlexMessage($data);

        $this->assertEquals('flex', $flex['type']);
        $this->assertStringContains('1,600 บาท', $flex['altText']);
        $this->assertStringContains('[ยืนยันชำระเงิน]', $flex['altText']);
        $this->assertEquals('bubble', $flex['contents']['type']);

        // Header should be green with subtitle
        $this->assertEquals('#1DB446', $flex['contents']['header']['backgroundColor']);
        $headerJson = json_encode($flex['contents']['header'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('ยืนยันชำระเงินสำเร็จ', $headerJson);
        $this->assertStringContains('ระบบตรวจสอบเรียบร้อยแล้ว', $headerJson);

        // Body should contain centered amount, items in box, delivery, and support contact
        $json = json_encode($flex, JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('เงินเข้าเรียบร้อย', $json);
        $this->assertStringContains('1,600 บาท', $json);
        $this->assertStringContains('📋 รายการสินค้า', $json);
        $this->assertStringContains('Nolimit Level Up+ BM ×2', $json);
        $this->assertStringContains('จัดส่งภายใน 5-10 นาที', $json);
        $this->assertStringContains('@743ddeqy', $json);
        $this->assertStringContains('ขอบคุณ', $json);
        $this->assertStringContains('กัปตันแอด', $json);
    }

    #[Test]
    public function test_try_convert_returns_flex_for_verify_success(): void
    {
        $text = "เงินเข้าแล้ว 1,600 บาท ✅\nออเดอร์:\n• Nolimit Level Up+ BM ×2\nส่งใน 5-10 นาที 📦\nขอบคุณครับ 🙏\n[ยืนยันชำระเงิน]";

        $result = $this->service->tryConvertToFlex($text);

        $this->assertIsArray($result);
        $this->assertEquals('flex', $result['type']);
        $this->assertEquals('bubble', $result['contents']['type']);
        $this->assertEquals('#1DB446', $result['contents']['header']['backgroundColor']);
        // altText must contain trigger tag for FlowPluginService
        $this->assertStringContains('[ยืนยันชำระเงิน]', $result['altText']);
    }

    // ────────────────────────────────────────────────────────
    // VIP Detection & Styling Tests
    // ────────────────────────────────────────────────────────

    #[Test]
    public function test_does_not_trust_vip_keyword_in_unstructured_note(): void
    {
        $conversation = new Conversation;
        $conversation->memory_notes = ['ลูกค้า VIP เคยซื้อ Nolimit 3 ครั้ง'];

        $this->assertFalse($this->service->isVipConversation($conversation));
    }

    #[Test]
    public function test_detects_vip_from_memory_notes_object(): void
    {
        // Production format: explicit source written by VipDetectionService
        $conversation = new Conversation;
        $conversation->memory_notes = [
            [
                'id' => 'test-uuid',
                'type' => 'memory',
                'source' => 'vip_auto',
                'content' => 'ซื้อยืนยันแล้ว 3 ครั้ง',
                'created_at' => '2026-01-16T05:26:19.002451Z',
            ],
        ];

        $this->assertTrue($this->service->isVipConversation($conversation));
    }

    #[Test]
    public function test_detects_manual_vip_source(): void
    {
        $conversation = new Conversation;
        $conversation->memory_notes = [[
            'type' => 'memory',
            'source' => 'vip_manual',
            'content' => 'ดูแลเป็นพิเศษ',
        ]];

        $this->assertTrue($this->service->isVipConversation($conversation));
    }

    #[Test]
    public function test_not_vip_without_keyword(): void
    {
        $conversation = new Conversation;
        $conversation->memory_notes = ['ลูกค้าใหม่ สนใจ Nolimit'];

        $this->assertFalse($this->service->isVipConversation($conversation));
    }

    #[Test]
    public function test_not_vip_object_without_keyword(): void
    {
        $conversation = new Conversation;
        $conversation->memory_notes = [
            ['type' => 'memory', 'content' => 'ลูกค้าใหม่ สนใจ Nolimit'],
        ];

        $this->assertFalse($this->service->isVipConversation($conversation));
    }

    #[Test]
    public function test_not_vip_with_null_conversation(): void
    {
        $this->assertFalse($this->service->isVipConversation(null));
    }

    #[Test]
    public function test_not_vip_with_empty_memory_notes(): void
    {
        $conversation = new Conversation;
        $conversation->memory_notes = [];

        $this->assertFalse($this->service->isVipConversation($conversation));
    }

    #[Test]
    public function test_not_vip_with_non_string_memory_notes(): void
    {
        $conversation = new Conversation;
        $conversation->memory_notes = [['type' => 'vip'], null, 123];

        $this->assertFalse($this->service->isVipConversation($conversation));
    }

    #[Test]
    public function test_payment_flex_vip_has_gold_header(): void
    {
        $data = [
            'items' => [['name' => 'Nolimit Level Up+ BM', 'total' => '800']],
            'total' => '800',
        ];

        $flex = $this->service->buildFlexMessage($data, true);

        $this->assertEquals('#D4A017', $flex['contents']['header']['backgroundColor']);
        $headerJson = json_encode($flex['contents']['header'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('👑 VIP', $headerJson);
        $this->assertStringContains('สรุปรายการสั่งซื้อ', $headerJson);
    }

    #[Test]
    public function test_payment_flex_normal_has_green_header(): void
    {
        $data = [
            'items' => [],
            'total' => '800',
        ];

        $flex = $this->service->buildFlexMessage($data, false);

        $this->assertEquals('#1DB446', $flex['contents']['header']['backgroundColor']);
        $headerJson = json_encode($flex['contents']['header'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('สรุปรายการสั่งซื้อ', $headerJson);
        $this->assertStringNotContains('VIP', $headerJson);
    }

    #[Test]
    public function test_verify_flex_vip_has_gold_header(): void
    {
        $data = [
            'amount' => '1,600',
            'items' => ['Nolimit Level Up+ BM ×2'],
            'delivery' => '5-10 นาที',
        ];

        $flex = $this->service->buildVerifyFlexMessage($data, true);

        $this->assertEquals('#D4A017', $flex['contents']['header']['backgroundColor']);
        $headerJson = json_encode($flex['contents']['header'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('👑 VIP', $headerJson);
        $this->assertStringContains('ยืนยันชำระเงินสำเร็จ', $headerJson);

        // Footer should mention VIP
        $footerJson = json_encode($flex['contents']['footer'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContains('VIP', $footerJson);
    }

    #[Test]
    public function test_verify_flex_normal_has_green_header(): void
    {
        $data = [
            'amount' => '800',
            'items' => [],
            'delivery' => null,
        ];

        $flex = $this->service->buildVerifyFlexMessage($data, false);

        $this->assertEquals('#1DB446', $flex['contents']['header']['backgroundColor']);
        $footerJson = json_encode($flex['contents']['footer'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContains('VIP', $footerJson);
    }

    #[Test]
    public function test_try_convert_with_vip_conversation_returns_gold_flex(): void
    {
        $conversation = new Conversation;
        $conversation->memory_notes = [
            ['type' => 'memory', 'source' => 'vip_auto', 'content' => 'ลูกค้า VIP ประจำ'],
        ];

        $text = <<<'TEXT'
        สรุปรายการสั่งซื้อ
        1. Nolimit Level Up+ BM 800 บาท

        รวมยอดโอน: 800 บาท

        โอนเข้าบัญชี
        223-3-24880-3
        TEXT;

        $result = $this->service->tryConvertToFlex($text, $conversation);

        $this->assertIsArray($result);
        $this->assertEquals('#D4A017', $result['contents']['header']['backgroundColor']);
    }

    #[Test]
    public function test_try_convert_without_conversation_returns_green_flex(): void
    {
        $text = <<<'TEXT'
        สรุปรายการสั่งซื้อ
        1. Nolimit Level Up+ BM 800 บาท

        รวมยอดโอน: 800 บาท

        โอนเข้าบัญชี
        223-3-24880-3
        TEXT;

        $result = $this->service->tryConvertToFlex($text);

        $this->assertIsArray($result);
        $this->assertEquals('#1DB446', $result['contents']['header']['backgroundColor']);
    }

    /**
     * Helper: assert string contains substring (PHPUnit 10+ compatible).
     */
    private function assertStringContains(string $needle, string $haystack): void
    {
        $this->assertStringContainsString($needle, $haystack);
    }

    private function assertStringNotContains(string $needle, string $haystack): void
    {
        $this->assertStringNotContainsString($needle, $haystack);
    }
}
