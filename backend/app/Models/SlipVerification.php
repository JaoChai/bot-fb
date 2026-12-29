<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SlipVerification extends Model
{
    use HasFactory;

    protected $fillable = [
        'bot_id',
        'conversation_id',
        'message_id',
        'trans_ref',
        'amount',
        'receiver_account',
        'status',
        'raw_response',
        'order_source',
        'reconstructed',
    ];

    protected $casts = [
        'raw_response' => 'array',
        'reconstructed' => 'array',
        'amount' => 'float',
    ];

    public function bot(): BelongsTo
    {
        return $this->belongsTo(Bot::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * ข้อความสลิปที่ลูกค้าส่ง (รูป) — \`event_timestamp\` ของข้อความนี้คือเวลาเหตุการณ์ LINE
     * (มิลลิวินาที) คือเวลาที่ *ลูกค้าส่ง* สลิป ใช้ตัดสินความสดของงานในด่านอายุงาน G1b.
     * message_id เป็น FK แบบ onDelete('set null') — ข้อความถูก ลบแล้วแถวนี้ชี้=null ได้
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
