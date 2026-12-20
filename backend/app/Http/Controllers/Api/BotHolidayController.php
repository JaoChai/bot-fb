<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BotHolidayRequest;
use App\Http\Resources\BotHolidayResource;
use App\Models\Bot;
use App\Models\BotHoliday;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CRUD "วันหยุดทีมงาน" ต่อบอท — เจ้าของบอทเท่านั้น (BotPolicy::update)
 * ห้ามช่วงวันหยุดซ้อนกันในบอทเดียวกัน (คืน 422 ที่ field start_date) แต่บอทคนละตัวซ้อนกันได้
 * แก้ไขวันหยุดที่กำลัง active: คงแถว bot_holiday_notifications เดิมไว้ (ไม่ส่งซ้ำหาลูกค้าเดิม)
 */
class BotHolidayController extends Controller
{
    public function index(Bot $bot): AnonymousResourceCollection
    {
        $this->authorize('update', $bot);

        $holidays = $bot->holidays()->orderBy('start_date')->orderBy('id')->get();
        $timezone = $this->botTimezone($bot);

        return BotHolidayResource::collection($holidays)->additional([
            'meta' => [
                'timezone' => $timezone,
                'today' => now($timezone)->format('Y-m-d'),
            ],
        ]);
    }

    public function store(BotHolidayRequest $request, Bot $bot): JsonResponse
    {
        $this->authorize('update', $bot);

        $data = $this->validatedRange($request);

        $holiday = DB::transaction(function () use ($bot, $data) {
            Bot::whereKey($bot->id)->lockForUpdate()->first();
            $this->assertNoOverlap($bot, $data['start_date'], $data['end_date']);

            return $bot->holidays()->create($data);
        });

        return (new BotHolidayResource($holiday))->response()->setStatusCode(201);
    }

    public function update(BotHolidayRequest $request, Bot $bot, BotHoliday $holiday): BotHolidayResource
    {
        $this->authorize('update', $bot);
        abort_unless($holiday->bot_id === $bot->id, 404);

        $data = $this->validatedRange($request);

        $holiday = DB::transaction(function () use ($bot, $holiday, $data) {
            Bot::whereKey($bot->id)->lockForUpdate()->first();
            $this->assertNoOverlap($bot, $data['start_date'], $data['end_date'], $holiday->id);
            $holiday->update($data);

            return $holiday->refresh();
        });

        return new BotHolidayResource($holiday);
    }

    public function destroy(Bot $bot, BotHoliday $holiday): Response
    {
        $this->authorize('update', $bot);
        abort_unless($holiday->bot_id === $bot->id, 404);

        $holiday->delete();

        return response()->noContent();
    }

    /**
     * @return array{name: ?string, start_date: string, end_date: string, message: ?string}
     */
    private function validatedRange(BotHolidayRequest $request): array
    {
        $validated = $request->validated();

        return [
            'name' => $validated['name'] ?? null,
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'message' => $validated['message'] ?? null,
        ];
    }

    /** ทับซ้อน = start_date <= existing.end_date && end_date >= existing.start_date (ขอบวันแตะกันก็นับ) */
    private function assertNoOverlap(Bot $bot, string $startDate, string $endDate, ?int $exceptId = null): void
    {
        $query = $bot->holidays()
            ->where('start_date', '<=', $endDate)
            ->where('end_date', '>=', $startDate);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'start_date' => ['ช่วงวันที่นี้ทับซ้อนกับวันหยุดที่มีอยู่แล้ว'],
            ]);
        }
    }

    private function botTimezone(Bot $bot): string
    {
        $timezone = $bot->settings?->response_hours_timezone;

        if (is_string($timezone) && $timezone !== ''
            && in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            return $timezone;
        }

        return 'Asia/Bangkok';
    }
}
