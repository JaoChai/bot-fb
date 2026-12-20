<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ช่วง "วันหยุดทีมงาน" ต่อบอท — วันหยุดชนะเวลาทำการรายสัปดาห์และสวิตช์ response_hours_enabled
 * วันที่รวมขอบทั้งสองวัน (start_date และ end_date นับเป็นวันหยุดทั้งวัน) ตามโซนเวลาของบอท
 * message เป็น null (หรือค่าว่าง) = โหมดเงียบ: หยุดตอบ AI แต่ไม่ส่งข้อความให้ลูกค้า
 */
class BotHoliday extends Model
{
    protected $fillable = [
        'bot_id',
        'name',
        'start_date',
        'end_date',
        'message',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    public function bot(): BelongsTo
    {
        return $this->belongsTo(Bot::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(BotHolidayNotification::class);
    }

    /** ช่วงวันหยุดที่ครอบคลุมวันที่ $ymd (Y-m-d ตามโซนเวลาของบอท) */
    public function scopeCoveringDate(Builder $query, string $ymd): Builder
    {
        return $query->where('start_date', '<=', $ymd)->where('end_date', '>=', $ymd);
    }
}
