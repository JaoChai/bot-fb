<?php

namespace App\Services\Delivery;

use App\Exceptions\DeliveryAlreadyHandledException;
use App\Exceptions\LINEException;
use App\Jobs\MarkStockSold;
use App\Jobs\ProcessAutoDelivery;
use App\Jobs\SendDeliveryCard;
use App\Models\AccountDelivery;
use App\Models\AccountDeliveryItem;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\FlowPlugin;
use App\Models\SlipVerification;
use App\Services\LINEService;
use App\Services\Payment\PaymentMessageDetector;
use App\Services\Payment\TelegramAlertBotService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

/**
 * งานส่งบัญชีอัตโนมัติ: จองจาก stock (mhha_acc_db) → การ์ด Telegram → ส่ง LINE → sold
 * ห้าม log ค่า detail (credential) เด็ดขาด
 */
class AccountDeliveryService
{
    /** เส้นคั่นระหว่างบัญชีที่อยู่ bubble เดียวกัน (เคสยำ ≥5 บัญชี) — ให้เห็นขอบเขตชัด */
    private const ACCOUNT_DIVIDER = "\n\n━━━━━━━━━━━━━━\n\n";

    public function __construct(
        private readonly StockPoolService $pool,
        private readonly ProductMapper $mapper,
        private readonly TelegramAlertBotService $alertBot,
        private readonly LINEService $line,
    ) {}

    /**
     * สร้างงานส่งของ + จองทันที (เรียกจาก ReserveAccountStock job หลังยืนยันเงิน)
     * idempotent ด้วย unique(slip_verification_id) — เรียกซ้ำคืน null เฉยๆ
     *
     * @param  array<int, array{name: string, total: string, price?: string, qty?: int}>  $items
     */
    public function createFromPayment(
        Bot $bot,
        Conversation $conversation,
        int $slipVerificationId,
        ?float $amount,
        array $items,
    ): ?AccountDelivery {
        if (! config('delivery.enabled') || ! $bot->auto_delivery_enabled) {
            return null;
        }

        // lock conversation ระหว่างเช็คคู่ซ้ำ+สร้างงาน: กัน 2 dispatch path (EasySlip vs manual)
        // ยิงพร้อมกันแล้วต่างฝ่ายต่างมองไม่เห็นกัน จนได้การ์ด 2 ใบที่ไม่มีคำเตือนสักใบ
        try {
            [$delivery, $duplicateOf] = DB::transaction(function () use ($bot, $conversation, $slipVerificationId, $amount) {
                Conversation::whereKey($conversation->id)->lockForUpdate()->first();

                $duplicateOf = $this->recentDuplicateDelivery($conversation->id, $amount, $slipVerificationId);

                return [AccountDelivery::create([
                    'bot_id' => $bot->id,
                    'conversation_id' => $conversation->id,
                    'slip_verification_id' => $slipVerificationId,
                    'status' => AccountDelivery::STATUS_RESERVING,
                    'amount' => $amount,
                ]), $duplicateOf];
            });
        } catch (UniqueConstraintViolationException) {
            return null; // webhook ซ้ำ/job รันซ้ำ (slip เดียวกัน) — unique(slip) กันไว้แล้ว
        }

        if ($duplicateOf !== null) {
            Log::info('Delivery: created despite recent same-amount delivery — card carries a warning', [
                'conversation_id' => $conversation->id, 'amount' => $amount,
                'duplicate_of' => $duplicateOf->id,
            ]);
        }

        $deliverable = false;
        // floor ที่ 1 กัน footgun: ตั้ง max_qty=0 ผิดจะทำให้ loop ไม่รัน item หายเงียบ
        $maxQty = max(1, config_int('delivery.max_qty', 20));
        foreach ($items as $item) {
            // ข้ามของแถมราคา 0 ก่อนแมพ กัน parser จับ "Page" ไปสร้าง support_link
            // (ส่งข้อความแจ้งรับเพจผิด) ทั้งที่ลูกค้าซื้อแค่บัญชี
            if (PaymentMessageDetector::isZeroPriceItem($item)) {
                Log::info('Delivery: skip zero-price summary line', [
                    'delivery_id' => $delivery->id, 'product' => $item['name'] ?? '',
                ]);

                continue;
            }
            $rawQty = max(1, (int) ($item['qty'] ?? 1));
            $qty = min($maxQty, $rawQty);
            // เกินเพดานแล้ว "จองให้น้อยกว่าที่สั่ง" — เดิมบอกแค่ผ่าน Log::warning ซึ่ง
            // LOG_LEVEL บน prod กลืนทิ้ง เจ้าของจึงไม่มีทางรู้ว่าลูกค้ายังขาดของ
            // จากนี้ผูกไว้กับ item เพื่อให้ขึ้นหน้าการ์ด Telegram (cardText)
            $requestedQty = $qty < $rawQty ? $rawQty : null;
            $product = $this->mapper->map($item['name']);

            if ($product === null) {
                $delivery->items()->create([
                    'product_name' => $item['name'], 'kind' => AccountDeliveryItem::KIND_MANUAL,
                    'qty' => $qty, 'requested_qty' => $requestedQty, 'status' => AccountDeliveryItem::ST_UNMAPPED,
                ]);

                continue;
            }

            if ($product->delivery_method === 'support_link') {
                $delivery->items()->create([
                    'product_name' => $product->name, 'kind' => AccountDeliveryItem::KIND_SUPPORT_LINK,
                    'qty' => $qty, 'requested_qty' => $requestedQty, 'status' => AccountDeliveryItem::ST_RESERVED,
                ]);
                $deliverable = true;

                continue;
            }

            for ($u = 0; $u < $qty; $u++) {
                // สร้าง item anchor ก่อนจอง: ถ้า process ตายหลัง reserveOne สำเร็จแต่ก่อน update
                // จะเหลือ item ค้าง reserving ให้ตามได้ ไม่ใช่ stock หายเงียบไม่มีที่อ้างอิง
                $item = $delivery->items()->create([
                    'product_name' => $product->name,
                    'stock_code' => $product->stock_code,
                    'kind' => AccountDeliveryItem::KIND_STOCK,
                    'qty' => 1,
                    'requested_qty' => $u === 0 ? $requestedQty : null,
                    'status' => AccountDeliveryItem::ST_RESERVING,
                ]);
                try {
                    $row = $this->pool->reserveOne($product->stock_code, StockPoolService::orderRef($delivery->id));
                } catch (\Throwable $e) {
                    Log::error('Delivery: stock reserve failed', [
                        'delivery_id' => $delivery->id, 'stock_code' => $product->stock_code,
                        'error' => $e->getMessage(),
                    ]);
                    $row = null;
                }
                $item->update([
                    'stock_item_id' => $row['id'] ?? null,
                    'status' => $row === null
                        ? AccountDeliveryItem::ST_SHORTAGE
                        : AccountDeliveryItem::ST_RESERVED,
                ]);
                if ($row !== null) {
                    $deliverable = true;
                }
            }
        }

        $delivery->update([
            'status' => $deliverable ? AccountDelivery::STATUS_RESERVED : AccountDelivery::STATUS_FAILED,
        ]);

        // ส่งผ่าน job เพื่อให้ยิงซ้ำได้เอง — ห้ามเรียก sendCard ตรงๆ ที่นี่
        // เมธอดนี้ถูกเรียกจาก ReserveAccountStock ที่ตั้ง tries=1 ไว้ (กันจองสต๊อกซ้ำ)
        // การ์ดที่ยิงพลาดตรงนี้จึงไม่มีทางได้ไปต่อ ถ้าไม่แยกออกเป็น job ของตัวเอง
        //
        // แยกเส้นทางตามโหมดส่งของแทนคน (แผน §1.4 ข้อ 1): 1 งาน = 1 การ์ดเสมอ
        // off → SendDeliveryCard ตรงเหมือนเดิม; shadow/on → ProcessAutoDelivery
        // เป็นผู้ยิงการ์ดจุดเดียวหลังตัดสินใจจบ (ไม่ยิงซ้ำตอนจอง)
        $mode = (string) ($bot->auto_send_mode ?? 'off');
        if ($delivery->status === AccountDelivery::STATUS_RESERVED && in_array($mode, ['shadow', 'on'], true)) {
            ProcessAutoDelivery::dispatchSafely($delivery->id, $duplicateOf !== null, $this->duplicateWarning($duplicateOf));
        } else {
            SendDeliveryCard::dispatchSafely($delivery->id, $this->duplicateWarning($duplicateOf));
        }

        return $delivery;
    }

