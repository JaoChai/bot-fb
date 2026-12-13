import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { SlipsPage } from './SlipsPage';

// Mutable harness state shared with the vi.mock factories; each test assigns
// fresh values BEFORE render.
const h = vi.hoisted(() => {
  const state: {
    data:
      | {
          slips: Array<{
            id: number;
            status: string;
            amount: number | null;
            customer_name: string | null;
            trans_ref: string | null;
            receiver_account: string | null;
            conversation_id: number | null;
            created_at: string;
          }>;
          meta: { summary: Record<string, number>; last_page: number };
        }
      | undefined;
    error: { status?: number; message?: string } | null;
    isLoading: boolean;
  } = { data: undefined, error: null, isLoading: false };
  return { state };
});

vi.mock('@/hooks/useSlips', () => ({
  useSlips: () => ({ data: h.state.data, isLoading: h.state.isLoading, error: h.state.error }),
}));

vi.mock('@/hooks/useKnowledgeBase', () => ({
  useBots: () => ({ data: { data: [] }, isLoading: false }),
}));

vi.mock('@/stores/chatStore', () => ({
  useChatStore: (selector: (s: { selectConversation: () => void }) => unknown) =>
    selector({ selectConversation: vi.fn() }),
}));

function renderPage() {
  return render(
    <MemoryRouter initialEntries={['/slips']}>
      <SlipsPage />
    </MemoryRouter>
  );
}

const emptyData = {
  slips: [],
  meta: { summary: {}, last_page: 1 },
};

describe('SlipsPage load errors', () => {
  it('shows a readable no-permission message instead of [object Object] for a 403 load', () => {
    h.state.data = undefined;
    h.state.error = { status: 403, message: 'This action is unauthorized.' };
    h.state.isLoading = false;
    renderPage();

    expect(screen.getByText('ไม่มีสิทธิ์เข้าถึงรายการสลิป')).toBeInTheDocument();
    expect(screen.queryByText(/\[object Object\]/)).not.toBeInTheDocument();
  });

  it('shows the API error message in Thai-readable form for other load errors', () => {
    h.state.data = undefined;
    h.state.error = { status: 500, message: 'ระบบขัดข้องชั่วคราว' };
    h.state.isLoading = false;
    renderPage();

    expect(screen.getByText('ระบบขัดข้องชั่วคราว')).toBeInTheDocument();
    expect(screen.queryByText(/\[object Object\]/)).not.toBeInTheDocument();
  });

  it('keeps the slips table visible when the load succeeds', () => {
    h.state.data = emptyData;
    h.state.error = null;
    h.state.isLoading = false;
    renderPage();

    expect(screen.getByText('สลิป / การชำระเงิน')).toBeInTheDocument();
    expect(screen.getByText('ยังไม่มีรายการสลิปวันนี้')).toBeInTheDocument();
  });
});
