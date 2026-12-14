import { useState } from 'react';
import { useParams, useSearchParams } from 'react-router';
import { useConnection } from '@/hooks/useConnections';
import { FALLBACK_DECISIONS_MODEL } from '@/hooks/useDecisionsModels';
import type { ReasoningEffort, SupportRouterMode } from '@/types/api';

export interface ConnectionFormData {
  enabled: boolean;
  connection_name: string;
  platform: 'line' | 'facebook' | 'testing' | 'telegram';
  primary_chat_model: string;
  fallback_chat_model: string;
  utility_model: string;
  reasoning_effort: ReasoningEffort;
  support_router_mode: SupportRouterMode;
  support_router_model: string;
  support_handover_message: string;
  line_channel_secret: string;
  line_channel_access_token: string;
  telegram_bot_token: string;
  auto_handover: boolean;
  auto_delivery_enabled: boolean;
}

// Pre-filled only when the loaded bot has no saved handover message yet —
// it is the default for new values, never a replacement for a saved value.
export const DEFAULT_HANDOVER_MESSAGE =
  'รับทราบครับ\n\nเรื่องนี้ต้องให้ทีม Technical Support ช่วยดูโดยเฉพาะครับ รบกวนแคปรูปส่งให้ทีมงานได้เลยนะครับ ทีมงานจะช่วยดูให้ครับ';

const DEFAULT_FORM_DATA: ConnectionFormData = {
  enabled: true,
  connection_name: '',
  platform: 'testing',
  primary_chat_model: 'google/gemini-2.5-flash-preview',
  fallback_chat_model: 'google/gemini-2.0-flash-001',
  utility_model: '',
  reasoning_effort: 'medium',
  support_router_mode: 'off',
  support_router_model: '',
  support_handover_message: '',
  line_channel_secret: '',
  line_channel_access_token: '',
  telegram_bot_token: '',
  auto_handover: false,
  auto_delivery_enabled: false,
};

export function useConnectionForm() {
  const { botId } = useParams();
  const [searchParams] = useSearchParams();

  const isEditMode = !!botId;
  const botIdNumber = botId ? parseInt(botId, 10) : null;
  const platformFromUrl = searchParams.get('platform') as ConnectionFormData['platform'] | null;

  const { data: existingBot, isLoading: isLoadingBot, error: botError } = useConnection(botIdNumber);

  const [formData, setFormData] = useState<ConnectionFormData>({
    ...DEFAULT_FORM_DATA,
    platform: platformFromUrl || 'testing',
  });

  // Populate form when existing bot data is loaded.
  // Track the previous `existingBot` reference in state and compare during
  // render (React's recommended pattern for adjusting state on a changing
  // value) instead of syncing via an effect, which would cascade an extra render.
  const [prevExistingBot, setPrevExistingBot] = useState<typeof existingBot>(undefined);
  if (existingBot !== prevExistingBot) {
    setPrevExistingBot(existingBot);
    if (existingBot) {
      setFormData({
        enabled: existingBot.status === 'active',
        connection_name: existingBot.name,
        platform: existingBot.channel_type,
        primary_chat_model: existingBot.primary_chat_model || DEFAULT_FORM_DATA.primary_chat_model,
        fallback_chat_model: existingBot.fallback_chat_model || DEFAULT_FORM_DATA.fallback_chat_model,
        utility_model: existingBot.utility_model || '',
        reasoning_effort: existingBot.reasoning_effort || 'medium',
        support_router_mode: existingBot.support_router_mode || 'off',
        // Bot saved before round-2 fix: mode on but no model → persist the
        // Luna default now, so the select never displays a value the form
        // doesn't hold (review round 2 blocker: display/saved divergence).
        support_router_model:
          existingBot.support_router_model ||
          (existingBot.support_router_mode && existingBot.support_router_mode !== 'off'
            ? FALLBACK_DECISIONS_MODEL.model_id
            : ''),
        support_handover_message: existingBot.support_handover_message || DEFAULT_HANDOVER_MESSAGE,
        line_channel_secret: '',
        line_channel_access_token: '',
        telegram_bot_token: '',
        auto_handover: existingBot.auto_handover || false,
        auto_delivery_enabled: existingBot.auto_delivery_enabled || false,
      });
    }
  }

  const handleChange = <K extends keyof ConnectionFormData>(
    field: K,
    value: ConnectionFormData[K]
  ) => {
    setFormData((prev) => ({ ...prev, [field]: value }));
  };

  return {
    formData,
    handleChange,
    existingBot,
    isLoadingBot,
    isEditMode,
    botIdNumber,
    botError,
  };
}
