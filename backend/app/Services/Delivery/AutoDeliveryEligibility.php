<?php

namespace App\Services\Delivery;

use App\Models\AccountDelivery;
use App\Models\AccountDeliveryItem;
use App\Services\Payment\SlipReplyText;
use Illuminate\Support\Carbon;

/**
 * ด่านตายตัว G1–G7 ของระบบส่งของแทนคน — โค้ดตัดสิน 100% ไม่ผ่านแม้ข้อเดียว
 * = หยุดทันที ไม่เรียก Decisions API และห้ามส่งเอง (แผน §1.2 ข)
 *
 * ไม่มี HTTP ไม่มีเรียก StockPoolService::getReserved() — อ่านเฉพาะแถวที่จองแล้ว
 * G0 (สวิตช์/สถานะงาน) เป็นหน้าที่ของ ProcessAutoDelivery ที่อ่านโหมดสดจากฐานก่อนเรียก
 */
class AutoDeliveryEligibility
{
    public const REASON_OK = 'ok';

    public const REASON_MANUAL_CONFIRMED = 'manual_confirmed';

    public const REASON_SLIP_NOT_PASSED = 'slip_not_passed';

    public const REASON_ORDER_SOURCE_CONFIRM = 'order_source_confirm';

    public const REASON_ORDER_SOURCE_LLM = 'order_source_llm';

    public const REASON_ORDER_SOURCE_UNKNOWN = 'order_source_unknown';

    public const REASON_SLIP_TOO_OLD = 'slip_too_old';

    public const REASON_DUPLICATE_30M = 'duplicate_30m';

    public const REASON_NO_ITEMS = 'no_items';

    public const REASON_SHORTAGE = 'shortage';

    public const REASON_UNMAPPED = 'unmapped';

    public const REASON_QTY_CAPPED = 'qty_capped';

    public const REASON_ITEMS_NOT_RESERVED = 'items_not_reserved';

    public const REASON_MANUAL_ITEM = 'manual_item';

    public const REASON_UNKNOWN_ITEM_KIND = 'unknown_item_kind';

    public const REASON_OVER_AUTO_QTY_CAP = 'over_auto_qty_cap';

    public const REASON_AMOUNT_INVALID = 'amount_invalid';

    public const REASON_OVER_AUTO_AMOUNT_CAP = 'over_auto_amount_cap';

    public const REASON_CLOSED_HOURS = 'closed_hours';

    public const REASON_NON_LINE_CHANNEL = 'non_line_channel';

    public const REASON_HANDOVER_ACTIVE = 'handover_active';

    /**
     * ป้ายเหตุผลภาษาไทยสั้น ๆ บนการ์ด Telegram (จุดแก้ 6 ของใบสั่ง: ห้ามแสดงรหัสเหตุผล)
     * — ตารางเดียวที่การ์ดและเทสต์ใช้ร่วมกัน
     */
    private const LABELS = [
        self::REASON_OK => '',
        self::REASON_MANUAL_CONFIRMED => 'คนยืนยันการโอนเอง — ให้คนกดส่ง',
        self::REASON_SLIP_NOT_PASSED => 'สลิปยังไม่ผ่านหรือไม่มีเลขอ้างอิง — ให้คนเช็คก่อน',
        self::REASON_ORDER_SOURCE_CONFIRM => 'ยอดมาจากข้อความที่ลูกค้ายืนยันเอง — ให้คนกดส่ง',
        self::REASON_ORDER_SOURCE_LLM => 'ระบบเดาออเดอร์จากแชท — ให้คนเช็คก่อนส่ง',
        self::REASON_ORDER_SOURCE_UNKNOWN => 'ไม่พบว่ายอดนี้สั่งสินค้าอะไร — ให้คนเช็คก่อนส่ง',
        self::REASON_SLIP_TOO_OLD => 'สลิปค้างนาน — เช็คแชทก่อนว่าส่งของไปแล้วหรือยัง',
        self::REASON_DUPLICATE_30M => 'มียอดเดียวกันใน 30 นาที — เช็คว่าเงินก้อนเดิมหรือซื้อซ้ำ',
        self::REASON_NO_ITEMS => 'ไม่มีรายการสินค้า — ให้คนเช็คก่อนส่ง',
        self::REASON_SHORTAGE => 'ของบางชิ้นหมด — ให้คนส่งเองส่วนที่เหลือ',
        self::REASON_UNMAPPED => 'มีสินค้าที่ไม่รู้จัก — ให้คนเช็คก่อนส่ง',
        self::REASON_QTY_CAPPED => 'มีรายการถูกตัดจำนวน — ให้คนเช็คก่อนส่ง',
        self::REASON_ITEMS_NOT_RESERVED => 'รายการบางชิ้นยังไม่จองสำเร็จ — ให้คนเช็คก่อนส่ง',
        self::REASON_MANUAL_ITEM => 'มีรายการที่ต้องส่งเองในแชท — ให้คนกดส่ง',
        self::REASON_UNKNOWN_ITEM_KIND => 'มีชนิดรายการที่ไม่รู้จัก — ให้คนเช็คก่อนส่ง',
        self::REASON_OVER_AUTO_QTY_CAP => 'จำนวนบัญชีเกินเพดานส่งเอง (9 บัญชี) — ให้คนกดส่ง',
        self::REASON_AMOUNT_INVALID => 'ยอดเงินไม่ตรงหรือผิดปกติ — ให้คนเช็คก่อนส่ง',
        self::REASON_OVER_AUTO_AMOUNT_CAP => 'ยอดเงินเกินเพดานส่งเอง (5,000 บาท) — ให้คนกดส่ง',
        self::REASON_CLOSED_HOURS => 'ตอนร้านปิด — จองไว้ให้คนกดตอนร้านเปิด',
        self::REASON_NON_LINE_CHANNEL => 'ไม่ใช่แชท LINE — ให้คนเช็คก่อนส่ง',
        self::REASON_HANDOVER_ACTIVE => 'แอดมินกำลังคุยอยู่ในแชท — ให้คนกดส่ง',
    ];

