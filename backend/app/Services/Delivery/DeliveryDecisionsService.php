<?php

namespace App\Services\Delivery;

use App\Models\AccountDelivery;
use App\Models\Message;
use App\Services\ModelCapabilityService;
use App\Services\OpenRouterCredentials;
use App\Support\FollowUpRedactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ด่าน Decision ของระบบส่งของแทนคน — Veto-Only (แผน §1.2 ค)
 *
 * สัญญา:
 * - POST เดียวต่อครั้ง ไป config('services.openrouter.decisions_url') แบบ Bearer,
 *   connect timeout + total timeout จาก config('delivery.auto_send.*') — ไม่มี retry
 * - fail-closed ทุกทาง: key/url/model ไม่พร้อม, บริบทแชทมีข้อมูลลับ, connection/timeout,
 *   HTTP != 2xx, JSON/คะแนนเพี้ยน, refusal, คะแนนไม่ผ่านเกณฑ์ → approved=false + reason
 * - ส่งออกเฉพาะยอด รายการ (ชื่อ+จำนวน) และแชท 10 บรรทัดที่ผ่าน FollowUpRedactor —
 *   ห้ามมี detail/stock_item_id/รูปสลิป/raw_response/เบอร์/อีเมล/URL
 * - log ล้มเหลว: warning เดียวต่อครั้ง มีแค่ delivery_id + reason (ไม่มีเนื้อหาแชท/payload)
 */
class DeliveryDecisionsService
{
    public const REASON_OK = 'ok';

    public const REASON_NOT_CONFIGURED = 'decision_not_configured';

    public const REASON_UNSAFE_CONTEXT = 'decision_unsafe_context';

    public const REASON_CONNECTION = 'decision_connection';

    public const REASON_HTTP_ERROR = 'decision_http_error';

    public const REASON_INVALID_RESPONSE = 'decision_invalid_response';

    public const REASON_LOW_MATCH = 'decision_low_match';

    public const REASON_RISK_FLAG = 'decision_risk_flag';

    public const REASON_AMBIGUOUS = 'decision_ambiguous';

    /**
     * ป้ายเหตุผลภาษาไทยสั้น ๆ บนการ์ด Telegram (จุดแก้ 6 ของใบสั่ง: ห้ามแสดงรหัสเหตุผล)
     * — ตารางเดียวกับที่เทสต์และ ProcessAutoDelivery ใช้ร่วมกัน
     */
    private const LABELS = [
        self::REASON_OK => '',
        self::REASON_NOT_CONFIGURED => 'ยังไม่พร้อมตรวจอัตโนมัติ — ให้คนกดส่ง',
        self::REASON_UNSAFE_CONTEXT => 'แชทมีข้อมูลอ่อนไหว — ให้คนเช็คก่อนส่ง',
        self::REASON_CONNECTION => 'ระบบตรวจอัตโนมัติเชื่อมต่อไม่ได้ — ให้คนกดส่ง',
        self::REASON_HTTP_ERROR => 'ระบบตรวจอัตโนมัติตอบสนองผิดพลาด — ให้คนกดส่ง',
        self::REASON_INVALID_RESPONSE => 'ระบบตรวจอัตโนมัติตอบกลับไม่ถูกต้อง — ให้คนกดส่ง',
        self::REASON_LOW_MATCH => 'ระบบไม่มั่นใจว่าออเดอร์ตรงกับแชท — ให้คนเช็คก่อนส่ง',
        self::REASON_RISK_FLAG => 'พบบทสนทนาที่น่าสงสัย — ให้คนเช็คก่อนส่ง',
        self::REASON_AMBIGUOUS => 'มีหลายออเดอร์สับสนกัน — ให้คนเช็คก่อนส่ง',
    ];

    /** ป้ายภาษาไทยของเหตุผลใด ๆ — เหตุผลที่ไม่รู้จักได้ป้ายกลาง (ไม่รักรหัส) */
    public static function labelFor(string $reason): string
    {
        return self::LABELS[$reason] ?? 'ระบบไม่มั่นใจ — ให้คนเช็คก่อนส่ง';
    }

    private const QUESTION_MATCH = 'order_matches_chat';

    private const QUESTION_RISK = 'has_anomaly_or_hold_signal';

    private const QUESTION_AMBIGUOUS = 'multiple_orders_ambiguous';

    private const SHOP = 'Thai LINE shop selling Facebook ad accounts and pages. EasySlip already verified bank transfer to the shop account matching the summary total. Decide if safe to auto-deliver now.';

    private float $startedAt = 0.0;

    public function __construct(
        private readonly OpenRouterCredentials $credentials,
        private readonly ModelCapabilityService $capabilities,
    ) {}