    /**
     * งานส่งยอดเดียวกันบน conversation นี้ที่ยัง active/ส่งแล้ว ในหน้าต่างเวลา — คืน null ถ้าไม่มี
     *
     * ระบบแยกไม่ออกว่า "จ่ายก้อนเดิมเข้า 2 path" หรือ "ลูกค้าซื้อชุดเดิมซ้ำ" จึงไม่บล็อก
     * แต่เอางานที่ซ้ำไปติดคำเตือนบนการ์ดให้เจ้าของตัดสิน (บล็อกเองทำให้ออเดอร์จริงหายเงียบ)
     */
    private function recentDuplicateDelivery(int $conversationId, ?float $amount, int $slipVerificationId): ?AccountDelivery
    {
        $window = now()->subMinutes(config_int('delivery.dedup_window_minutes', 30));

        $query = AccountDelivery::where('conversation_id', $conversationId)
            ->whereIn('status', [
                AccountDelivery::STATUS_RESERVING,
                AccountDelivery::STATUS_RESERVED,
                AccountDelivery::STATUS_DELIVERING,
                AccountDelivery::STATUS_DELIVERED,
            ])
            ->where('created_at', '>=', $window)
            ->where(fn ($q) => $amount === null ? $q->whereNull('amount') : $q->where('amount', $amount));

        // trans_ref คนละค่า = ยืนยันได้ว่าคนละการโอน ไม่ใช่เรื่องน่าสงสัย → ไม่ต้องเตือนให้รำคาญ
        // trans_ref ว่าง = manual confirm ที่ไม่มีสลิป เทียบไม่ได้ → ยังนับเป็นคู่ที่ต้องเตือน
        $transRef = SlipVerification::whereKey($slipVerificationId)->value('trans_ref');
        if ($transRef !== null && $transRef !== '') {
            $otherTransfers = SlipVerification::where('conversation_id', $conversationId)
                ->whereNotNull('trans_ref')
                ->where('trans_ref', '!=', $transRef)
                ->pluck('id');
            $query->whereNotIn('slip_verification_id', $otherTransfers);
        }

        return $query->latest('id')->first();
    }

    /** คำเตือนหัวการ์ดเมื่อมีงานยอดเดียวกันเพิ่งเกิดไป — คืน '' ถ้าไม่มีคู่ซ้ำ */
    private function duplicateWarning(?AccountDelivery $duplicateOf): string
    {
        if ($duplicateOf === null) {
            return '';
        }

        $minutes = (int) $duplicateOf->created_at->diffInMinutes(now());

        return "⚠️ <b>ยอดนี้ซ้ำกับงาน #{$duplicateOf->id}</b> เมื่อ {$minutes} นาทีที่แล้ว\n"
            ."ถ้าเป็นเงินก้อนเดิม กด \"ยกเลิก คืนเข้า stock\"\n\n";
    }

    /**
     * ข้อความเตือน "ยังต้องส่งเอง" สำหรับ item ที่ shortage/unmapped — คืน '' ถ้าไม่มี
     * ใช้ต่อท้ายข้อความสำเร็จตอนกดส่ง เพื่อไม่ให้คำเตือนหายตอน editMessageText แทนที่ทั้งการ์ด
     */
    public function pendingManualNote(AccountDelivery $delivery): string
    {
        $names = $delivery->items()
            ->whereIn('status', [AccountDeliveryItem::ST_SHORTAGE, AccountDeliveryItem::ST_UNMAPPED])
            ->pluck('product_name')->unique()->values()->all();

        return $names === [] ? '' : "\n⚠️ ยังต้องส่งเอง: ".TelegramAlertBotService::esc(implode(', ', $names));
    }

    /**
     * สรุปหลังส่งสำเร็จ: ขนาดชุดที่ใช้จริง (จาก chosen_set_size + จำนวนรอบจริงจากการส่ง)
     * + คำเตือน shortage/unmapped เดิม — ใช้กับ editMessageText ที่แทนที่การ์ดหลังกดส่ง
     */
    public function statusNoteAfterDelivery(AccountDelivery $delivery): string
    {
        // ผู้เรียก (controller) โหลดงานไว้ก่อน deliver() — โมเดลในมือสถานะค้าง reserved ต้อง fresh ก่อนอ่าน
        $delivery = $delivery->fresh() ?? $delivery;
        $note = '';

        // นับจากของที่ถึงลูกค้าจริง (delivered) ไม่ใช่เดาจากตัวเลขบนปุ่ม
        $deliveredCount = $delivery->items()
            ->where('kind', AccountDeliveryItem::KIND_STOCK)
            ->whereIn('status', [AccountDeliveryItem::ST_DELIVERED])
            ->count();
        if ($delivery->status === AccountDelivery::STATUS_DELIVERED && $deliveredCount > 0) {
            $note .= $delivery->chosen_set_size !== null
                ? "\n✅ ส่งแล้ว · ชุดละ {$delivery->chosen_set_size} (".max(1, (int) ceil($deliveredCount / $delivery->chosen_set_size)).' ชุด)'
                : "\n✅ ส่งแล้ว · ".($deliveredCount >= config_int('delivery.split_from', 10) ? 'แบ่งครึ่ง (2 ชุด)' : '1 ชุด');
        }

        return $note.$this->pendingManualNote($delivery);
    }