    public function __construct(private readonly SlipReplyText $slipReplyText) {}

    /**
     * @return array{eligible: bool, reason: string, label: string}
     */
    public function evaluate(AccountDelivery $delivery, bool $hasDuplicateWarning = false): array
    {
        $reason = $this->reason($delivery, $hasDuplicateWarning);

        return [
            'eligible' => $reason === self::REASON_OK,
            'reason' => $reason,
            'label' => self::labelFor($reason),
        ];
    }

    /** ป้ายภาษาไทยของเหตุผลใด ๆ — เหตุผลที่ไม่รู้จักได้ป้ายกลาง (ไม่รักรหัส) */
    public static function labelFor(string $reason): string
    {
        return self::LABELS[$reason] ?? 'ระบบไม่มั่นใจ — ให้คนเช็คก่อนส่ง';
    }

    private function reason(AccountDelivery $delivery, bool $hasDuplicateWarning): string
    {
        // G1 — รับเฉพาะสลิปผ่าน EasySlip ที่มีเลขอ้างอิงและใบสรุปยอด (ตัด confirm/llm/manual)
        $slip = $delivery->slipVerification;
        if ($slip === null || $slip->status !== 'passed' || trim((string) $slip->trans_ref) === '') {
            return $slip !== null && $slip->status === 'manual_confirmed'
                ? self::REASON_MANUAL_CONFIRMED
                : self::REASON_SLIP_NOT_PASSED;
        }
        if ($slip->order_source === 'confirm') {
            return self::REASON_ORDER_SOURCE_CONFIRM;
        }
        if ($slip->order_source === 'llm') {
            return self::REASON_ORDER_SOURCE_LLM;
        }
        if ($slip->order_source !== 'summary') {
            return self::REASON_ORDER_SOURCE_UNKNOWN;
        }

        // G1b — งานต้องไม่ค้างคิวนาน: นับจากเวลาที่ *เก่าที่สุด* ระหว่างเวลาที่ลูกค้าส่งสลิป
        // (messages.event_timestamp ของข้อความสลิป — มิลลิวินาที) กับเวลาที่ระบบตรวจเสร็จ
        // (created_at ของแถวสลิป) ถึงตอนตัดสิน เกินเพดาน = คนอาจส่งของในแชทไปแล้วโดยไม่ได้กดปุ่ม
        // → ให้คนเช็คแทน (ไม่ส่งเอง) ห้ามวัดจาก created_at ของแถวงานส่งของ (แถวอาจเพิ่งสร้างเมื่อ
        // คิวฟื้น) และถ้าหาเวลาจาก LINE ไม่เจอ (ไม่มีข้อความสลิป/ไม่มี event_timestamp) หรือแถว
        // สลิปไม่มีเวลา = ให้คนกดเช่นกัน (ตัดสินความสดไม่ได้). ไม่เช็กอายุซ้ำหลัง decision — มีเวลาจำกัด 8 วิ
        $customerSentAtMs = $slip->message?->event_timestamp;
        if ($customerSentAtMs === null || $slip->created_at === null) {
            return self::REASON_SLIP_TOO_OLD;
        }
        $customerSentAt = Carbon::createFromTimestampMs($customerSentAtMs);
        $oldest = $customerSentAt->lt($slip->created_at) ? $customerSentAt : $slip->created_at;
        $maxAgeMinutes = (float) config('delivery.auto_send.max_age_minutes', 15);
        if ($maxAgeMinutes > 0 && $oldest->diffInSeconds(now()) / 60 > $maxAgeMinutes) {
            return self::REASON_SLIP_TOO_OLD;
        }

        // G2 — ยอดซ้ำในหน้าต่าง 30 นาที (ผู้เรียกคิดจากเงื่อนไขเดียวกับ recentDuplicateDelivery)
        if ($hasDuplicateWarning) {
            return self::REASON_DUPLICATE_30M;
        }

        // G3 — ของต้องจองครบ 100% ไม่มีของหมด ไม่รู้จักสินค้า หรือถูกตัดจำนวน
        $items = $delivery->items;
        if ($items->isEmpty()) {
            return self::REASON_NO_ITEMS;
        }
        foreach ($items as $item) {
            if ($item->status === AccountDeliveryItem::ST_SHORTAGE) {
                return self::REASON_SHORTAGE;
            }
            if ($item->status === AccountDeliveryItem::ST_UNMAPPED) {
                return self::REASON_UNMAPPED;
            }
        }
        foreach ($items as $item) {
            if ($item->requested_qty !== null) {
                return self::REASON_QTY_CAPPED;
            }
        }
        foreach ($items as $item) {
            if ($item->status !== AccountDeliveryItem::ST_RESERVED) {
                return self::REASON_ITEMS_NOT_RESERVED;
            }
            if ($item->kind === AccountDeliveryItem::KIND_MANUAL) {
                return self::REASON_MANUAL_ITEM;
            }
            // จุดแก้ 3 ของใบสั่งแก้ 2: ด่านตายตัวรับเฉพาะชนิดที่รู้จักวิธีส่ง (stock/support_link)
            // ชนิดอื่น (ข้อมูลผิดรูป) ต้องหยุดให้คนตรวจ ไม่ใช่ปล่อยผ่านเพราะไม่รู้วิธีส่ง
            if (! in_array($item->kind, [AccountDeliveryItem::KIND_STOCK, AccountDeliveryItem::KIND_SUPPORT_LINK], true)) {
                return self::REASON_UNKNOWN_ITEM_KIND;
            }
        }

        // G4 — บัญชี ≤ เพดานส่งเอง (บังคับไม่เกิน split_from-1 เพื่อให้จบใน 1 push)
        $stockQty = (int) $items->where('kind', AccountDeliveryItem::KIND_STOCK)->sum('qty');
        $cap = min(
            max(1, (int) config_int('delivery.auto_send.max_stock_qty', 9)),
            max(1, (int) config_int('delivery.split_from', 10) - 1),
        );
        if ($stockQty > $cap) {
            return self::REASON_OVER_AUTO_QTY_CAP;
        }

        // G5 — ยอดต้องมากกว่า 0 ตรงกับสลิปภายใน tolerance และไม่เกินเพดาน
        $amount = $delivery->amount;
        $slipAmount = $slip->amount;
        if ($amount === null || $amount <= 0 || $slipAmount === null) {
            return self::REASON_AMOUNT_INVALID;
        }
        $tolerance = (float) ($delivery->bot?->settings?->slip_amount_tolerance ?? 0);
        if (abs($amount - $slipAmount) > $tolerance) {
            return self::REASON_AMOUNT_INVALID;
        }
        $maxAmount = (float) config('delivery.auto_send.max_amount', 5000);
        if ($maxAmount > 0 && $amount > $maxAmount) {
            return self::REASON_OVER_AUTO_AMOUNT_CAP;
        }

        // G6 — ร้านต้องเปิด (จุดแก้ 1 ของใบสั่ง: ไม่มีทางเลี่ยง — ร้านปิด = ให้คนกดเสมอ)
        $bot = $delivery->bot;
        if ($bot === null || $this->slipReplyText->isClosed($bot)) {
            return self::REASON_CLOSED_HOURS;
        }

        // G7 — แชท LINE จริง ไม่ใช่ห้องที่แอดมินกำลังคุยอยู่
        $conversation = $delivery->conversation;
        if ($conversation === null || $conversation->channel_type !== 'line' || empty($conversation->external_customer_id)) {
            return self::REASON_NON_LINE_CHANNEL;
        }
        if ($conversation->is_handover) {
            return self::REASON_HANDOVER_ACTIVE;
        }

        return self::REASON_OK;
    }
}
