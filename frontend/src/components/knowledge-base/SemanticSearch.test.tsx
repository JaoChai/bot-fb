import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { SemanticSearch } from './SemanticSearch';
import type { SearchResult } from '@/types/api';

// Mock the HTTP layer (apiPost) so the REAL useSemanticSearch hook runs and
// receives the real backend envelope — the bug was the missing `data` unwrap
// between ApiResponseTrait::success's {data, meta} and the page's flat read.
const h = vi.hoisted(() => {
  return {
    apiPost: vi.fn(),
  };
});

vi.mock('@/lib/api', () => ({
  apiPost: h.apiPost,
  apiGet: vi.fn(),
  apiPut: vi.fn(),
  apiDelete: vi.fn(),
}));

const mockResult: SearchResult = {
  id: 11,
  document_id: 3,
  document_name: 'เอกสารราคา',
  content: 'ราคาแพ็กเกจเริ่มต้น 50 บาท',
  chunk_index: 0,
  similarity: 0.69,
  metadata: null,
};

// Real backend envelope (ApiResponseTrait::success wraps the controller array
// in `data` with a `meta` timestamp), NOT the flat {query, results, count}.
const backendEnvelope = (results: SearchResult[] | undefined) => ({
  data: {
    query: 'ราคา',
    ...(results === undefined ? {} : { results }),
    count: results?.length ?? 0,
  },
  meta: { timestamp: '2026-12-13T00:00:00+07:00' },
});

function renderSearch() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <SemanticSearch kbId={7} hasChunks />
    </QueryClientProvider>
  );
}

async function searchFor(user: ReturnType<typeof userEvent.setup>) {
  await user.type(screen.getByPlaceholderText('Ask a question about your documents...'), 'ราคา');
  await user.click(screen.getByRole('button', { name: 'Search', exact: true }));
}

beforeEach(() => {
  h.apiPost.mockReset();
});

describe('SemanticSearch against the real backend response shape', () => {
  it('shows results without crashing when the API wraps them in data (backend envelope)', async () => {
    h.apiPost.mockResolvedValue(backendEnvelope([mockResult]));
    const user = userEvent.setup();
    renderSearch();

    await searchFor(user);

    expect(await screen.findByText('1 result for "ราคา"')).toBeInTheDocument();
    expect(screen.getByText(/ราคาแพ็กเกจเริ่มต้น 50 บาท/)).toBeInTheDocument();
  });

  it('shows the no-results message for an empty result list from the API', async () => {
    h.apiPost.mockResolvedValue(backendEnvelope([]));
    const user = userEvent.setup();
    renderSearch();

    await searchFor(user);

    expect(await screen.findByText('No results for "ราคา"')).toBeInTheDocument();
  });

  it('does not crash when the API response has no results key', async () => {
    h.apiPost.mockResolvedValue(backendEnvelope(undefined));
    const user = userEvent.setup();
    renderSearch();

    await searchFor(user);

    expect(await screen.findByText('No results for "ราคา"')).toBeInTheDocument();
  });
});
