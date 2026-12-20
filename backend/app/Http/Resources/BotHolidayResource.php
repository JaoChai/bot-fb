<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource ของช่วง "วันหยุดทีมงาน" — status คำนวณจากวันนี้ตามโซนเวลาของบอท
 * (upcoming = ยังไม่ถึง, active = กำลังหยุด, past = พ้นไปแล้ว)
 */
class BotHolidayResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $timezone = $this->botTimezone();
        $today = now($timezone)->format('Y-m-d');
        $start = $this->start_date->format('Y-m-d');
        $end = $this->end_date->format('Y-m-d');

        $status = match (true) {
            $today < $start => 'upcoming',
            $today > $end => 'past',
            default => 'active',
        };

        return [
            'id' => $this->id,
            'bot_id' => $this->bot_id,
            'name' => $this->name,
            'start_date' => $start,
            'end_date' => $end,
            'message' => $this->message,
            'status' => $status,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    private function botTimezone(): string
    {
        $timezone = $this->bot?->settings?->response_hours_timezone;

        if (is_string($timezone) && $timezone !== ''
            && in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            return $timezone;
        }

        return 'Asia/Bangkok';
    }
}
