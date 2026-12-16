import type { AvailableModel } from '@/types/api';

// Mirrors the backend ModelCapabilityService fallback: Luna Decisions (the
// "-decisions" suffix) plus the Gemini Decision family (google/gemini-decision-2
// and the ~google/gemini-decision-latest alias). Used when no model catalog is
// available to check the is_decisions_model flag.
const DECISIONS_MODEL_PATTERN = /(?:-decisions$|(?:^|\/)gemini-decision(?:-|$))/i;

export function isDecisionsModelId(value: string, models?: AvailableModel[]): boolean {
  if (models) {
    const match = models.find((model) => model.model_id === value);
    if (match) return match.is_decisions_model === true;
  }
  return DECISIONS_MODEL_PATTERN.test(value);
}
