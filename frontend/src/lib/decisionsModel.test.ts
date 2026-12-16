import { describe, it, expect } from 'vitest';
import { isDecisionsModelId } from './decisionsModel';
import type { AvailableModel } from '@/types/api';

function model(id: string, isDecisions?: boolean): AvailableModel {
  return {
    model_id: id,
    name: id,
    provider: 'test',
    description: '',
    supports_vision: false,
    supports_reasoning: false,
    is_decisions_model: isDecisions,
    context_length: 1000,
    max_output_tokens: 0,
    pricing_prompt: 0,
    pricing_completion: 0,
    source: 'config',
  };
}

describe('isDecisionsModelId', () => {
  it('accepts the three known decisions models without a catalog', () => {
    expect(isDecisionsModelId('openai/gpt-6-luna-decisions')).toBe(true);
    expect(isDecisionsModelId('google/gemini-decision-2')).toBe(true);
    expect(isDecisionsModelId('~google/gemini-decision-latest')).toBe(true);
  });

  it('rejects normal chat models and lookalikes', () => {
    expect(isDecisionsModelId('~openai/gpt-luna-latest')).toBe(false);
    expect(isDecisionsModelId('google/gemini-2.0-flash-001')).toBe(false);
    expect(isDecisionsModelId('anthropic/claude-haiku-5.5')).toBe(false);
    expect(isDecisionsModelId('')).toBe(false);
  });

  it('uses the catalog flag when the value is found in the provided models', () => {
    const catalog = [model('custom/flagged-decisions', true), model('custom/plain-chat', false)];

    expect(isDecisionsModelId('custom/flagged-decisions', catalog)).toBe(true);
    expect(isDecisionsModelId('custom/plain-chat', catalog)).toBe(false);
  });

  it('treats a catalog entry without the decisions flag as a chat model', () => {
    const catalog = [model('custom/unflagged')];

    expect(isDecisionsModelId('custom/unflagged', catalog)).toBe(false);
  });

  it('falls back to the pattern when the value is missing from the catalog', () => {
    const catalog = [model('custom/plain-chat', false)];

    expect(isDecisionsModelId('google/gemini-decision-2', catalog)).toBe(true);
    expect(isDecisionsModelId('~openai/gpt-luna-latest', catalog)).toBe(false);
  });
});
