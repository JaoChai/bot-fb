import { render, screen } from '@testing-library/react';
import { describe, it, expect } from 'vitest';
import { ModelConfiguration } from './ModelSelector';

const DECISIONS_WARNING =
  'โมเดล Decisions ใช้ตอบแชทไม่ได้ — ใส่ได้เฉพาะช่องคัดแยกส่ง Support';

describe('ModelSelector decisions warning', () => {
  it('warns inline when a chat-model value ends with -decisions', () => {
    render(
      <ModelConfiguration
        primaryModel="openai/gpt-6-luna-decisions"
        fallbackModel="google/gemini-2.0-flash-001"
        utilityModel=""
        onPrimaryChange={() => {}}
        onFallbackChange={() => {}}
        onUtilityChange={() => {}}
      />
    );

    expect(screen.getByText(DECISIONS_WARNING)).toBeInTheDocument();
  });

  it.each([
    'google/gemini-decision-2',
    '~google/gemini-decision-latest',
  ])(
    'warns inline when the Gemini Decisions model %s is put in the primary chat field',
    (model) => {
      render(
        <ModelConfiguration
          primaryModel={model}
          fallbackModel=""
          utilityModel=""
          onPrimaryChange={() => {}}
          onFallbackChange={() => {}}
          onUtilityChange={() => {}}
        />
      );

      expect(screen.getByText(DECISIONS_WARNING)).toBeInTheDocument();
    }
  );

  it('warns inline when a decisions model is put in the fallback or utility field', () => {
    render(
      <ModelConfiguration
        primaryModel="~openai/gpt-luna-latest"
        fallbackModel="google/gemini-decision-2"
        utilityModel="~google/gemini-decision-latest"
        onPrimaryChange={() => {}}
        onFallbackChange={() => {}}
        onUtilityChange={() => {}}
      />
    );

    expect(screen.getAllByText(DECISIONS_WARNING)).toHaveLength(2);
  });

  it('shows no warning for normal chat models', () => {
    render(
      <ModelConfiguration
        primaryModel="openai/gpt-4o-mini"
        fallbackModel="google/gemini-2.0-flash-001"
        utilityModel=""
        onPrimaryChange={() => {}}
        onFallbackChange={() => {}}
        onUtilityChange={() => {}}
      />
    );

    expect(screen.queryByText(DECISIONS_WARNING)).not.toBeInTheDocument();
  });

  it('does not warn for Gemini chat models that are not decisions models', () => {
    render(
      <ModelConfiguration
        primaryModel="google/gemini-2.0-flash-001"
        fallbackModel="~deepseek/deepseek-flash-latest"
        utilityModel=""
        onPrimaryChange={() => {}}
        onFallbackChange={() => {}}
        onUtilityChange={() => {}}
      />
    );

    expect(screen.queryByText(DECISIONS_WARNING)).not.toBeInTheDocument();
  });
});
