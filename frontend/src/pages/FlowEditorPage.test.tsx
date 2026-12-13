import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { FlowEditorPage } from './FlowEditorPage';

// Mutable harness state shared with the vi.mock factories; each test assigns
// fresh values BEFORE render.
const h = vi.hoisted(() => {
  const state: { flowsError: { status?: number; message?: string } | null } = {
    flowsError: null,
  };
  return { state };
});

vi.mock('@/hooks/useFlows', () => ({
  useFlowOperations: () => ({
    flows: [],
    templates: [],
    isLoading: false,
    isFetching: false,
    isSuccess: false,
    isTemplatesLoading: false,
    isCreating: false,
    isDeleting: false,
    isDuplicating: false,
    isSettingDefault: false,
    error: h.state.flowsError,
    createError: null,
    deleteError: null,
    createFlow: undefined,
    deleteFlow: undefined,
    duplicateFlow: undefined,
    setDefaultFlow: undefined,
    refetch: vi.fn(),
  }),
  useFlow: () => ({ data: undefined, isLoading: false }),
  useCreateFlow: () => ({ mutateAsync: vi.fn(), isPending: false }),
  useUpdateFlow: () => ({ mutateAsync: vi.fn(), isPending: false }),
}));

vi.mock('@/hooks/useKnowledgeBase', () => ({
  useAllKnowledgeBases: () => ({ data: [], isLoading: false }),
}));

vi.mock('@/hooks/useStreamingChat', () => ({
  useStreamingChat: () => ({
    messages: [],
    isStreaming: false,
    sendMessage: vi.fn(),
    cancelStream: vi.fn(),
    clearMessages: vi.fn(),
  }),
}));

vi.mock('@/hooks/use-toast', () => ({
  useToast: () => ({ toast: vi.fn() }),
}));

vi.mock('@/components/flows', () => ({
  FlowsList: () => <div data-testid="flows-list">FlowsList</div>,
  ChatEmulator: () => null,
}));

vi.mock('@/components/flow-editor/FlowEditorTabsPanel', () => ({
  FlowEditorTabsPanel: () => null,
}));

vi.mock('@/components/flow-editor/FlowEditorMobileLayout', () => ({
  FlowEditorMobileLayout: () => null,
}));

function renderPage(path: string) {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <FlowEditorPage />
    </MemoryRouter>
  );
}

describe('FlowEditorPage bot load permission errors', () => {
  it('shows the no-permission panel and hides the flow list for a 403 bot load', () => {
    h.state.flowsError = { status: 403, message: 'Unauthorized.' };
    renderPage('/flows/editor?botId=26');

    expect(screen.getByText('ไม่มีสิทธิ์เข้าถึงบอทนี้')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'กลับไปหน้ารายการบอท' })).toBeInTheDocument();
    expect(screen.queryByTestId('flows-list')).not.toBeInTheDocument();
  });

  it('shows the not-found panel instead of the editor form for a 404 bot load', () => {
    h.state.flowsError = { status: 404, message: 'Not found.' };
    renderPage('/flows/new?botId=26');

    expect(screen.getByText('ไม่พบบอทนี้')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'กลับไปหน้ารายการบอท' })).toBeInTheDocument();
    expect(screen.queryByTestId('flows-list')).not.toBeInTheDocument();
  });

  it('keeps the flow list visible for an own bot without a load error', () => {
    h.state.flowsError = null;
    renderPage('/flows/editor?botId=28');

    expect(screen.getByTestId('flows-list')).toBeInTheDocument();
    expect(screen.queryByText('ไม่มีสิทธิ์เข้าถึงบอทนี้')).not.toBeInTheDocument();
  });
});