    /**
     * @return array{approved: bool, reason: string, scores: array{match: ?float, risk: ?float, ambiguous: ?float}, model: ?string, latency_ms: int}
     */
    public function evaluate(AccountDelivery $delivery): array
    {
        // 1) บริบทแชทต้องปลอดภัยก่อนยิง — มีข้อมูลลับในแชท = หยุดทันที ไม่เรียก HTTP
        $lines = $this->contextLines($delivery);
        if ($lines === null) {
            return $this->fail($delivery->id, self::REASON_UNSAFE_CONTEXT, null, null, 0);
        }

        // 2) การตั้งค่าต้องพร้อม — key/url/โมเดล ไม่ใช่ Decisions = ไม่ยิง
        $model = trim((string) config('delivery.auto_send.decisions_model', 'google/gemini-decision-2'));
        $url = trim((string) config('services.openrouter.decisions_url', ''));
        if (! $this->credentials->isConfigured() || $url === '' || $model === ''
            || ! $this->capabilities->isDecisionsModel($model, configOnly: true)) {
            return $this->fail($delivery->id, self::REASON_NOT_CONFIGURED, null, null, 0);
        }

        // 3) POST เดียว — ไม่มี retry (งานที่ตายกลางทางต้องมีการ์ดแจ้งคนเสมอ)
        $this->startedAt = microtime(true);
        try {
            $response = Http::withHeaders($this->credentials->authHeaders())
                ->connectTimeout((int) config('delivery.auto_send.connect_timeout_seconds', 3))
                ->timeout((int) config('delivery.auto_send.timeout_seconds', 8))
                ->post($url, $this->body($delivery, $lines, $model));
        } catch (ConnectionException) {
            return $this->fail($delivery->id, self::REASON_CONNECTION, null, $model);
        }

        $latencyMs = (int) round((microtime(true) - $this->startedAt) * 1000);

        if (! $response->successful()) {
            return $this->fail($delivery->id, self::REASON_HTTP_ERROR, null, $model, $latencyMs);
        }

        $scores = $this->parseAnswers($response->json());
        if ($scores === null) {
            return $this->fail($delivery->id, self::REASON_INVALID_RESPONSE, null, $model, $latencyMs);
        }

        // 4) เกณฑ์คะแนน (Strict — ไม่ clamp ไม่ default): match >= 0.85, risk < 0.25, ambiguous < 0.25
        $minMatch = (float) config('delivery.auto_send.min_match_score', 0.85);
        $maxRisk = (float) config('delivery.auto_send.max_risk_score', 0.25);
        $maxAmbiguous = (float) config('delivery.auto_send.max_ambiguous_score', 0.25);

        if ($scores['match'] < $minMatch) {
            return $this->result(false, self::REASON_LOW_MATCH, $scores, $model, $latencyMs);
        }
        if ($scores['risk'] >= $maxRisk) {
            return $this->result(false, self::REASON_RISK_FLAG, $scores, $model, $latencyMs);
        }
        if ($scores['ambiguous'] >= $maxAmbiguous) {
            return $this->result(false, self::REASON_AMBIGUOUS, $scores, $model, $latencyMs);
        }

        return $this->result(true, self::REASON_OK, $scores, $model, $latencyMs);
    }

    /**
     * บริบทแชตสำหรับโมเดล: ข้อความข้อความล่าสุด (user/bot) หลังจุดล้างบริบท
     * ผ่าน FollowUpRedactor::snapshot แล้วผ่าน egress guard ซ้ำทุกบรรทัด
     * คืน null = ไม่ปลอดภัย/ไม่มีบริบท → ผู้เรียกต้องหยุดก่อนยิง
     *
     * @return list<string>|null
     */
    private function contextLines(AccountDelivery $delivery): ?array
    {
        $conversation = $delivery->conversation;
        if ($conversation === null) {
            return null;
        }

        $messages = Message::where('conversation_id', $conversation->id)
            ->whereIn('sender', ['user', 'bot'])
            ->where('type', 'text')
            ->when($conversation->context_cleared_at, fn ($q, $at) => $q->where('created_at', '>', $at))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(FollowUpRedactor::MAX_LINES)
            ->get()->reverse();

        $rows = $messages->map(fn (Message $m) => [
            'sender' => (string) $m->sender,
            'type' => (string) $m->type,
            'content' => $m->content,
        ])->values()->all();

        $lines = FollowUpRedactor::snapshot($rows);
        if ($lines === null || $lines === []) {
            return null;
        }

        // egress guard ซ้ำ (แบบเดียวกับ FollowUpDecisionsService::contextProblem)
        foreach ($lines as $line) {
            if (! is_string($line) || FollowUpRedactor::containsAccountData($line)
                || FollowUpRedactor::redact($line) !== $line) {
                return null;
            }
        }

        // จุดแก้ 2 ของใบสั่ง: ตัดเลขสต็อกออกเฉพาะ payload — ข้อความจาก
        // recordConversationMessage ("✅ ส่งบัญชี ... แล้ว (#เลข)") เข้าสู่ประวัติแชทของ
        // ลูกค้าที่เคยซื้อ เลขไม่มีประโยชน์ต่อโมเดลและผิดเกณฑ์ข้อ 8 เดิม
        // ห้ามแก้ข้อความในแชทเองและห้ามแก้ FollowUpRedactor (ระบบตามลูกค้าใช้ร่วม)
        return array_map(
            fn (string $line): string => preg_replace('/\(#\d+\)/u', '', $line) ?? $line,
            $lines,
        );
    }

