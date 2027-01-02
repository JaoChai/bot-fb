<?php

namespace App\Services\Payment;

use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\SlipVerification;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SlipVerificationService
{
    private const VERIFY_URL = 'https://api.easyslip.com/v2/verify/bank';

    // เคสที่ควรเตือนแรง 🚨 + ต้องกดยืนยัน 2 ชั้น (มีแนวโน้มโกงจริง)
    // amount_mismatch ไม่รวม — ยอดไม่ตรงมักเกิดจากบอทสรุปยอดผิด/จ่ายมัดจำ ไม่ใช่โกง จึงเตือนแบบ ⚠️ กดตรง
    private const FRAUD_REASONS = ['fake', 'duplicate', 'wrong_account'];

    private const FAIL_REASON_LABELS = [
        'fake' => 'ไม่พบธุรกรรมในระบบธนาคาร (อาจเป็นสลิปปลอม)',
        'pending' => 'สลิปกำลังรอธนาคารประมวลผล (โอนไม่ถึง 5 นาที) — รอสักครู่แล้วตรวจอีกครั้ง',
        'duplicate' => 'สลิปซ้ำ (เคยใช้ยืนยันไปแล้ว) — ระวังการนำสลิปเก่ามาใช้ซ้ำ',
        'amount_mismatch' => 'ยอดไม่ตรงกับออเดอร์',
        'wrong_account' => 'โอนเข้าบัญชีอื่น (ไม่ใช่บัญชีร้าน)',
        'no_pending_order' => 'ไม่พบออเดอร์ค้างชำระในบทสนทนา',
        'needs_choice' => 'ลูกค้าโอนข้ามขั้นตอน — ระบบสรุปได้หลายแบบ กรุณาเลือกรายการที่ถูกต้อง',
        'unreadable' => 'รูปสลิปอ่านไม่ได้/ไม่ชัด — ระบบตรวจอัตโนมัติไม่ได้ กรุณาตรวจมือ',
        'api_error' => 'ระบบตรวจสลิป (EasySlip) ใช้งานไม่ได้ชั่วคราว',
        'config_error' => 'ตั้งค่าไม่ครบ — EasySlip token หายไป กรุณาใส่ที่หน้า Settings (ระบบจะไม่ตรวจสลิปจนกว่าจะแก้)',
        'image_download_failed' => 'โหลดรูปจากลูกค้าไม่สำเร็จ — ระบบตรวจสลิปไม่ได้ กรุณาเปิดแชทดูรูป/ยอดเอง',
        'interrupted' => 'ระบบตรวจสลิปค้างกลางทาง — เช็คแชทและยอดเงินเข้าก่อนยืนยัน',
    ];

    // ห้ามประกาศ dependency พวกนี้เป็น optional (`?Type $x = null`) — Laravel เจอ parameter
    // ที่มีค่า default จะใช้ default ทันทีโดยไม่ resolve ให้ ผลคือ $itemExtractor เป็น null
    // บน production มาตั้งแต่ 11 ก.ค. (LLM fallback ไม่เคยทำงานเลย) เทสต์มองไม่เห็นเพราะ
    // สร้าง service เองด้วย new พร้อมส่ง dependency เข้าไป
    public function __construct(
        private readonly PaymentMessageDetector $detector,
        private readonly TelegramAlertBotService $alertBot,
        private readonly LLMOrderItemExtractor $itemExtractor,
        private readonly OrderReconstructor $reconstructor,
    ) {}

    /**
     * เทียบเลขบัญชีที่ตั้งค่าไว้ กับเลขบัญชี mask จาก EasySlip (เช่น "xxx-x-x4880-x").
     * กติกา: ตัดอักขระที่ไม่ใช่ตัวเลข/x ทั้งสองฝั่ง แล้วเทียบตำแหน่งจากท้าย
     * เฉพาะตำแหน่งที่ EasySlip เปิดเผยตัวเลข ต้องตรงทุกตัว และต้องมีตัวเลขเปิดเผยอย่างน้อย 1 ตัว
     */
    public static function accountMatches(string $configured, string $masked): bool
    {
        $configuredDigits = array_reverse(str_split(preg_replace('/\D/', '', $configured)));
        $maskedChars = array_reverse(str_split(preg_replace('/[^0-9xX]/', '', $masked)));

        if (count($maskedChars) === 0 || count($configuredDigits) < count($maskedChars)) {
            return false;
        }

        $visibleDigits = 0;
        foreach ($maskedChars as $i => $char) {
            if ($char === 'x' || $char === 'X') {
                continue;
            }
            $visibleDigits++;
            if ($configuredDigits[$i] !== $char) {
                return false;
            }
        }

        return $visibleDigits > 0;
    }

    /**
     * หาข้อความสรุปยอดโอนของบอทใน history แล้วคืนยอด + สรุปรายการ
     *
     * $matchAmount: ถ้าระบุ จะคืนเฉพาะใบสรุปที่ยอดตรง (± $tolerance) โดยไล่จากใหม่ไปเก่า
     * — รองรับหลายใบสรุปค้างพร้อมกัน (เคสจริง #1253: ใบ Page 199 ออกทับใบ BM 1,100
     * แล้วสลิป 1,100 ตก mismatch ทั้งที่ใบ 1,100 ยังไม่จ่าย) ถ้าไม่ระบุ = ใบล่าสุด (เดิม)
     *
     * ทั้งสองโหมดหยุดสแกนที่ข้อความ "เงินเข้าแล้ว" ล่าสุด — ใบสรุปที่เก่ากว่านั้นถูกจ่าย
     * ไปแล้ว ห้ามเอามา match เงินโอนใหม่ (ไม่งั้นโอนซ้ำโดยบังเอิญ = ระบบส่งของซ้ำเอง)
     *
     * @param  array<int, array{sender: string, content: string}>  $conversationHistory
     * @return array{total: float, summary: string, items: array, items_unreliable: bool}|null
     */
    public function findExpectedPayment(
        array $conversationHistory,
        ?string $receiverAccount = null,
        ?Bot $bot = null,
        ?float $matchAmount = null,
        float $tolerance = 0,
    ): ?array {
        foreach (array_reverse($conversationHistory) as $msg) {
            if (($msg['sender'] ?? '') !== 'bot') {
                continue;
            }
            $content = $msg['content'] ?? '';
            if ($this->detector->isVerifySuccessMessage($content)) {
                break;
            }
            // ใบสรุปยอด+เลขบัญชีเท่านั้นที่เป็นหลักฐานแข็งพอให้ส่งของอัตโนมัติได้ — ข้อความยืนยันขั้น 2
            // (ไม่มีเลขบัญชี) เป็นหลักฐานอ่อนกว่า ต้องมีคนกดยืนยันก่อน (ดู findExpectedFromConfirmMessage)
            // เกณฑ์นี้ใช้ร่วมกันทั้งเส้นทาง payload และ regex จะได้ไม่มีสองชุดให้ drift จากกัน
            $qualifies = $this->detector->isPaymentMessage($content)
                || ($receiverAccount && str_contains($content, $receiverAccount)
                    && preg_match('/รวมยอดโอน|สรุปยอด|ยอดโอน|ยอดรวม|รวมเป็นเงิน|สรุปรายการ/u', $content));
            if (! $qualifies) {
                continue;
            }
            // ชั้น 0: ออเดอร์ที่บอทปล่อยมาเป็นโครงสร้าง — ตรงจากตัวเลขชุดที่บอทใช้คิดจริง
            // ไม่ผ่านการอ่านประโยคเลย จึงไม่มีทาง desync กับข้อความที่ลูกค้าเห็น
            // (อยู่ใต้ $qualifies เพราะ payload ต้องมาจากใบสรุปยอดเท่านั้น — ระดับหลักฐานต้องเท่าเดิม
            // ไม่ใช่ว่าติดบล็อกมาแล้วข้อความไหนก็ใช้ตัดสินส่งของได้)
            $payload = $msg['metadata']['order_payload'] ?? null;
            if (is_array($payload) && ($payload['items'] ?? []) !== []) {
                if ($matchAmount !== null && abs((float) $payload['total'] - $matchAmount) > $tolerance) {
                    continue;
                }
                $visible = array_filter($payload['items'], fn (array $i) => ! PaymentMessageDetector::isZeroPriceItem($i));

                return [
                    'total' => (float) $payload['total'],
                    'summary' => $visible === [] ? '-' : PaymentMessageDetector::formatItemSummary($visible),
                    'items' => $payload['items'],
                    'items_unreliable' => false,
                ];
            }
            $data = $this->detector->parsePaymentData($content);
            if ($data === null) {
                continue;
            }
            if ($matchAmount !== null
                && abs((float) str_replace(',', '', $data['total']) - $matchAmount) > $tolerance) {
                continue;
            }

            return $this->buildExpected($data, $content, $bot);
        }

        return null;
    }

    /**
     * อายุสูงสุดของใบสรุปยอดค้าง — ครอบวันหยุดยาว (ปีใหม่ 4 วัน) และคืนห้องเงียบยาว
     */
    private const UNPAID_SUMMARY_MAX_DAYS = 7;

    /**
     * หาใบสรุปยอดที่ยังไม่จ่ายข้ามการล้างบริบทและเพดาน 15 ข้อความ (A7) —
     * อ่านจากตาราง messages ตรง ไม่สน context_cleared_at ไล่จากใหม่ไปเก่า (สูงสุด 200 แถว)
     * หยุดทันทีที่เจอข้อความ "เงินเข้าแล้ว" หรือก่อนหน้านั้นมีแถวสลิป passed/manual_confirmed
     * ล่าสุด (A8 — ใบที่จ่ายแล้วห้ามจับคู่ซ้ำ) เมื่อระบุ matchAmount จับเฉพาะยอดตรง (± tolerance)
     * เมื่อระบุ onlySummaryId (R2-1) ต้องเป็นใบนั้นเท่านั้น — ใบอื่น/ใบเกิน 7 วัน/จ่ายแล้ว = null
     * (การ์ดแจ้งโอนที่ส่งซ้ำต้องใช้ยอดใบที่ลูกค้าแจ้ง ไม่ใช่ใบค้างล่าสุด)
     *
     * @param  bool  $extractItems  false = ไม่เรียก LLM fallback (ใช้ตัดสิน "มีใบค้างไหม" เท่านั้น)
     * @return array{total: float, summary: string, items: array, items_unreliable: bool, message_id: int}|null
     */
    public function findCarriedOverPayment(
        Bot $bot,
        Conversation $conversation,
        ?float $matchAmount = null,
        bool $extractItems = true,
        bool $stopAtPaidRows = true,
        ?int $onlySummaryId = null,
    ): ?array {
        // stopAtPaidRows=true = ตัดที่แถวจ่ายล่าสุด "ที่ไม่มีข้อความเงินเข้าแล้ว รองรับ"
        // (job ค้างกลางทาง) — กันใบที่จ่ายแล้วถูกจับซ้ำ (A8); false = ไม่ตัดด้วยแถวเลย
        // (ยืนยันมือ: เจ้าของเป็นด่าน กู้ใบค้างกลางทางได้)
        $paidAt = $stopAtPaidRows ? $this->unacknowledgedPaidAt($conversation) : null;

        $receiver = $bot->settings?->slip_receiver_account ?: null;
        $tolerance = (float) ($bot->settings?->slip_amount_tolerance ?? 0);
        $since = now()->subDays(self::UNPAID_SUMMARY_MAX_DAYS)->format('Y-m-d H:i:s');

        $rows = $conversation->messages()
            ->where('sender', 'bot')
            ->where('type', 'text')
            ->where('created_at', '>=', $since)
            ->when($paidAt !== null, fn ($query) => $query->where('created_at', '>', $paidAt))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'content']);

        foreach ($rows as $row) {
            $content = (string) $row->content;

            // ไล่จากใหม่ไปเก่า: เจอข้อความจ่ายสำเร็จก่อน = ใบที่เก่ากว่านี้จ่ายไปแล้วทั้งหมด
            if ($this->detector->isVerifySuccessMessage($content)) {
                return null;
            }

            // R2-1: โหมดผูกใบ — ข้ามใบอื่น แต่ยังเดินผ่านด่านข้อความจ่ายสำเร็จด้านบน
            if ($onlySummaryId !== null && $row->id !== $onlySummaryId) {
                continue;
            }

            $expected = $this->findExpectedPayment(
                [['sender' => 'bot', 'content' => $content, 'metadata' => null]],
                $receiver,
                $extractItems ? $bot : null,
                $matchAmount,
                $tolerance,
            );

            if ($expected !== null) {
                $expected['message_id'] = $row->id;

                return $expected;
            }
        }

        return null;
    }

    /**
     * เวลาของแถวเงินเข้าล่าสุดที่ไม่มีข้อความ "เงินเข้าแล้ว" รองรับ (job ค้างกลางทาง);
     * null = ไม่มีแถว หรือแถวล่าสุดถูกข้อความสำเร็จรองรับแล้ว (ปกติ)
     */
    private function unacknowledgedPaidAt(Conversation $conversation): ?CarbonInterface
    {
        $paidAt = SlipVerification::where('conversation_id', $conversation->id)
            ->whereIn('status', ['passed', 'manual_confirmed'])
            ->latest('created_at')->first()?->created_at;
        if ($paidAt === null) {
            return null;
        }

        $acknowledged = Message::where('conversation_id', $conversation->id)
            ->where('sender', 'bot')->where('type', 'text')->where('created_at', '>=', $paidAt)
            ->orderBy('created_at')->orderBy('id')->limit(20)->pluck('content')
            ->contains(fn ($c) => $this->detector->isVerifySuccessMessage((string) $c));

        return $acknowledged ? null : $paidAt;
    }

    /**
     * ประวัติสำหรับจับคู่เงิน: ปกติคืนตัวเดิม; ค้างกลางทาง = อ่านใหม่เฉพาะหลังแถวที่จ่าย
     * (กันใบสรุปก่อนหน้าที่จ่ายแล้วถูกหยิบขึ้นมาจับซ้ำ — A8, ครอบ confirm-message และ LLM)
     *
     * @param  array<int, array{sender: string, content: string, metadata: mixed}>  $history
     * @return list<array{sender: string, content: string, metadata: mixed}>
     */
    private function matchingHistory(Conversation $conversation, array $history): array
    {
        $paidAt = $this->unacknowledgedPaidAt($conversation);
        if ($paidAt === null) {
            return $history;
        }

        return Message::where('conversation_id', $conversation->id)
            ->whereIn('sender', ['user', 'bot'])->where('type', 'text')
            ->where('created_at', '>', $paidAt)
            ->when($conversation->context_cleared_at, fn ($q, $at) => $q->where('created_at', '>', $at))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(15)->get()->reverse()
            ->filter(fn (Message $m) => (string) $m->content !== '')
            ->map(fn (Message $m) => ['sender' => $m->sender, 'content' => $m->content, 'metadata' => $m->metadata])
            ->values()->all();
    }

    /**
     * แปลงผล parse (จาก parsePaymentData/parseConfirmData) เป็น expected shape:
     * normalize ชื่อ → LLM fallback ชั้น 2 (ใต้ flag) → ตัดของแถมราคา 0 ออกจาก summary.
     * $requireItems: confirm-path ต้องได้ items จริงเท่านั้น (คืน null ถ้าว่าง) —
     * ต่างจาก payment-summary ที่ยอมคืน summary '-' เพื่อให้ยอดยังใช้ยืนยันเงินได้
     *
     * @return array{total: float, summary: string, items: array, items_unreliable: bool}|null
     */
    private function buildExpected(array $data, string $content, ?Bot $bot, bool $requireItems = false): ?array
    {
        $items = array_map(function (array $item) {
            $item['name'] = rtrim(trim($item['name']), '= ');

            return $item;
        }, $data['items']);

        $total = (float) str_replace(',', '', $data['total']);
        $llmEnabled = $bot !== null && config('delivery.llm_item_fallback_enabled', true);

        // ชั้น 2 fallback เรียกเมื่อ regex ให้ผลที่ "เชื่อไม่ได้" 2 แบบ:
        //   (ก) ไม่ได้ items เลย (prose ล้วน / หลายสินค้าบรรทัดเดียว)
        //   (ข) ได้ items แต่ผลรวมไม่เท่ายอดโอน = regex หยุดผิดที่ (เคส 10 ส.ค. 2026:
        //       ได้ item เดียวราคา 50 ขณะยอดโอน 1,000 → qty หาย ส่งของ 1 จาก 20)
        // เดิมเช็คแค่ (ก) เคส (ข) จึงผ่านฉลุยทั้งที่ข้อมูลพัง
        $checksum = PaymentMessageDetector::itemsMatchTotal($items, $total);
        // มีหลักฐานเชิงบวกว่าการอ่านใบสรุปนี้พัง (ต่างจาก "ไม่มีรายการให้ตรวจ")
        $regexFailedChecksum = $checksum === false;

        if ($llmEnabled && ($items === [] || $regexFailedChecksum)) {
            $llmItems = $this->itemExtractor->extract($content, $bot);
            if ($llmItems !== []) {
                $llmChecksum = PaymentMessageDetector::itemsMatchTotal($llmItems, $total);
                if ($llmChecksum !== false) {
                    $items = $llmItems;
                    // LLM ยืนยันยอดไม่ได้ (null) ทั้งที่ของเดิมผิดชัด → ยังไม่มีอะไรมาลบหลักฐานนั้น
                    // คงสถานะ "เชื่อไม่ได้" ไว้ ให้เจ้าของกดเอง ดีกว่าส่งของไปโดยไม่มีใครตรวจ
                    $checksum = ($llmChecksum === null && $regexFailedChecksum) ? false : $llmChecksum;
                }
            }
        }

        if ($items === [] && $requireItems) {
            return null;
        }

        // ตัดของแถมราคา 0 ออกจาก summary กันชื่อหลุดไปข้อความยืนยัน/Telegram/order_items —
        // แต่คืน 'items' เต็มชุดให้ delivery กรอง+log เองอีกชั้น
        $visibleItems = array_filter($items, fn (array $item) => ! PaymentMessageDetector::isZeroPriceItem($item));
        // summary เป็นต้นทางเดียวของจำนวนที่ไหลไปข้อความยืนยัน การ์ด Telegram และ order_items
        // (parseProductItems อ่านรูป "ชื่อ xN") รูปแบบรวมศูนย์ที่ formatItemSummary — ทิ้ง qty ที่นี่
        // = ออเดอร์ 2 ชุดถูกบันทึกเป็น 1 เงียบๆ

        return [
            'total' => $total,
            'summary' => $visibleItems === [] ? '-' : PaymentMessageDetector::formatItemSummary($visibleItems),
            'items' => $items,
            // true = ผลรวมรายการขัดกับยอดโอนแม้ให้ LLM อ่านซ้ำแล้ว → ห้ามส่งของอัตโนมัติ (Task 4)
            'items_unreliable' => $checksum === false,
        ];
    }

    /**
     * Fallback ชั้น 3 (เฉพาะ manual confirm): อ่านออเดอร์จากข้อความยืนยันขั้น 2 ของบอท
     * ("...รวม X บาท ถูกต้องไหมครับ? พิมพ์ยืนยัน") เมื่อไม่มีข้อความสรุปยอด+เลขบัญชีใน history
     * — เคสลูกค้าโอนข้ามขั้นตอน. ห้ามใช้ตัดสิน EasySlip auto-pass: หลักฐานอ่อนกว่าสรุปยอด
     * จึงต้องมีคนกดยืนยันก่อนเสมอ แล้วยอดที่กด ($confirmedAmount) เป็นตัว guard
     * (ต้องตรงยอดในข้อความ ± slip_amount_tolerance) กันคว้าข้อความเก่าคนละออเดอร์.
     *
     * @param  array<int, array{sender: string, content: string}>  $conversationHistory
     * @return array{total: float, summary: string, items: array, items_unreliable: bool}|null
     */
    public function findExpectedFromConfirmMessage(array $conversationHistory, ?Bot $bot, float $confirmedAmount): ?array
    {
        $tolerance = (float) ($bot?->settings?->slip_amount_tolerance ?? 0);

        foreach (array_reverse($conversationHistory) as $msg) {
            if (($msg['sender'] ?? '') !== 'bot') {
                continue;
            }
            $content = $msg['content'] ?? '';
            // เส้นทางนี้ใช้ข้อความเป็นหลักฐานออเดอร์เพื่อส่งของอัตโนมัติ ตัดสินผิด = ส่งของฟรี
            // เลยต้องเข้มกว่า isConfirmMessage ที่ใช้ตอนแปลง Flex: ข้อความต้องเป็นการ
            // "ขอให้ลูกค้ายืนยัน" จริงด้วย (hasConfirmIntent) — ข้อความเสนอราคา "ไม่ต้องยืนยัน
            // ตัวตน" เคยหลุดผ่านตรงนี้จนระบบส่งของทั้งที่ลูกค้ายังไม่ได้สั่ง)
            if (! $this->detector->isConfirmMessage($content)
                || ! $this->detector->hasConfirmIntent($content)) {
                continue;
            }
            $data = $this->detector->parseConfirmData($content);
            if ($data === null) {
                continue;
            }

            $total = (float) str_replace(',', '', $data['total']);
            if (abs($total - $confirmedAmount) > $tolerance) {
                Log::info('Confirm fallback: amount mismatch, skipping message', [
                    'confirmed' => $confirmedAmount, 'found' => $total,
                ]);

                continue;
            }

            $expected = $this->buildExpected($data, $content, $bot, requireItems: true);
            if ($expected === null) {
                // ยอดตรงแต่ดึงรายการไม่ได้ (prose ล้วน) — ไล่ดูข้อความยืนยันก่อนหน้าต่อ
                // ห้ามหยุดทั้งลูป ไม่งั้นข้อความตะกร้าที่มีรายการครบจะไม่ถูกอ่าน (เคสจริงแชท #1072)
                continue;
            }

            Log::info('Confirm fallback: items extracted from step-2 confirm message', [
                'count' => count($expected['items']),
            ]);

            return $expected;
        }

        return null;
    }

    /**
     * @param  (\Closure(): ?bool)|null  $isSlipCheck  ตัวช่วยตัดสินทุกครั้งที่ EasySlip บอกอะไรเราไม่ได้
     *                                                 (อ่านรูปไม่ออก 400 / token หาย / API ล่ม / ตอบเพี้ยน):
     *                                                 true/null = ถือเป็นสลิป (fail-safe), false = ไม่ใช่สลิป
     */
    public function verify(
        Bot $bot,
        ?Conversation $conversation,
        ?Message $message,
        string $imageUrl,
        array $conversationHistory,
        ?\Closure $isSlipCheck = null,
    ): SlipVerificationResult {
        $token = $bot->user?->settings?->getEasySlipApiToken();
        if (! $token) {
            Log::warning('Slip verification enabled but EasySlip token missing', ['bot_id' => $bot->id]);

            return $this->apiUnavailable($bot, $conversation, $message, null, 'config_error', $isSlipCheck);
        }

        try {
            $response = Http::timeout(15)
                ->withToken($token)
                ->post(self::VERIFY_URL, ['url' => $imageUrl, 'checkDuplicate' => false]);
        } catch (ConnectionException $e) {
            Log::warning('EasySlip connection failed', ['bot_id' => $bot->id, 'error' => $e->getMessage()]);

            return $this->apiUnavailable($bot, $conversation, $message, null, 'api_error', $isSlipCheck);
        }

        if ($response->status() === 400) {
            // EasySlip อ่านรูปไม่ได้ (ไม่ใช่สลิป หรือสลิปเบลอ/มืด/ครอปเกิน)
            // มีออเดอร์ค้าง → ถาม vision ก่อน ($isSlipCheck) ว่ารูปเป็นสลิปจริงไหม
            //   false = รูปทั่วไป (เช่น screenshot อื่น) → ไป vision ตอบตามบริบท ไม่ alert
            //   true/null (ไม่แน่ใจ/เรียกไม่ได้) = ถือเป็นสลิปอ่านไม่ได้ → alert แอดมิน (fail-safe)
            // ไม่มีออเดอร์ค้าง → เป็นรูปทั่วไป → พฤติกรรมเดิม (ไป vision, ไม่บันทึก)
            // slipCheckAsked = ถามตัวช่วยไปแล้วรอบนี้ — ปลายทาง (ร้านปิด) จะไม่ถามซ้ำต่อรูป
            $configured = (string) ($bot->settings?->slip_receiver_account ?? '');
            $hasPendingPayment = $this->findExpectedPayment($conversationHistory, $configured) !== null
                || ($conversation !== null
                    && $this->findCarriedOverPayment($bot, $conversation, null, false) !== null);

            $asked = false;
            $saysNotSlip = false;
            if ($hasPendingPayment && $isSlipCheck !== null) {
                $asked = true;
                $saysNotSlip = $isSlipCheck() === false;
            }

            if ($hasPendingPayment && ! $saysNotSlip) {
                return $this->record($bot, $conversation, $message, $response->json(), new SlipVerificationResult(
                    isSlip: true, passed: false, failReason: 'unreadable', slipCheckAsked: $asked,
                ));
            }

            return new SlipVerificationResult(isSlip: false, passed: false, slipCheckAsked: $asked);
        }

        if ($response->status() === 404) {
            // อ่าน QR ได้แต่ไม่พบธุรกรรมในระบบธนาคาร → สลิปปลอม/สลิปเก่าผิดปกติ
            // ยกเว้น SLIP_PENDING (ธนาคารกรุงเทพยังประมวลผลไม่เสร็จ <5 นาที) → ไม่ใช่ของปลอม
            $failReason = $response->json('error.code') === 'SLIP_PENDING' ? 'pending' : 'fake';

            return $this->record($bot, $conversation, $message, $response->json(), new SlipVerificationResult(
                isSlip: true, passed: false, failReason: $failReason,
            ));
        }

        if (! $response->successful()) {
            Log::warning('EasySlip API error', [
                'bot_id' => $bot->id, 'status' => $response->status(), 'body' => mb_substr($response->body(), 0, 500),
            ]);

            return $this->apiUnavailable($bot, $conversation, $message, $response->json(), 'api_error', $isSlipCheck);
        }

        $data = $response->json('data');
        if (! is_array($data) || empty($data['rawSlip']['transRef'])) {
            return $this->apiUnavailable($bot, $conversation, $message, $response->json(), 'api_error', $isSlipCheck);
        }

        $transRef = (string) $data['rawSlip']['transRef'];
        $slipAmount = (float) ($data['amountInSlip'] ?? $data['rawSlip']['amount']['amount'] ?? 0);
        $receiverAccount = (string) ($data['rawSlip']['receiver']['account']['bank']['account'] ?? '');

        // เช็ค 1: บัญชีปลายทางต้องเป็นบัญชีร้าน
        $configured = (string) ($bot->settings?->slip_receiver_account ?? '');
        if ($configured === '' || ! self::accountMatches($configured, $receiverAccount)) {
            return $this->record($bot, $conversation, $message, $response->json(), new SlipVerificationResult(
                isSlip: true, passed: false, failReason: 'wrong_account',
                amount: $slipAmount, transRef: $transRef,
            ), $receiverAccount);
        }

        // เช็ค 2: สลิปซ้ำ (เคย passed แล้ว — ทั้งระบบ ไม่จำกัดบอท: สลิปเดียวใช้ยืนยันได้ครั้งเดียว)
        $isDuplicate = SlipVerification::where('trans_ref', $transRef)
            ->where('status', 'passed')
            ->exists();
        if ($isDuplicate) {
            return $this->record($bot, $conversation, $message, $response->json(), new SlipVerificationResult(
                isSlip: true, passed: false, failReason: 'duplicate',
                amount: $slipAmount, transRef: $transRef,
            ), $receiverAccount);
        }

        // เช็ค 3: ต้องมีออเดอร์ค้างชำระใน history
        // ด่าน 1 ข้อความสรุปยอด+เลขบัญชี (ใบที่ยอดตรงสลิปก่อน → ไม่เจอค่อยใบล่าสุด
        // เพื่อให้ mismatch ยังรายงานยอดออเดอร์ล่าสุดได้) → ด่าน 2 ใบสรุปค้างข้ามคืน
        // (หาจากตาราง messages ตรง ไม่สนการล้างบริบท/เพดานประวัติ — A7) → ด่าน 3
        // ข้อความยืนยันขั้น 2 (ยอดต้องตรง) → ด่าน 4 ให้ระบบสรุปออเดอร์เองจากบทสนทนา
        // (เรียก LLM เฉพาะตอนด่านก่อนหน้าพลาดหมด)
        // ถ้ามีแถวจ่ายล่าสุดที่ไม่มีข้อความสำเร็จรองรับ (job ค้างกลางทาง) → ตัดประวัติ
        // เหลือเฉพาะหลังแถวนั้น (A8 — กันใบที่จ่ายแล้วถูกจับซ้ำ ครอบทุกด่านรวม LLM)
        if ($conversation !== null) {
            $conversationHistory = $this->matchingHistory($conversation, $conversationHistory);
        }

        $orderSource = 'summary';
        $tolerance = (float) ($bot->settings?->slip_amount_tolerance ?? 0);
        $expected = $this->findExpectedPayment($conversationHistory, $configured, $bot, $slipAmount, $tolerance)
            ?? ($conversation !== null ? $this->findCarriedOverPayment($bot, $conversation, $slipAmount) : null)
            ?? $this->findExpectedPayment($conversationHistory, $configured, $bot);
        if ($expected === null) {
            $orderSource = 'confirm';
            $expected = $this->findExpectedFromConfirmMessage($conversationHistory, $bot, $slipAmount);
        }

        $reconstruction = null;
        if ($expected === null) {
            $reconstruction = $this->reconstructor->reconstruct($bot, $conversationHistory, $slipAmount, $conversation);
            if ($reconstruction !== null) {
                $orderSource = 'llm';
                $expected = [
                    'total' => $reconstruction->total,
                    'summary' => $reconstruction->summary,
                    'items' => $reconstruction->items,
                ];
            }
        }

        if ($expected === null) {
            return $this->record($bot, $conversation, $message, $response->json(), new SlipVerificationResult(
                isSlip: true, passed: false, failReason: 'no_pending_order',
                amount: $slipAmount, transRef: $transRef,
            ), $receiverAccount);
        }

        // ระบบสรุปได้แต่ประกอบยอดได้หลายแบบ (เช่น 1,100 ตรงทั้ง Personal และ BM)
        // → ห้ามส่งของเอง ต้องให้เจ้าของกดเลือกจากการ์ด Telegram
        if ($reconstruction?->ambiguous) {
            return $this->record($bot, $conversation, $message, $response->json(), new SlipVerificationResult(
                isSlip: true, passed: false, failReason: 'needs_choice',
                amount: $slipAmount, transRef: $transRef,
                expectedAmount: $reconstruction->total, orderSummary: $reconstruction->summary,
                orderSource: $orderSource, reconstruction: $reconstruction,
            ), $receiverAccount);
        }

        // เช็ค 4: ยอดต้องตรง (± tolerance)
        if (abs($slipAmount - $expected['total']) > $tolerance) {
            return $this->record($bot, $conversation, $message, $response->json(), new SlipVerificationResult(
                isSlip: true, passed: false, failReason: 'amount_mismatch',
                amount: $slipAmount, transRef: $transRef,
                expectedAmount: $expected['total'], orderSummary: $expected['summary'],
                orderSource: $orderSource, reconstruction: $reconstruction,
            ), $receiverAccount);
        }

        return $this->record($bot, $conversation, $message, $response->json(), new SlipVerificationResult(
            isSlip: true, passed: true,
            amount: $slipAmount, transRef: $transRef,
            expectedAmount: $expected['total'], orderSummary: $expected['summary'],
            orderItems: $expected['items'],
            orderSource: $orderSource, reconstruction: $reconstruction,
            // ยอดตรง = เงินเข้าจริง (ลูกค้าได้ข้อความยืนยันตามปกติ) แต่ "จะส่งอะไรกี่ชิ้น"
            // ยังไม่รู้ → ปลายทางต้องไม่จองสต๊อกเอง ให้เจ้าของกดจากการ์ดแทน
            itemsUnreliable: $expected['items_unreliable'] ?? false,
        ), $receiverAccount);
    }

    /**
     * EasySlip ให้คำตอบเรื่องรูปนี้ไม่ได้เลย (token หาย / API ล่ม / ตอบเพี้ยน)
     * → ระบบไม่รู้ด้วยซ้ำว่ารูปเป็นสลิปไหม จึงถามสายตา ($isSlipCheck) ก่อนกวนเจ้าของ
     *   false ชัดเจน = รูปทั่วไป (เช่น screenshot หน้าเพจ) → เงียบ ไม่ record ไม่ alert ปล่อยไป vision
     *   true / ไม่แน่ใจ / ถามไม่ได้ = ถือเป็นสลิป → record + ให้ปลายทาง alert (fail-safe เข้าข้างเงิน)
     */
    private function apiUnavailable(
        Bot $bot,
        ?Conversation $conversation,
        ?Message $message,
        ?array $rawResponse,
        string $failReason,
        ?\Closure $isSlipCheck,
    ): SlipVerificationResult {
        // ถามสายตาคันเดียว (ถ้ามีตัวช่วย) และจำว่าถามแล้ว — ปลายทาง (ร้านปิด)
        // จะไม่ถามซ้ำต่อรูปเดียวกัน แม้คำตอบจะไม่ใช่สลิป (failReason remains null)
        $asked = false;
        if ($isSlipCheck !== null) {
            $asked = true;
            if ($isSlipCheck() === false) {
                return new SlipVerificationResult(isSlip: false, passed: false, slipCheckAsked: true);
            }
        }

        return $this->record($bot, $conversation, $message, $rawResponse, new SlipVerificationResult(
            isSlip: false, passed: false, failReason: $failReason, slipCheckAsked: $asked,
        ));
    }

    /**
     * หาช่องทางแจ้งทีม (plugin telegram ที่เปิดใช้บน flow ปัจจุบัน/flow เริ่มต้น)
     * ใช้ร่วมกันทั้ง notifyAdmin และ notifyPaymentClaim; คืน null เมื่อไม่มีช่องทาง
     *
     * @return array{token: string, chatId: string}|null
     */
    private function alertChannel(Bot $bot, ?Conversation $conversation): ?array
    {
        $flow = $conversation?->currentFlow ?? $bot->defaultFlow;
        $plugin = $flow?->plugins()
            ->where('type', 'telegram')
            ->where('enabled', true)
            ->first();

        if (! $plugin) {
            Log::warning('Slip alert: no enabled telegram plugin', ['bot_id' => $bot->id]);

            return null;
        }

        $token = $plugin->config['access_token'] ?? '';
        $chatId = $plugin->config['chat_id'] ?? '';
        if (empty($token) || empty($chatId)) {
            Log::warning('Slip alert: telegram plugin missing config', ['plugin_id' => $plugin->id]);

            return null;
        }

        return ['token' => $token, 'chatId' => $chatId];
    }

    /**
     * การ์ดแจ้งทีม "ลูกค้าแจ้งว่าโอนแล้วตอนร้านปิด — ยังไม่ได้ตรวจเงิน" (A6)
     * ไม่มีปุ่มยืนยัน — ทีมต้องเปิดแชทตรวจเอง คืน false เมื่อไม่มี plugin/ส่งไม่สำเร็จ
     * เพื่อให้ข้อความถัดไปของลูกค้าลองแจ้งใหม่ได้
     */
    public function notifyPaymentClaim(Bot $bot, ?Conversation $conversation, float $amount, string $quote): bool
    {
        $channel = $this->alertChannel($bot, $conversation);

        if ($channel === null) {
            return false;
        }

        $botName = TelegramAlertBotService::esc($bot->name);
        $lines = ["⚠️ <b>ลูกค้าแจ้งว่าโอนแล้วตอนร้านปิด — ยังไม่ได้ตรวจเงิน</b> ({$botName})"];
        if ($conversation !== null) {
            $displayName = $conversation->customerProfile?->display_name;
            $lines[] = $displayName !== null
                ? '👤 '.TelegramAlertBotService::esc($displayName)." · แชท #{$conversation->id}"
                : "👤 แชท #{$conversation->id}";
        }
        $lines[] = 'ยอดใบสรุปที่ค้าง: <code>'.self::formatBaht($amount).'</code> บาท';
        $lines[] = '💬 ลูกค้า: '.TelegramAlertBotService::esc(mb_substr($quote, 0, 120));
        $lines[] = 'กรุณาเช็คในแชทและยอดเงินเข้า';

        try {
            // call() ไม่ throw — ส่งไม่สำเร็จคืน null ต้องเช็คค่าคืนเพื่อให้ข้อความถัดไปลองใหม่
            $sent = $this->alertBot->sendMessage($channel['token'], $channel['chatId'], implode("\n", $lines));

            return $sent !== null;
        } catch (\Throwable $e) {
            Log::warning('Payment claim alert failed', [
                'conversation_id' => $conversation?->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * แจ้งแอดมินผ่าน Telegram เมื่อตรวจสลิปไม่ผ่าน (ไม่ throw — ไม่มี plugin ก็แค่ log warning)
     */
    public function notifyAdmin(Bot $bot, ?Conversation $conversation, SlipVerificationResult $result): void
    {
        $channel = $this->alertChannel($bot, $conversation);

        if ($channel === null) {
            return;
        }

        $token = $channel['token'];
        $chatId = $channel['chatId'];
        $reason = self::FAIL_REASON_LABELS[$result->failReason] ?? ($result->failReason ?? 'unknown');
        $botName = TelegramAlertBotService::esc($bot->name);

        $header = match (true) {
            $result->itemsUnreliable => "⚠️ <b>อ่านจำนวนสินค้าไม่ชัด — ยังไม่ได้ส่งของ</b> ({$botName})",
            $result->passed => "🤖 <b>ลูกค้าโอนข้ามขั้นตอน — ระบบสรุปออเดอร์เองแล้ว</b> ({$botName})",
            $result->failReason === 'needs_choice' => "🤔 <b>ลูกค้าโอนข้ามขั้นตอน — เลือกรายการที่ถูกต้อง</b> ({$botName})",
            in_array($result->failReason, self::FRAUD_REASONS, true) => "🚨 <b>สลิปมีปัญหา — อย่าเพิ่งส่งของ</b> ({$botName})",
            default => "⚠️ <b>ระบบตรวจสลิปไม่ได้ — รบกวนตรวจมือ</b> ({$botName})",
        };

        // ดึง alternatives จาก reconstruction ใน result ตรง ๆ — ไม่ต้อง query DB ซ้ำ
        // (ผู้เรียกทุกรายส่ง result ตัวเดียวกับที่ verify() คืนมาในรอบเดียวกัน ไม่มีการ serialize ข้าม request)
        // มีค่าเฉพาะ needs_choice ที่เกิดจากออเดอร์กำกวมจาก LLM; เก็บเงื่อนไข slipVerificationId ไว้
        // เพราะ buildConfirmKeyboard ผูก callback_data กับ slip id — ถ้า record() พังไม่มี id ก็ต้องไม่โชว์ปุ่ม po
        $alternatives = ($result->failReason === 'needs_choice' && $result->slipVerificationId !== null)
            ? ($result->reconstruction?->alternatives ?? [])
            : [];

        $lines = [$header];
        if ($conversation !== null) {
            $displayName = $conversation->customerProfile?->display_name;
            $lines[] = $displayName !== null
                ? '👤 '.TelegramAlertBotService::esc($displayName)." · แชท #{$conversation->id}"
                : "👤 แชท #{$conversation->id}";
        }
        if (! $result->passed) {
            $lines[] = 'เหตุผล: <b>'.TelegramAlertBotService::esc($reason).'</b>';
        }
        if ($result->amount !== null) {
            $lines[] = 'ยอดในสลิป: <code>'.self::formatBaht($result->amount).'</code> บาท';
        }
        if ($result->expectedAmount !== null && ! $result->passed) {
            $lines[] = 'ยอดออเดอร์: <code>'.self::formatBaht($result->expectedAmount).'</code> บาท';
        }
        if ($result->orderSummary !== null && $result->orderSummary !== '-') {
            $lines[] = 'ออเดอร์: <b>'.TelegramAlertBotService::esc($result->orderSummary).'</b>';
        }
        // ระบบหาออเดอร์ไม่เจอเลย → แนบบทสนทนาล่าสุดมาให้ตัดสินได้จากในการ์ด ไม่ต้องเปิดแอป
        if ($result->failReason === 'no_pending_order' && $conversation !== null) {
            foreach ($this->recentChatQuotes($conversation) as $quote) {
                $lines[] = $quote;
            }
        }
        // needs_choice แต่มีปุ่มเดียว = กำกวมแบบหลายรายการ ระบบไม่กล้าเดาว่าประกอบยอดแบบไหน
        // เตือนให้เจ้าของเปิดแชทตรวจก่อนกด (ต่างจากเคสหลายปุ่มที่กดเลือกได้เลย)
        if ($result->failReason === 'needs_choice' && count($alternatives) <= 1) {
            $lines[] = '⚠️ ระบบไม่แน่ใจว่าประกอบยอดแบบไหน รบกวนเปิดแชทตรวจก่อนกดยืนยัน';
        }
        if ($result->itemsUnreliable) {
            $lines[] = '⚠️ <b>ระบบอ่านจำนวนสินค้าไม่ชัด — ยังไม่ได้ส่งของ</b> รบกวนเปิดแชทเช็คจำนวนแล้วส่งเอง';
        }
        $lines[] = match (true) {
            $result->itemsUnreliable => 'ยอดเงินเข้าแล้ว แต่ระบบยังไม่ได้ส่งของ — รบกวนเช็คจำนวนในแชทแล้วส่งเอง',
            $result->passed => 'ส่งของให้แล้ว ไม่ต้องทำอะไรครับ — ถ้าไม่ถูกต้องรบกวนเปิดแชทแก้',
            default => 'กรุณาเช็คในแชทก่อนยืนยัน',
        };

        $keyboard = $result->passed ? null : $this->buildConfirmKeyboard($conversation, $result, $alternatives);
        $this->alertBot->sendMessage($token, $chatId, implode("\n", $lines), $keyboard);
    }

    /**
     * กฎ "เมื่อไหร่ต้องแจ้งเจ้าของแบบเงียบ" อยู่ที่นี่ที่เดียว — ผู้เรียกไม่ต้องจำเงื่อนไขเอง
     * แจ้งเงียบ (การ์ดไม่มีปุ่ม) เฉพาะตอนระบบสรุปออเดอร์เองจากบทสนทนา (orderSource = llm)
     * แล้วผ่านส่งของเอง เพื่อให้เจ้าของรู้ว่าเกิดอะไรขึ้น. ถ้ามีผู้เรียกรายที่สามในอนาคต
     * จะได้ไม่ลืมแจ้ง (เดิมเงื่อนไขนี้ก๊อปไว้ที่ผู้เรียก ทำให้ลืมได้).
     */
    public function notifyIfAutoReconstructed(Bot $bot, ?Conversation $conversation, SlipVerificationResult $result): void
    {
        // จุดแก้ 3 ของใบสั่ง: ปิดการ์ดเงียบซ้ำของ llm เฉพาะเมื่อ auto_send_mode = on —
        // โหมดนั้น ProcessAutoDelivery → SendDeliveryCard เป็นผู้ยิงการ์ดรีวิวใบเดียว
        // พร้อมเหตุผลและปุ่ม dv/dx คำว่า "ส่งของให้แล้ว ไม่ต้องทำอะไร" จึงขัดแย้ง
        // ส่วน off/shadow คงข้อความเดิมทุกประการ (เกณฑ์ข้อ 1–2)
        //
        // จุดแก้ 1 ของใบสั่งแก้ 1: ต้องเช็กให้ครบทั้งสามด่าน — เจ้าของปิด "ส่งของอัตโนมัติ"
        // จากหน้าเว็บได้โดย mode ยังเป็น on (หรือปิดทั้งระบบจาก env) งานจะไม่ได้สร้างและ
        // ไม่มีการ์ดจากฝั่งส่งของ การปิดการ์ดเงียบจึงจะกลายเป็นออเดอร์หายเงียบ
        $suppressLlm = $result->orderSource === 'llm'
            && ! $result->itemsUnreliable
            && (string) ($bot->auto_send_mode ?? 'off') === 'on'
            && (bool) $bot->auto_delivery_enabled
            && (bool) config('delivery.enabled');

        // รายการเชื่อไม่ได้ = ระบบไม่ได้ส่งของให้ ต้องแจ้งเสมอ ไม่งั้นออเดอร์ค้างเงียบ
        // (log ไม่ช่วย — LOG_LEVEL บน prod กลืน warning ทิ้ง) และไม่ได้สร้าง AccountDelivery
        // จึงไม่มีการ์ดจากฝั่งส่งของมาให้แทน
        if (($result->orderSource === 'llm' && ! $suppressLlm) || $result->itemsUnreliable) {
            $this->notifyAdmin($bot, $conversation, $result);
        }
    }

    /**
     * สามข้อความล่าสุดในแชท (ตัดให้สั้น) สำหรับแปะในการ์ดตอนระบบหาออเดอร์ไม่เจอ
     *
     * @return array<int, string>
     */
    private function recentChatQuotes(Conversation $conversation, int $limit = 3): array
    {
        $messages = $conversation->messages()
            ->whereIn('sender', ['user', 'bot'])
            ->where('type', 'text')
            ->latest('id')
            ->take($limit)
            ->get()
            ->reverse();

        if ($messages->isEmpty()) {
            return [];
        }

        $quotes = ['💬 <i>ข้อความล่าสุดในแชท</i>'];
        foreach ($messages as $message) {
            $who = $message->sender === 'user' ? 'ลูกค้า' : 'บอท';
            $text = mb_substr(str_replace('|||', ' ', (string) $message->content), 0, 120);
            $quotes[] = "· {$who}: ".TelegramAlertBotService::esc($text);
        }

        return $quotes;
    }

    /**
     * แสดงยอดเงินแบบไม่มีทศนิยมถ้าเป็นจำนวนเต็ม
     */
    private static function formatBaht(float $value): string
    {
        return number_format($value, fmod($value, 1) == 0.0 ? 0 : 2);
    }

    /**
     * สร้าง inline_keyboard ปุ่มยืนยันตามยอดที่รู้และประเภทเคส (fraud → prefix pa).
     * คืน null เมื่อไม่มี conversation (resolve ตอน callback ไม่ได้).
     *
     * @param  array<int, array<int, array{name: string, total: string, qty: int}>>  $alternatives
     * @return array<int, array<int, array{text: string, callback_data: string}>>|null
     */
    private function buildConfirmKeyboard(?Conversation $conversation, SlipVerificationResult $result, array $alternatives = []): ?array
    {
        if ($conversation === null) {
            return null;
        }

        // กำกวม: หนึ่งปุ่มต่อหนึ่งตัวเลือกที่ประกอบยอดได้ — เจ้าของกดปุ่มเดียวจบ
        if ($result->failReason === 'needs_choice' && $result->slipVerificationId !== null) {
            $rows = [];
            foreach ($alternatives as $index => $set) {
                $label = PaymentMessageDetector::formatItemSummary($set);
                $rows[] = [['text' => "✅ {$label}", 'callback_data' => "po|{$result->slipVerificationId}|{$index}"]];
            }
            if ($rows !== []) {
                return $rows;
            }
        }

        $action = in_array($result->failReason, self::FRAUD_REASONS, true) ? 'pa' : 'pc';
        $id = $conversation->id;
        $orderAmt = $result->expectedAmount;
        $slipAmt = $result->amount;

        $btn = fn (string $text, string $amt) => [['text' => $text, 'callback_data' => "{$action}|{$id}|{$amt}"]];

        if ($orderAmt !== null && $slipAmt !== null && $orderAmt != $slipAmt) {
            return [
                $btn('✅ ยอดออเดอร์ '.self::formatBaht($orderAmt), (string) $orderAmt),
                $btn('✅ ยอดในสลิป '.self::formatBaht($slipAmt), (string) $slipAmt),
            ];
        }
        if ($orderAmt !== null) {
            return [$btn('✅ ยืนยันรับเงิน '.self::formatBaht($orderAmt).' บาท', (string) $orderAmt)];
        }
        if ($slipAmt !== null) {
            return [$btn('✅ ยืนยันรับเงิน '.self::formatBaht($slipAmt).' บาท', (string) $slipAmt)];
        }

        return [$btn('✅ ยืนยัน (ใช้ยอดจากแชท)', 'x')];
    }

    /**
     * บันทึกผลการตรวจลงตาราง slip_verifications (ไม่ throw — ประวัติพังต้องไม่ล้มการตอบ)
     */
    private function record(
        Bot $bot,
        ?Conversation $conversation,
        ?Message $message,
        ?array $rawResponse,
        SlipVerificationResult $result,
        ?string $receiverAccount = null,
    ): SlipVerificationResult {
        try {
            $created = SlipVerification::create([
                'bot_id' => $bot->id,
                'conversation_id' => $conversation?->id,
                'message_id' => $message?->id,
                'trans_ref' => $result->transRef,
                'amount' => $result->amount,
                'receiver_account' => $receiverAccount,
                'status' => $result->status(),
                'raw_response' => $rawResponse,
                'order_source' => $result->orderSource,
                'reconstructed' => $result->reconstruction === null ? null : [
                    'items' => $result->reconstruction->items,
                    'alternatives' => $result->reconstruction->alternatives,
                ],
            ]);
            $result->slipVerificationId = $created->id;
        } catch (UniqueConstraintViolationException $e) {
            // ชน unique index (trans_ref ที่ passed ใช้ได้ครั้งเดียวทั้งระบบ — กันสอง request
            // ผ่านเช็ค duplicate พร้อมกัน): แปลงเป็น duplicate ห้ามปล่อยผ่านเป็น passed โดยไม่มีแถวบันทึก
            Log::warning('Slip trans_ref already used (unique index)', ['bot_id' => $bot->id, 'trans_ref' => $result->transRef]);

            return new SlipVerificationResult(
                isSlip: true, passed: false, failReason: 'duplicate',
                amount: $result->amount, transRef: $result->transRef,
            );
        } catch (\Throwable $e) {
            Log::error('Failed to record slip verification', ['bot_id' => $bot->id, 'error' => $e->getMessage()]);
        }

        return $result;
    }
}