    /**
     * ส่งการ์ดสรุป + ปุ่มเข้า Telegram (ใช้ตอนสร้างงาน และตอนเตือนซ้ำ)
     *
     * @return bool false = การ์ดไม่ได้ออก ผู้เรียกต้องจัดการต่อ (ยิงซ้ำ / บันทึกไว้ตาม)
     */
    public function sendCard(AccountDelivery $delivery, string $prefix = ''): bool
    {
        $plugin = $this->telegramPlugin($delivery);
        if (! $plugin) {
            Log::warning('Delivery: no telegram plugin for card', ['delivery_id' => $delivery->id]);

            return false;
        }

        // การ์ดแจ้ง "ส่งเองแล้ว" (แผน §1.4 แบบที่ 1): ไม่มีปุ่ม และไม่มีคะแนน Match/Risk
        // บนการ์ด (จุดแก้ 4 ของใบสั่ง — คะแนนเก็บในคอลัมน์ auto_send_scores อย่างเดียว)
        $autoSent = $delivery->status === AccountDelivery::STATUS_DELIVERED
            && $delivery->auto_send_decision === AccountDelivery::DECISION_AUTO_SENT;

        $keyboard = $delivery->status === AccountDelivery::STATUS_RESERVED
            ? $this->cardKeyboard($delivery)
            : null;

        $result = $this->alertBot->sendMessage(
            $plugin->config['access_token'] ?? '',
            (string) ($plugin->config['chat_id'] ?? ''),
            $prefix.($autoSent ? $this->autoSentNoticeText($delivery) : $this->cardText($delivery)),
            $keyboard,
        );

        if ($result === null) {
            return false;
        }

        // จดใบที่ถือปุ่มไว้ ให้รอบเตือนซ้ำ reply มาที่ใบนี้แทนการสร้างปุ่มชุดใหม่
        // เทียบ !== null ไม่ใช่ truthiness: result ที่ว่าง ([]) ยังแปลว่าส่งสำเร็จ
        if (isset($result['message_id'])) {
            $delivery->update(['card_message_id' => (int) $result['message_id']]);
        }

        return true;
    }

    /**
     * เตือนงานที่ค้างกดยืนยัน — ข้อความสั้นไม่มีปุ่ม ที่ reply กลับไปที่การ์ดใบแรก
     *
     * เจตนา: 1 งานต้องมีปุ่มกดอยู่ชุดเดียวเสมอ เดิมรอบเตือนส่งการ์ดเต็มพร้อมปุ่มชุดใหม่
     * ทุกรอบ พอกดส่งจากใบหนึ่ง ปุ่มบนใบอื่นยังค้าง เจ้าของเผลอกดซ้ำได้
     * (กดซ้ำไม่ทำให้ส่งของซ้ำ — deliver() กันไว้ — แต่ทำให้สับสนว่าตกลงส่งไปหรือยัง)
     *
     * @return bool false = ใบเตือนไม่ออก ผู้เรียกต้องไม่ประทับ last_reminded_at
     */
    public function sendReminder(AccountDelivery $delivery, int $ageMinutes): bool
    {
        // การ์ดใบแรกไม่เคยไปถึง Telegram (เหตุการณ์ 1 ส.ค. 2026) — งานนี้ยังไม่มีปุ่มให้กดเลย
        // ต้องส่งการ์ดเต็มพร้อมปุ่ม ไม่ใช่ข้อความชี้ไปที่การ์ดที่ไม่มีอยู่จริง
        if ($delivery->card_message_id === null) {
            return $this->sendCard($delivery, "⏰ <b>เตือน:</b> งานส่งของค้างมา <code>{$ageMinutes}</code> นาทีแล้ว ยังไม่ได้กดส่ง\n\n");
        }

        $plugin = $this->telegramPlugin($delivery);
        if (! $plugin) {
            Log::warning('Delivery: no telegram plugin for reminder', ['delivery_id' => $delivery->id]);

            return false;
        }

        $customer = $this->customerLabel($delivery->conversation);
        $amount = $this->amountLabel($delivery);

        $text = "⏰ <b>เตือน:</b> งาน #{$delivery->id} ค้างมา <code>{$ageMinutes}</code> นาทีแล้ว ยังไม่ได้กดส่ง\n"
            ."👤 <b>{$customer}</b> · 💵 <code>{$amount}</code> บาท\n"
            .'👆 กดปุ่มบนการ์ดที่ quote ไว้';

        return $this->alertBot->sendMessage(
            $plugin->config['access_token'] ?? '',
            (string) ($plugin->config['chat_id'] ?? ''),
            $text,
            null,
            $delivery->card_message_id,
        ) !== null;
    }

    /**
     * งานที่ส่งไปบางรอบแล้ว (รอบหลังพัง) — บอกเจ้าของว่าลูกค้าได้ไปแล้วกี่บัญชี เหลือเท่าไร
     * ยังไม่เริ่มส่ง / ส่งครบแล้ว = '' (ไม่ต้องโชว์)
     */
    public function partialNote(AccountDelivery $delivery): string
    {
        if (! $delivery->exists) {
            return '';
        }
        $stock = $delivery->items()->where('kind', AccountDeliveryItem::KIND_STOCK);
        $sent = (clone $stock)->where('status', AccountDeliveryItem::ST_DELIVERED)->count();
        $left = (clone $stock)->where('status', AccountDeliveryItem::ST_RESERVED)->count();
        if ($sent === 0 || $left === 0) {
            return '';
        }
        $total = $sent + $left;

        return "⚠️ <b>ส่งแล้ว {$sent}/{$total} บัญชี เหลือ {$left}</b> — กดส่งอีกครั้งจะส่งเฉพาะที่เหลือ";
    }

    /** @return array<int, array<int, array{text: string, callback_data: string}>> */
    public function cardKeyboard(AccountDelivery $delivery): array
    {
        $legacy = [
            [['text' => '✅ ส่งให้ลูกค้าเลย', 'callback_data' => "dv|{$delivery->id}|x"]],
            [['text' => '↩️ ยกเลิก คืนเข้า stock', 'callback_data' => "dx|{$delivery->id}|x"]],
        ];

        // ปุ่มเลือกขนาดชุดเฉพาะงานที่เหลือ ≥ split_from (ต่ำกว่านั้นระบบส่งรอบเดียว ไม่มีอะไรให้เลือก)
        $left = (clone $delivery->items())
            ->where('kind', AccountDeliveryItem::KIND_STOCK)
            ->where('status', AccountDeliveryItem::ST_RESERVED)
            ->count();
        if ($left < max(2, config_int('delivery.split_from', 10))) {
            return $legacy;
        }

        $maxQty = config_int('delivery.max_qty', 30);
        $sizes = array_values(array_filter(
            array_unique([10, 15, 20]),
            fn (int $size): bool => $size < $left && $size <= $maxQty,
        ));
        if ($sizes === []) {
            // ไม่มีปุ่มไหนเล็กกว่าจำนวนที่เหลือได้ (เช่น N=10) — ไม่มีแถวปุ่มว่างให้ Telegram ปฏิเสธ
            return $legacy;
        }

        $buttons = array_map(
            fn (int $size): array => ['text' => "ชุดละ {$size}", 'callback_data' => "dv|{$delivery->id}|{$size}"],
            $sizes,
        );

        return [
            [['text' => '✅ แบ่งครึ่ง', 'callback_data' => "dv|{$delivery->id}|x"]],
            $buttons,
            $legacy[1],
        ];
    }

