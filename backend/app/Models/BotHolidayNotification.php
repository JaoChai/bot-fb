<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * แถวกันส่งข้อความวันหยุดซ้ำ — 1 คน 1 ช่องทาง 1 ช่วงวันหยุด ส่งได้ครั้งเดียว
 * เขียนผ่าน insertOrIgnore (atomic ด้วย unique constraint) ไม่ใช่ exists + insert
 * ส่ง LINE ล้มเหลวจะลบแถวนี้คืนเพื่อให้ข้อความถัดไปของลูกค้าลองส่งใหม่ได้
 */
class BotHolidayNotification extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'bot_holiday_id',
        'bot_id',
        'channel_type',
        'external_customer_id',
        'conversation_id',
        'notified_at',
    ];

    protected $casts = [
        'notified_at' => 'datetime',
    ];

    public function botHoliday(): BelongsTo
    {
        return $this->belongsTo(BotHoliday::class);
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(Bot::class);
    }
}
