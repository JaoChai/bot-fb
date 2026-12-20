<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate ช่วง "วันหยุดทีมงาน" — name/message ว่างหรือช่องว่างล้วน normalize เป็น null (โหมดเงียบ)
 * Authorization ทำใน controller ผ่าน BotPolicy::update (เจ้าของบอทเท่านั้น)
 */
class BotHolidayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => $this->normalizeNullableText($this->input('name')),
            'message' => $this->normalizeNullableText($this->input('message')),
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:120'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'message' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
