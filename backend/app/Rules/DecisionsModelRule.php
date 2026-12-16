<?php

namespace App\Rules;

use App\Services\ModelCapabilityService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Decisions-family model validation.
 *
 * mustBeDecisions = true  → the field accepts ONLY decisions-type models
 *                           (Support Router, e.g. gpt-6-luna-decisions,
 *                           google/gemini-decision-2, ~google/gemini-decision-latest).
 * mustBeDecisions = false → the field rejects decisions-type models because they
 *                           cannot answer chats or generate text/JSON
 *                           (primary_chat_model, fallback_chat_model, utility_model).
 */
class DecisionsModelRule implements ValidationRule
{
    public function __construct(private readonly bool $mustBeDecisions) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return; // Nullability is handled by separate rules.
        }

        $isDecisions = app(ModelCapabilityService::class)->isDecisionsModel((string) $value);

        if ($this->mustBeDecisions && ! $isDecisions) {
            $fail('ช่องนี้ต้องเป็นโมเดลประเภท Decisions เท่านั้น (เช่น gpt-6-luna-decisions หรือ gemini-decision-2)');
        }

        if (! $this->mustBeDecisions && $isDecisions) {
            $fail('โมเดลประเภท Decisions ใช้ตอบแชทไม่ได้ ใช้ได้เฉพาะช่องคัดแยกส่ง Support');
        }
    }
}
