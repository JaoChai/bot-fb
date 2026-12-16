import { useQuery } from '@tanstack/react-query';
import { apiGet } from '@/lib/api';
import { queryKeys } from '@/lib/query';
import type { ApiResponse, AvailableModel } from '@/types/api';

// Built-in one-click option so the Luna Decisions model is always selectable,
// even when GET /models is unreachable or returns no decisions models.
// It also stays the default value of an empty support_router_model until the
// owner switches the bot to Gemini (Gate 3).
export const FALLBACK_DECISIONS_MODEL: AvailableModel = {
  model_id: 'openai/gpt-6-luna-decisions',
  name: 'GPT-6 Luna Decisions',
  provider: 'openai',
  description: 'Decisions API only: returns probabilities for classification/routing.',
  supports_vision: true,
  supports_reasoning: false,
  is_decisions_model: true,
  context_length: 1050000,
  max_output_tokens: 0,
  pricing_prompt: 0.1,
  pricing_completion: 0,
  source: 'config',
};

// Gemini Decision models (phase 1): the pinned google/gemini-decision-2 and
// its ~latest alias. Same catalog values as backend config/llm-models.php.
export const GEMINI_DECISION_MODEL: AvailableModel = {
  model_id: 'google/gemini-decision-2',
  name: 'Gemini Decision 2',
  provider: 'google',
  description: 'Decisions API only: returns probabilities for classification/routing.',
  supports_vision: true,
  supports_reasoning: false,
  is_decisions_model: true,
  context_length: 262144,
  max_output_tokens: 0,
  pricing_prompt: 0.1,
  pricing_completion: 0,
  source: 'config',
};

export const GEMINI_DECISION_LATEST_MODEL: AvailableModel = {
  model_id: '~google/gemini-decision-latest',
  name: 'Gemini Decision (latest)',
  provider: 'google',
  description: 'Alias that always points at the newest Gemini Decision model.',
  supports_vision: true,
  supports_reasoning: false,
  is_decisions_model: true,
  context_length: 262144,
  max_output_tokens: 0,
  pricing_prompt: 0.1,
  pricing_completion: 0,
  source: 'config',
};

// Shown when GET /models?type=decisions fails or returns nothing, so every
// Decisions model stays selectable (Review Focus 3).
export const FALLBACK_DECISIONS_MODELS: AvailableModel[] = [
  FALLBACK_DECISIONS_MODEL,
  GEMINI_DECISION_MODEL,
  GEMINI_DECISION_LATEST_MODEL,
];

// Decisions-type models (the ones the Support Router is allowed to use) from
// GET /models?type=decisions, with the built-in list as fallback.
export function useDecisionsModels() {
  return useQuery({
    queryKey: queryKeys.models.decisions(),
    queryFn: async () => {
      try {
        const response = await apiGet<ApiResponse<AvailableModel[]>>('/models?type=decisions');
        const models = Array.isArray(response.data) ? response.data : [];
        const decisionsModels = models.filter((model) => model.is_decisions_model === true);
        if (decisionsModels.length > 0) return decisionsModels;
      } catch {
        // API unreachable — fall through to the built-in list below.
      }
      return FALLBACK_DECISIONS_MODELS;
    },
  });
}
