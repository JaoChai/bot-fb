<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountDelivery extends Model
{
    public const STATUS_RESERVING = 'reserving';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_DELIVERING = 'delivering';

    /** ผล push กำกวม (หมดเวลา/หลุดการเชื่อมต่อ ไม่รู้ว่าของถึงลูกค้าหรือยัง) — ห้าม cancel คืน stock, กดส่งใหม่ได้ */
    public const STATUS_DELIVERY_UNKNOWN = 'delivery_unknown';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CANCELED = 'canceled';

    public const STATUS_FAILED = 'failed';

    // ผลตัดสินส่งแทนคนล่าสุดของงานนี้ (audit) — null = ยังไม่ได้ตัดสิน/โหมด off
    public const DECISION_AUTO_SENT = 'auto_sent';

    public const DECISION_WOULD_SEND = 'would_send';

    public const DECISION_HOLD = 'hold';

    public const DECISION_AUTO_FAILED = 'auto_failed';

    public const DECISION_AUTO_UNKNOWN = 'auto_unknown';

    protected $fillable = [
        'bot_id', 'conversation_id', 'slip_verification_id', 'status',
        'amount', 'confirmed_by', 'delivered_at', 'last_reminded_at', 'card_message_id',
        'chosen_set_size',
        'auto_send_decision', 'auto_send_reason', 'auto_send_scores', 'auto_send_model', 'auto_send_latency_ms',
    ];

    protected $casts = [
        'amount' => 'float',
        'delivered_at' => 'datetime',
        'last_reminded_at' => 'datetime',
        'chosen_set_size' => 'integer',
        'auto_send_scores' => 'array',
        'auto_send_latency_ms' => 'integer',
    ];

    public function bot(): BelongsTo
    {
        return $this->belongsTo(Bot::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function slipVerification(): BelongsTo
    {
        return $this->belongsTo(SlipVerification::class, 'slip_verification_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountDeliveryItem::class)->orderBy('id');
    }
}