    /**
     * ตัวเนื้อที่ส่งออก — ข้อมูลการจ่ายแบบปิดบังแล้วเท่านั้น (แผน §1.2 ค)
     *
     * @param  list<string>  $lines
     */
    private function body(AccountDelivery $delivery, array $lines, string $model): array
    {
        $slip = $delivery->slipVerification;

        $items = $delivery->items->groupBy('product_name')->map(
            fn ($group, $name) => ['product' => (string) $name, 'qty' => (int) $group->sum('qty')]
        )->values()->all();

        return [
            'model' => $model,
            'state' => [
                'shop' => self::SHOP,
                'payment_facts' => [
                    'slip_amount' => $slip?->amount !== null ? (float) $slip->amount : null,
                    'order_source' => 'summary',
                    'items_reserved' => $items,
                    'minutes_since_summary' => $slip?->created_at !== null
                        ? (int) $slip->created_at->diffInMinutes(now())
                        : null,
                ],
                'recent_conversation' => $lines,
            ],
            'questions' => self::questions(),
        ];
    }

    /**
     * สามคำถามแบบ noul ใน 1 request — อ่านค่าจาก answers.<key>.noul
     * (ไม่ใช้ top-level confidence แทน probability ตามคำเตือนในเอกสาร OpenRouter)
     *
     * @return array<string, array<string, mixed>>
     */
    private static function questions(): array
    {
        return [
            self::QUESTION_MATCH => [
                'type' => 'noul',
                'instructions' => 'Based on recent_conversation and payment_facts, did the customer clearly agree to buy the exact products and quantities listed in items_reserved for the paid slip_amount, with no contradiction?',
                'criteria' => [
                    'true' => 'Yes, clear and exact match',
                    'false' => 'No, unclear, changed, or contradicted',
                ],
            ],
            self::QUESTION_RISK => [
                'type' => 'noul',
                'instructions' => 'Is there any red flag or reason a human should check before sending accounts: customer asked to change, cancel, split, or delay the order; complained about an earlier order or claim/replacement; paid partially or for something else; or expressed confusion?',
                'criteria' => [
                    'true' => 'Yes, human should check',
                    'false' => 'No red flags',
                ],
            ],
            self::QUESTION_AMBIGUOUS => [
                'type' => 'noul',
                'instructions' => 'Are there multiple competing unpaid order summaries or prices discussed recently such that it is ambiguous which order this payment is for?',
                'criteria' => [
                    'true' => 'Yes, ambiguous which order',
                    'false' => 'No, single clear order',
                ],
            ],
        ];
    }

    /**
     * ตรวจคำตอบ: ทุกข้อต้องเป็นเลข JSON จริง (int/float—not string/bool/null) ใน [0,1]
     * และไม่ใช่ refusal — อย่างอื่นคืน null (fail-closed, ไม่ clamp ไม่ default)
     *
     * @return array{match: float, risk: float, ambiguous: float}|null
     */
    private function parseAnswers(mixed $data): ?array
    {
        $answers = is_array($data) ? ($data['answers'] ?? null) : null;
        if (! is_array($answers)) {
            return null;
        }

        $scores = [];
        foreach ([self::QUESTION_MATCH => 'match', self::QUESTION_RISK => 'risk', self::QUESTION_AMBIGUOUS => 'ambiguous'] as $key => $slot) {
            $ans = $answers[$key] ?? null;
            if (! is_array($ans) || ($ans['type'] ?? null) === 'refusal') {
                return null;
            }
            $noul = $ans['noul'] ?? null;
            if (! (is_int($noul) || is_float($noul)) || $noul < 0 || $noul > 1) {
                return null;
            }
            $scores[$slot] = (float) $noul;
        }

        return $scores;
    }

    /**
     * @param  array{match: float, risk: float, ambiguous: float}|null  $scores
     */
    private function result(bool $approved, string $reason, ?array $scores, ?string $model, int $latencyMs): array
    {
        return [
            'approved' => $approved,
            'reason' => $reason,
            'scores' => [
                'match' => $scores['match'] ?? null,
                'risk' => $scores['risk'] ?? null,
                'ambiguous' => $scores['ambiguous'] ?? null,
            ],
            'model' => $model,
            'latency_ms' => $latencyMs,
        ];
    }

    /**
     * @param  array{match: float, risk: float, ambiguous: float}|null  $scores
     */
    private function fail(int $deliveryId, string $reason, ?array $scores, ?string $model, int $latencyMs = 0): array
    {
        // warning เดียว มีแค่ delivery_id + reason — ไม่มีเนื้อหาแชท/payload/key หลุดเข้า log
        Log::warning('Delivery: decisions call failed', [
            'delivery_id' => $deliveryId,
            'reason' => $reason,
        ]);

        return $this->result(false, $reason, $scores, $model, $latencyMs);
    }
}