    /** ชื่อลูกค้าที่ขึ้นบนการ์ดและใบเตือน — escape แล้ว · ไม่มีชื่อใช้ "แชท #id" แทน */
    private function customerLabel(?Conversation $conv): string
    {
        return TelegramAlertBotService::esc($conv?->customerProfile?->display_name ?? "แชท #{$conv?->id}");
    }

    /** ยอดเงินที่ขึ้นบนการ์ดและใบเตือน — ไม่มียอดใช้ '-' */
    private function amountLabel(AccountDelivery $delivery): string
    {
        return $delivery->amount !== null ? number_format($delivery->amount) : '-';
    }

    private function cardText(AccountDelivery $delivery): string
    {
        $conv = $delivery->conversation;   // ยังใช้ต่อในบรรทัด "แชท #{$conv?->id}" ด้านล่าง — ห้ามลบ
        $customer = $this->customerLabel($conv);
        $amount = $this->amountLabel($delivery);

        $items = [];
        foreach ($delivery->items as $item) {
            $name = TelegramAlertBotService::esc($item->product_name);
            $items[] = match ($item->status) {
                AccountDeliveryItem::ST_RESERVED => $item->kind === AccountDeliveryItem::KIND_SUPPORT_LINK
                    ? "📦 {$name} ×{$item->qty} — ส่งลิงก์ Support ให้ลูกค้า"
                    : "📦 {$name} — จองแล้ว (#{$item->stock_item_id})",
                AccountDeliveryItem::ST_SHORTAGE => "⚠️ {$name} — ของหมด ต้องส่งเอง",
                AccountDeliveryItem::ST_UNMAPPED => "⚠️ {$name} — ไม่รู้จักสินค้า ต้องส่งเอง",
                default => "• {$name} — ".TelegramAlertBotService::esc($item->status),
            };
        }

        $lines = [
            // จุดแก้ 4 ของใบสั่ง: delivering/delivery_unknown = ของอาจถึงลูกค้าแล้ว
            // หัวการ์ดห้ามบอก "พร้อมส่งสินค้า" (ชวนให้ส่งซ้ำ) — สถานะอื่นคงเดิมทุกตัวอักษร
            // จุดแก้ 2 ของใบสั่งแก้ 2: delivered = ส่งถึงลูกค้าแล้ว หัวต้องไม่ชวนกดส่งซ้ำด้วย
            match ($delivery->status) {
                AccountDelivery::STATUS_DELIVERING, AccountDelivery::STATUS_DELIVERY_UNKNOWN => "🚚 <b>ยังไม่ยืนยันว่าส่งถึงลูกค้าหรือยัง</b> · งาน #{$delivery->id}",
                AccountDelivery::STATUS_DELIVERED => "✅ <b>ส่งแล้ว</b> · งาน #{$delivery->id}",
                default => "🚚 <b>พร้อมส่งสินค้า</b> · งาน #{$delivery->id}",
            },
            "👤 <b>{$customer}</b> · แชท #{$conv?->id}",
            "💵 ยอด <code>{$amount}</code> บาท",
        ];
        // เตือน "สั่งเกินเพดาน" ขึ้นหัวการ์ด (บรรทัดแรก) — แอดมินกดปุ่มไล่จากบน ได้เห็นก่อนกดส่ง
        $capped = $delivery->items->whereNotNull('requested_qty');
        foreach ($capped as $item) {
            $name = TelegramAlertBotService::esc($item->product_name);
            // นับเป็น "ชิ้นที่จองได้จริง" ไม่ใช่จำนวนแถว: stock = 1 แถว/ชิ้น, support_link = 1 แถว qty=N
            // และตัด shortage/unmapped ออก (ของหมดไม่ใช่จองได้); รวม delivered เผื่อเตือนซ้ำหลังส่งแล้ว
            $reserved = $delivery->items
                ->where('product_name', $item->product_name)
                ->whereIn('status', [AccountDeliveryItem::ST_RESERVED, AccountDeliveryItem::ST_DELIVERED])
                ->sum('qty');
            array_unshift($lines, "⚠️ <b>{$name}: ลูกค้าสั่ง {$item->requested_qty} แต่จองได้ {$reserved}</b> (เกินเพดานระบบ) — ส่วนที่เหลือต้องส่งเอง");
        }
        if ($delivery->status === AccountDelivery::STATUS_RESERVED && ($partial = $this->partialNote($delivery)) !== '') {
            $lines[] = $partial;
        }
        if ($items !== []) {
            $lines[] = '<blockquote>'.implode("\n", $items).'</blockquote>';
        }
        if ($delivery->status === AccountDelivery::STATUS_FAILED) {
            $lines[] = '❌ ไม่มีรายการที่ส่งอัตโนมัติได้ — รบกวนส่งเองในแชทนะครับ';
        }

        return implode("\n", $lines);
    }

    /**
     * การ์ดแจ้งผล "ส่งของอัตโนมัติแล้ว" (แผน §1.4 แบบที่ 1) — ไม่มีปุ่ม ไม่มีคะแนน
     * (จุดแก้ 4: Match/Risk เก็บในฐานอย่างเดียว ห้ามขึ้นการ์ด) และไม่มี detail/รหัสผ่าน
     */
    private function autoSentNoticeText(AccountDelivery $delivery): string
    {
        $conv = $delivery->conversation;
        $customer = $this->customerLabel($conv);
        $amount = $this->amountLabel($delivery);

        $items = [];
        foreach ($delivery->items as $item) {
            $name = TelegramAlertBotService::esc($item->product_name);
            $items[] = $item->kind === AccountDeliveryItem::KIND_SUPPORT_LINK
                ? "📦 {$name} ×{$item->qty}"
                : "📦 {$name} ×{$item->qty} (#{$item->stock_item_id})";
        }

        $lines = [
            "✅ <b>ส่งของอัตโนมัติแล้ว</b> · งาน #{$delivery->id}",
            "👤 <b>{$customer}</b> · แชท #{$conv?->id}",
            "💵 ยอดเงินที่ส่ง: {$amount} บาท",
        ];
        if ($items !== []) {
            $lines[] = '<blockquote>'.implode("\n", $items).'</blockquote>';
        }

        return implode("\n", $lines);
    }

    /** ทางเข้าสำหรับเทสต์เท่านั้น — cardText เป็น private โดยตั้งใจ (ห้ามผู้เรียกอื่นประกอบการ์ดเอง) */
    public function cardTextForTesting(AccountDelivery $delivery): string
    {
        return $this->cardText($delivery);
    }

