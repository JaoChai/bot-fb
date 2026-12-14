import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { VipManagementPage } from './VipManagementPage';
import type { Bot, VipCustomer } from '@/types/api';

// Mutable harness state shared with the vi.mock factories; each test assigns
// fresh values BEFORE render.
const h = vi.hoisted(() => {
  const state: {
    botId: string | undefined;
    vips: VipCustomer[] | undefined;
    error: { status?: number; message?: string } | null;
  } = { botId: '26', vips: undefined, error: null };
  return { state };
});

vi.mock('react-router', async (importOriginal) => {
  const actual = await importOriginal<typeof import('react-router')>();
  return { ...actual, useParams: () => ({ botId: h.state.botId }) };
});

vi.mock('@/hooks/useVipCustomers', () => ({
  useVipCustomers: () => ({
    data: h.state.vips,
    isLoading: false,
    error: h.state.error,
  }),
  useRevokeVip: () => ({ mutate: vi.fn(), isPending: false }),
  usePromoteVip: () => ({ mutate: vi.fn(), isPending: false }),
}));

const mockBot: Bot = {
  id: 26,
  name: 'Bot ของฉัน',
  description: null,
  status: 'active',
  channel_type: 'testing',
  webhook_url: 'https://example.com/webhook',
  auto_handover: false,
  auto_delivery_enabled: false,
  primary_chat_model: 'google/gemini-2.5-flash-preview',
  fallback_chat_model: 'google/gemini-2.0-flash-001',
  utility_model: null,
  reasoning_effort: 'medium',
  support_router_mode: 'off',
  support_router_model: null,
  support_handover_message: null,
  system_prompt: null,
  llm_temperature: 0.7,
  llm_max_tokens: 2048,
  context_window: 20,
  kb_enabled: false,
  kb_relevance_threshold: 0.5,
  kb_max_results: 5,
  total_conversations: 0,
  total_messages: 0,
  last_active_at: null,
  created_at: '2026-01-01T00:00:00.000000Z',
  updated_at: '2026-01-01T00:00:00.000000Z',
};

vi.mock('@/hooks/useKnowledgeBase', () => ({
  useBots: () => ({
    data: { data: h.state.vips ? [mockBot] : [] },
    isLoading: false,
  }),
}));

vi.mock('sonner', () => ({
  toast: Object.assign(vi.fn(), { success: vi.fn(), error: vi.fn() }),
}));

const mockVip: VipCustomer = {
  customer_profile_id: 7,
  display_name: 'ลูกค้าวีไอพีทดสอบ',
  picture_url: null,
  channel_type: 'line',
  order_count: 5,
  total_amount: 1500,
  last_order_at: '2026-12-01T00:00:00.000000Z',
  note_content: '',
  note_source: 'vip_auto',
  bot_id: 26,
};

function renderPage() {
  return render(
    <MemoryRouter initialEntries={['/bots/26/vip']}>
      <VipManagementPage />
    </MemoryRouter>
  );
}

describe('VipManagementPage bot load permission errors', () => {
  it('shows the no-permission panel and hides the list for a 403 bot load', () => {
    h.state.vips = undefined;
    h.state.error = { status: 403, message: 'Unauthorized.' };
    renderPage();

    expect(screen.getByText('ไม่มีสิทธิ์เข้าถึงบอทนี้')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'กลับไปหน้ารายการบอท' })).toBeInTheDocument();
    // No table, no promote button, no raw error text
    expect(screen.queryByText('เพิ่ม VIP ด้วยตนเอง')).not.toBeInTheDocument();
    expect(screen.queryByText('รหัส #7')).not.toBeInTheDocument();
    expect(screen.queryByText(/\[object Object\]/)).not.toBeInTheDocument();
  });

  it('shows the not-found panel for a 404 bot load', () => {
    h.state.vips = undefined;
    h.state.error = { status: 404, message: 'Not found.' };
    renderPage();

    expect(screen.getByText('ไม่พบบอทนี้')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'กลับไปหน้ารายการบอท' })).toBeInTheDocument();
    expect(screen.queryByText('เพิ่ม VIP ด้วยตนเอง')).not.toBeInTheDocument();
  });

  it('keeps the VIP list visible for an own bot without a load error', () => {
    h.state.vips = [mockVip];
    h.state.error = null;
    renderPage();

    expect(screen.getByText('ลูกค้าวีไอพีทดสอบ')).toBeInTheDocument();
    expect(screen.getByText('รหัส #7')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'เพิ่ม VIP ด้วยตนเอง' })).toBeInTheDocument();
  });
});