    public function telegramPlugin(AccountDelivery $delivery): ?FlowPlugin
    {
        $bot = $delivery->bot;
        $flow = $delivery->conversation?->currentFlow ?? $bot?->defaultFlow;

        return $flow?->plugins()
            ->where('type', 'telegram')
            ->where('enabled', true)
            ->first();
    }

    /**
     * ส่งของให้ลูกค้า (เรียกตอนเจ้าของกดปุ่ม ✅ ใน Telegram)
     * ลำดับ: lock สถานะ → push LINE → ย้ายเข้า items_sold → บันทึกประวัติ
     * push พังของยังอยู่ reserved กดใหม่ได้; markSold พังหลัง push = log error ให้ reconcile เจอ
     *
     * @throws DeliveryAlreadyHandledException สถานะไม่ใช่ reserved (กดซ้ำ/ยกเลิกแล้ว)
     */
    public function deliver(AccountDelivery $delivery, string $confirmedByName, ?int $setSize = null): void
    {
        // ค่าขนาดชุดมาจาก callback ของ client — ใช้เฉพาะค่าในช่วงที่ยอมรับได้ นอกเหนือจากนั้นละเชิงแล้วใช้พฤติกรรมเดิม
        if ($setSize !== null && ($setSize < 1 || $setSize > config_int('delivery.max_qty', 30))) {
            Log::warning('Delivery: setSize out of range — fallback to halving', [
                'delivery_id' => $delivery->id, 'raw' => $setSize,
            ]);
            $setSize = null;
        }

        // จองสิทธิ์ส่ง: reserved → delivering ใน transaction เดียว กันกดพร้อมกัน
        // delivery_unknown = รอบก่อนผล push กำกวม (ไม่รู้ว่าถึงลูกค้าหรือยัง) — กดส่งใหม่ได้
        // (push ซ้ำใช้ retry key เดิม LINE จะไม่ส่งซ้ำ) แต่ cancel จะปฏิเสธ
        $delivery = DB::transaction(function () use ($delivery, $setSize) {
            $locked = AccountDelivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [AccountDelivery::STATUS_RESERVED, AccountDelivery::STATUS_DELIVERY_UNKNOWN], true)) {
                throw new DeliveryAlreadyHandledException($locked->status);
            }
            $locked->update(['status' => AccountDelivery::STATUS_DELIVERING, 'chosen_set_size' => $setSize]);

            return $locked;
        });

        try {
            $stockItems = $delivery->items()
                ->where('kind', AccountDeliveryItem::KIND_STOCK)
                ->where('status', AccountDeliveryItem::ST_RESERVED)
                ->get();
            $supportItems = $delivery->items()
                ->where('kind', AccountDeliveryItem::KIND_SUPPORT_LINK)
                ->where('status', AccountDeliveryItem::ST_RESERVED)
                ->get();

            $reservedRows = $this->pool->getReserved($stockItems->pluck('stock_item_id')->all());
            foreach ($stockItems as $item) {
                if (! isset($reservedRows[$item->stock_item_id])) {
                    throw new \RuntimeException("reserved row missing: #{$item->stock_item_id}");
                }
            }

            // เลขลำดับนับต่อจากบัญชีที่ส่งไปแล้ว (เคสกดส่งใหม่หลังรอบสองพัง) ให้ลูกค้าเห็น (6/10) ไม่ใช่ (1/5)
            $alreadySent = $delivery->items()
                ->where('kind', AccountDeliveryItem::KIND_STOCK)
                ->where('status', AccountDeliveryItem::ST_DELIVERED)
                ->count();
            $messages = $this->buildCustomerMessages($delivery, $stockItems, $supportItems, $reservedRows, $alreadySent);

            // แจ้งลูกค้าตรงนั้นด้วยว่าถูกเพดานตัดจำนวน (สั่ง X ได้ Y) — อย่าให้ส่งเงียบๆ แล้วลูกค้านับเองว่าขาด
            // ทุกสินค้าที่โดนตัดมีบรรทัดของตัวเอง รวมเป็นบับเบิลเดียว
            $capNotice = $this->capNotice($delivery);

            // จัดทุกรอบให้เสร็จ + ตรวจขนาดก่อนยิงรอบแรก: ถ้ารอบไหนเกิน limit ต้องพังตอนยังไม่ส่งอะไรเลย
            // (capNotice เข้ารอบสุดท้ายใน splitRounds/packRound แล้ว — หลังบัญชี ก่อน support)
            $rounds = $this->splitRounds($stockItems->values()->all(), $messages['accounts'], $messages['support'], $delivery->chosen_set_size, $capNotice);
            foreach ($rounds as $round) {
                $this->assertFitsSinglePush($delivery, $round['bubbles']);
            }
        } catch (\Throwable $e) {
            $delivery->update(['status' => AccountDelivery::STATUS_RESERVED]);
            throw $e;
        }

        foreach ($rounds as $round) {
            try {
                $this->pushToLine($delivery, $round['bubbles']);
            } catch (LINEException $e) {
                if ($e->getCode() === 409) {
                    // 409 = retry key เดิมถูกยอมรับไปแล้ว (ส่งซ้ำหลังผลกำกวม) — LINE ปฏิเสธส่งซ้ำ
                    // = รอบนี้ถึงลูกค้าแน่นอน → ปิดรอบเป็น delivered แล้วทำรอบถัดไป
                    // (ห้ามกลับ reserved: cancel จะคืนของที่ลูกค้าได้ไปแล้วเข้า stock)
                    $this->markRoundDelivered($delivery, $round['items'], $confirmedByName);

                    continue;
                }
                if ($e->getCode() >= 400 && $e->getCode() < 500) {
                    // LINE ปฏิเสธชัดเจน (4xx) = รอบนี้แน่นอนว่าไม่ถึงลูกค้า → reserved กดส่งใหม่/ยกเลิกได้
                    $delivery->update(['status' => AccountDelivery::STATUS_RESERVED]);
                } else {
                    // 5xx/ไม่มี HTTP status = ไม่รู้ว่ารอบนี้ถึงมือลูกค้าหรือยัง → ห้ามกลับ reserved
                    // (reserved = cancel คืน stock ได้ → บัญชีที่ลูกค้าอาจได้ไปแล้วถูกขายซ้ำ)
                    $delivery->update(['status' => AccountDelivery::STATUS_DELIVERY_UNKNOWN]);
                }
                throw $e;
            } catch (\Throwable $e) {
                // connection error/timeout = ไม่รู้ว่ารอบนี้ถึงมือลูกค้าหรือยัง → ห้ามกลับ reserved เหมือนกัน
                // กดส่งใหม่ได้ (deliver รับ delivery_unknown) โดย push ซ้ำใช้ retry key เดิม LINE ไม่ส่งซ้ำ
                $delivery->update(['status' => AccountDelivery::STATUS_DELIVERY_UNKNOWN]);
                throw $e;
            }
            // รอบนี้ถึงลูกค้าแล้ว — ปิดเป็นส่งแล้ว/ขายแล้วทันที; อยู่นอก try ด้านบนโดยตั้งใจ:
            // ถ้าบันทึกพัง (DB ล่ม) ต้องค้าง delivering ให้ reconcile เตือน "เช็คแชทก่อน" ห้ามย้อนเป็น reserved
            // (reserved = ปุ่มยกเลิกคืน stock ได้ → บัญชีที่ลูกค้าได้ไปแล้วถูกขายซ้ำ)
            $this->markRoundDelivered($delivery, $round['items'], $confirmedByName);
        }

        $delivery->update([
            'status' => AccountDelivery::STATUS_DELIVERED,
            'confirmed_by' => $confirmedByName,
            'delivered_at' => now(),
        ]);
        $delivery->items()
            ->where('status', AccountDeliveryItem::ST_RESERVED)
            ->update(['status' => AccountDeliveryItem::ST_DELIVERED]);

        $this->recordConversationMessage($delivery);
    }

    /**
     * ยกเลิกงาน คืนของเข้า items_available (manual escape hatch — ระบบไม่คืนอัตโนมัติ)
     * mark canceled ก่อนคืนของ: ถ้าคืนพังกลางทาง แถวค้างใน items_reserved ให้ reconcile เจอ
     *
     * @throws DeliveryAlreadyHandledException สถานะไม่ใช่ reserved
     */
    public function cancel(AccountDelivery $delivery, string $byName): void
    {
        $delivery = DB::transaction(function () use ($delivery, $byName) {
            $locked = AccountDelivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== AccountDelivery::STATUS_RESERVED) {
                throw new DeliveryAlreadyHandledException($locked->status);
            }
            $locked->update(['status' => AccountDelivery::STATUS_CANCELED, 'confirmed_by' => $byName]);

            return $locked;
        });

        $ids = $delivery->items()
            ->where('kind', AccountDeliveryItem::KIND_STOCK)
            ->where('status', AccountDeliveryItem::ST_RESERVED)
            ->pluck('stock_item_id')
            ->all();
        $this->pool->returnToAvailable($ids);
        $delivery->items()
            ->where('status', AccountDeliveryItem::ST_RESERVED)
            ->update(['status' => AccountDeliveryItem::ST_RETURNED]);
    }

    /**
     * @return array{accounts: array<int, string>, support: ?string}
     *
     * แต่ละบัญชี = 1 ข้อความ; support แยกออกมาต่างหาก (null ถ้าไม่มี):
     * มีเพจ → ข้อความเพจ, บัญชีล้วน → ข้อความ Support เรื่องบัญชี/ตั้งค่า
     */
    private function buildCustomerMessages(AccountDelivery $delivery, $stockItems, $supportItems, array $reservedRows, int $alreadySent = 0): array
    {
        $accounts = [];
        $n = $alreadySent + $stockItems->count();
        foreach ($stockItems->values() as $i => $item) {
            $row = $reservedRows[$item->stock_item_id];
            $no = $alreadySent + $i + 1;
            $text = "✅ {$item->product_name} ({$no}/{$n})\n\n{$row['detail']}";
            // แจ้ง id ตามข้อมูลจริงของแถวนั้น: BM มี bmId+adsId, ส่วนตัวมีแค่ adsId, G3D ไม่มี
            $idLines = [];
            foreach (['BM ID' => 'bmId', 'Ads ID' => 'adsId'] as $label => $column) {
                $value = trim((string) ($row[$column] ?? ''));
                if ($value !== '') {
                    $idLines[] = "{$label}: {$value}";
                }
            }
            if ($idLines !== []) {
                $text .= "\n\n".implode("\n", $idLines);
            }
            $accounts[] = $text;
        }

        $support = null;
        if ($supportItems->isNotEmpty()) {
            $support = $this->supportLinkText($delivery);
        } elseif ($stockItems->isNotEmpty()) {
            $support = config_string('delivery.account_support_template');
        }

        return ['accounts' => $accounts, 'support' => $support];
    }

    /** ข้อความเพจ: แทน {customer} ด้วยชื่อลูกค้า — ไม่มีชื่อก็ตัด placeholder ทิ้งให้ประโยคยังอ่านลื่น */
    private function supportLinkText(AccountDelivery $delivery): string
    {
        $template = config_string('delivery.support_link_template');
        $name = trim((string) $delivery->conversation?->customerProfile?->display_name);

        return $name === ''
            ? (string) preg_replace('/\h*\{customer\}/u', '', $template)
            : str_replace('{customer}', $name, $template);
    }

    /**
     * ข้อความแจ้งลูกค้าว่าถูกเพดานตัดจำนวน — ทุกสินค้าที่โดนตัดมีบรรทัดของตัวเอง (บรรทัดเดียว/สินค้า)
     * คืน null เมื่อไม่มีอะไรถูกตัด (ไม่มี requested_qty หรือจองได้ครบ)
     */
    private function capNotice(AccountDelivery $delivery): ?string
    {
        $cappedItems = $delivery->items->whereNotNull('requested_qty');
        if ($cappedItems->isEmpty()) {
            return null;
        }

        $lines = [];
        foreach ($cappedItems as $item) {
            $reserved = (int) $delivery->items
                ->where('product_name', $item->product_name)
                ->whereIn('status', [AccountDeliveryItem::ST_RESERVED, AccountDeliveryItem::ST_DELIVERED])
                ->sum('qty');
            $missing = max(0, $item->requested_qty - $reserved);
            if ($reserved > 0 && $missing > 0) {
                $lines[] = "📦 ระบบส่งให้แล้ว {$reserved} จาก {$item->requested_qty} บัญชี ({$item->product_name})"
                    ." อีก {$missing} บัญชี ทีมงานกำลังส่งตามให้ในแชตนี้นะครับ";
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * แบ่งการส่งเป็นรอบ (1 รอบ = 1 push): บัญชี ≥ delivery.split_from → 2 รอบ ครึ่งแรกได้เศษ (15 → 8+7)
     * น้อยกว่านั้นรอบเดียวเหมือนเดิม; support ไปท้ายรอบสุดท้ายเสมอ
     * แต่ละรอบปิดสถานะของตัวเองหลัง push สำเร็จ (markRoundDelivered) — push ที่ถึงลูกค้าแล้วห้ามถูกนับว่า "ยังไม่ส่ง"
     * ออเดอร์ที่แบ่งรอบ (≥ split_from): แต่ละรอบรวมเป็น bubble เดียว (หนึ่งชุด = หนึ่งข้อความ)
     * เกิน 5000 ตัวอักษรจึงแยกเป็นกลุ่มติดกันที่สุดที่แต่ละก้อน ≤ 5000 แบบสมดุล
     *
     * @param  array<int, AccountDeliveryItem>  $items  เรียงตรงกับ $accounts
     * @param  array<int, string>  $accounts
     * @return array<int, array{items: array<int, AccountDeliveryItem>, bubbles: array<int, string>}>
     */
    private function splitRounds(array $items, array $accounts, ?string $support, ?int $chosenSetSize = null, ?string $capNotice = null): array
    {
        if ($accounts === [] && $support === null) {
            throw new \RuntimeException('nothing to deliver');
        }

        $count = count($accounts);
        $splitFrom = max(2, config_int('delivery.split_from', 10));
        // ขนาดชุดที่แอดมินเลือกบนการ์ด (ตั้งใหม่ทุกครั้งที่กดส่ง) มาก่อนการแบ่งครึ่งอัตโนมัติเสมอ —
        // รอบหลังพังกดส่งซ้ำด้วยปุ่มขนาดเดิม ก็ยังแบ่งตามชุดที่เลือกไว้ ไม่หลุดกลับไปแบ่งครึ่งเอง
        if ($chosenSetSize !== null) {
            $sizes = [];
            for ($remaining = $count; $remaining > 0; $remaining -= min($chosenSetSize, $remaining)) {
                $sizes[] = min($chosenSetSize, $remaining);
            }
        } else {
            $firstSize = $count >= $splitFrom ? (int) ceil($count / 2) : $count;
            $sizes = $firstSize < $count ? [$firstSize, $count - $firstSize] : [$count];
        }
        $isSplit = count($sizes) > 1;

        $rounds = [];
        $offset = 0;
        foreach ($sizes as $i => $size) {
            $isLast = $i === count($sizes) - 1;
            $roundAccounts = array_slice($accounts, $offset, $size);
            $roundSupport = $isLast ? $support : null;
            $rounds[] = [
                'items' => array_slice($items, $offset, $size),
                'bubbles' => $isSplit
                    ? $this->packRound($roundAccounts, $roundSupport, $isLast ? $capNotice : null)
                    : $this->packTexts($roundAccounts, $roundSupport, $isLast ? $capNotice : null),
            ];
            $offset += $size;
        }

        return $rounds;
    }

    /**
     * LINE ให้ 5 ข้อความ/push, ข้อความละ ~5000 ตัวอักษร — เกินให้ throw ก่อนส่ง (fail-safe: ยังไม่ส่งรอบไหนเลย)
     */
    private function assertFitsSinglePush(AccountDelivery $delivery, array $bubbles): void
    {
        $conversation = $delivery->conversation;
        if ($conversation?->channel_type !== 'line' || ! $conversation->external_customer_id) {
            throw new \RuntimeException('delivery target is not a LINE conversation');
        }
        if (count($bubbles) > 5 || $this->anyBubbleTooLong($bubbles)) {
            throw new \RuntimeException('delivery message too large for a single LINE push');
        }
    }

    /** ส่ง 1 รอบเป็น push เดียว (text ล้วน ห้ามผ่าน LLM/Flex) — ภายในรอบเป็น all-or-nothing ตาม LINE */
    private function pushToLine(AccountDelivery $delivery, array $bubbles): void
    {
        $this->line->replyWithFallback(
            $delivery->bot, null, $delivery->conversation->external_customer_id,
            array_map(fn (string $t) => ['type' => 'text', 'text' => $t], $bubbles),
            $this->pushRetryKeyFor($delivery, $bubbles),
        );
    }

    /**
     * retry key ของ push รอบนี้ — deterministic จากเนื้อหา: เนื้อหารอบเดิม = key เดิม
     * กดส่งใหม่หลังผล push กำกวม (delivery_unknown) LINE เห็น key เดิมจะไม่ส่งซ้ำให้ลูกค้า
     * เนื้อหาต่างไป = key ต่างไป (LINE ปฏิเสธ key เดิม+เนื้อหาใหม่ → fail-closed ปลอดภัยกว่า)
     */
    private function pushRetryKeyFor(AccountDelivery $delivery, array $bubbles): string
    {
        return (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'delivery-push|'.$delivery->id.'|'.md5(json_encode($bubbles)));
    }

    /**
     * ปิดรอบที่ถึงลูกค้าแล้ว: item → delivered และย้ายของเข้า items_sold
     * markSold พัง = ห้าม throw (ลูกค้าได้ของแล้ว) → dispatch job ตามเก็บแทน
     *
     * @param  array<int, AccountDeliveryItem>  $items
     */
    private function markRoundDelivered(AccountDelivery $delivery, array $items, string $confirmedByName): void
    {
        if ($items === []) {
            return;
        }

        $delivery->items()
            ->whereIn('id', array_map(fn (AccountDeliveryItem $i) => $i->id, $items))
            ->update(['status' => AccountDeliveryItem::ST_DELIVERED]);

        $stockItemIds = array_map(fn (AccountDeliveryItem $i) => $i->stock_item_id, $items);
        try {
            $this->pool->markSold($stockItemIds, $confirmedByName, 'bot-fb');
        } catch (\Throwable $e) {
            // dispatch job ตามเก็บ (idempotent) แทนปล่อยของค้าง items_reserved ให้เจ้าของเดาเอง
            Log::error('Delivery: markSold failed AFTER customer push — retry job dispatched', [
                'delivery_id' => $delivery->id, 'error' => $e->getMessage(),
            ]);
            try {
                MarkStockSold::dispatch($stockItemIds, $confirmedByName);
            } catch (\Throwable $dispatchError) {
                // ลูกค้าได้ของแล้ว — dispatch พังก็ต้องจบ DELIVERED ให้ได้ (ของค้าง items_reserved ให้ reconcile จับ)
                Log::error('Delivery: MarkStockSold dispatch failed — ของค้างรอ reconcile', [
                    'delivery_id' => $delivery->id, 'error' => $dispatchError->getMessage(),
                ]);
            }
        }
    }

    /**
     * จัด bubble สำหรับ push เดียว (≤5 ตาม LINE limit) โดยกัน 1 bubble ให้ support เสมอ:
     * บัญชี ≤ งบ → ตัวละ bubble; เกินงบ → กระจายลงครบงบให้สมดุล; แจ้งเพดาน (ถ้ามี) หลังบัญชี ก่อน support
     *
     * @param  array<int, string>  $accounts
     * @return array<int, string>
     */
    private function packTexts(array $accounts, ?string $support, ?string $capNotice = null): array
    {
        $extras = array_values(array_filter([$capNotice, $support], fn ($t) => $t !== null));
        $budget = 5 - count($extras);
        $bubbles = $this->groupAccounts($accounts, $budget);
        foreach ($extras as $extra) {
            $bubbles[] = $extra;
        }

        return $bubbles;
    }

    /**
     * แจกข้อความบัญชีลง bubble ให้แยกมากที่สุดแต่ไม่เกิน $max ก้อน:
     * ≤$max → ตัวละ bubble; เกิน → กระจายลงครบ $max ก้อนให้สมดุล (ก้อนแรกๆ ได้ +1 ถ้าหารไม่ลงตัว)
     * คั่นแต่ละบัญชีในก้อนเดียวกันด้วยเส้นคั่น (ACCOUNT_DIVIDER) ให้เห็นขอบเขตชัด
     *
     * @param  array<int, string>  $accounts
     * @return array<int, string>
     */
    private function groupAccounts(array $accounts, int $max): array
    {
        $accounts = array_values($accounts);
        $count = count($accounts);
        if ($count <= $max) {
            return $accounts;
        }

        $base = intdiv($count, $max);
        $rem = $count % $max;
        $bubbles = [];
        $offset = 0;
        for ($g = 0; $g < $max; $g++) {
            $size = $base + ($g < $rem ? 1 : 0);
            $bubbles[] = implode(self::ACCOUNT_DIVIDER, array_slice($accounts, $offset, $size));
            $offset += $size;
        }

        return $bubbles;
    }

    /**
     * จัด bubble ของ 1 รอบ "ในออเดอร์ที่แบ่งรอบ" (≥ delivery.split_from) — หนึ่งชุด = หนึ่งข้อความ:
     * รวมบัญชีทั้งรอบเป็น bubble เดียวด้วย ACCOUNT_DIVIDER; support ยังเป็น bubble ของตัวเองท้ายรอบสุดท้าย
     * ถ้ารวมแล้วเกิน 5000 ตัวอักษร (limit ของ LINE): แยกเป็นกลุ่มติดกัน "น้อยกลุ่มที่สุด" ที่แต่ละก้อน ≤ 5000
     * แบ่งตามจำนวนบัญชีให้สมดุล (ขนาดต่างกัน ≤ 1) โดยกำหนดเพดานจำนวนก้อนตาม LINE (5, ถ้ามี support ร่วม push = 4)
     * บับเบิลแจ้งเพดาน (capNotice) กินโควตา bubble ของ push ด้วย — ต้องกันที่ไว้ให้ ไม่งั้น push มี 6 บับเบิล
     * แล้ว assertFitsSinglePush throw ทั้งงาน; เรียงหลังบัญชี ก่อน support เสมอ
     * ถ้าแม้แต่งบสูงสุดก็ยังเกิน — คืนงบสูงสุดไปให้ assertFitsSinglePush throw ตามระบบเดิม (fail-safe ก่อนส่ง)
     *
     * @param  array<int, string>  $accounts
     * @return array<int, string>
     */
    private function packRound(array $accounts, ?string $support, ?string $capNotice = null): array
    {
        // บับเบิลแจ้งเพดาน + support แยกกันเป็นบับเบิลของตัวเองทั้งคู่ — หักออกจากงบบัญชีตั้งแต่คำนวณ
        // (ก่อนหน้านี้หักแค่ support ทำให้ push ได้ 6 บับเบิลแล้ว assertFitsSinglePush throw ทั้งงาน)
        $extras = array_values(array_filter([$capNotice, $support], fn ($t) => $t !== null));
        $maxBubbles = 5 - count($extras);

        $fewestFitting = null;
        for ($groups = 1; $groups <= $maxBubbles; $groups++) {
            $bubbles = $this->balancedDivide($accounts, $groups);
            if ($capNotice !== null) {
                $bubbles[] = $capNotice;
            }
            if (! $this->anyBubbleTooLong($bubbles)) {
                $fewestFitting = $bubbles;

                break;
            }
        }

        if ($fewestFitting !== null) {
            if ($support !== null) {
                $fewestFitting[] = $support;
            }

            return $fewestFitting;
        }

        // เกินเพดานไปแล้ว — คืนการแบ่งที่งบสูงสุด เพื่อให้ assertFitsSinglePush throw เอง (fail-safe เหมือนเดิม)
        $bubbles = $this->balancedDivide($accounts, $maxBubbles);
        if ($capNotice !== null) {
            $bubbles[] = $capNotice;
        }
        if ($support !== null) {
            $bubbles[] = $support;
        }

        return $bubbles;
    }

    /**
     * แบ่งบัญชีเรียงต่อกันเป็น $groups ก้อนแบบสมดุลตามจำนวน (ก้อนแรกๆ ได้ +1 ถ้าหารไม่ลงตัว) คั่นด้วย ACCOUNT_DIVIDER
     *
     * @param  array<int, string>  $accounts
     * @return array<int, string>
     */
    private function balancedDivide(array $accounts, int $groups): array
    {
        $accounts = array_values($accounts);
        $count = count($accounts);
        $base = intdiv($count, $groups);
        $rem = $count % $groups;
        $bubbles = [];
        $offset = 0;
        for ($g = 0; $g < $groups; $g++) {
            $size = $base + ($g < $rem ? 1 : 0);
            $bubbles[] = implode(self::ACCOUNT_DIVIDER, array_slice($accounts, $offset, $size));
            $offset += $size;
        }

        return $bubbles;
    }

    /** มี bubble ไหนยาวเกิน limit ของ LINE ไหม (ใช้ตัดสิน throw ก่อนส่ง) */
    private function anyBubbleTooLong(array $messages, int $limit = 5000): bool
    {
        foreach ($messages as $message) {
            if (mb_strlen($message) > $limit) {
                return true;
            }
        }

        return false;
    }

    /**
     * บันทึกสิ่งที่ส่งเข้าประวัติแชท (บอท/หน้าเว็บเห็นว่าส่งอะไรไปแล้ว) — best effort
     * เก็บแค่ placeholder (ชื่อสินค้า + #stock_item_id) ห้ามเก็บ credential ดิบเด็ดขาด:
     * content ถูกดึงกลับเข้า LLM context (ส่งขึ้น OpenRouter) + surface บนหน้าเว็บแชท
     */
    private function recordConversationMessage(AccountDelivery $delivery): void
    {
        $lines = [];
        foreach ($delivery->items()->where('status', AccountDeliveryItem::ST_DELIVERED)->get() as $item) {
            $lines[] = $item->kind === AccountDeliveryItem::KIND_SUPPORT_LINK
                ? "✅ ส่งลิงก์ Support {$item->product_name} แล้ว"
                : "✅ ส่งบัญชี {$item->product_name} แล้ว (#{$item->stock_item_id})";
        }
        if ($lines === []) {
            return;
        }

        // ทำซ้ำบนการ์ดถึงลูกค้าแล้ว เข้าประวัติแชทด้วย (บอทจะได้บอกลูกค้าได้ตรงกันว่าขาดไปเท่าไร)
        if (($capNotice = $this->capNotice($delivery)) !== null) {
            $lines[] = $capNotice;
        }

        try {
            $delivery->conversation?->messages()->create([
                'sender' => 'bot',
                'type' => 'text',
                'content' => implode("\n", $lines),
                'metadata' => [
                    'account_delivery' => true,
                    'delivery_id' => $delivery->id,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Delivery: failed to record conversation message', [
                'delivery_id' => $delivery->id, 'exception' => $e::class,
            ]);
        }
    }
}
