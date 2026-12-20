import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { TeamHolidaysTab } from './TeamHolidaysTab';
import type { BotHoliday } from '@/types/api';

// Mutable harness state shared with the vi.mock factory (vi.hoisted so the
// factory can close over it). Each test assigns fresh values BEFORE render.
const h = vi.hoisted(() => {
  const state = {
    botId: 26 as number | null,
    holidays: [] as unknown[],
    isLoading: false,
    // undefined = API response without meta → label falls back to the prop
    timezone: 'Asia/Bangkok' as string | undefined,
  };
  return {
    state,
    createMutateAsync: vi.fn(),
    updateMutateAsync: vi.fn(),
    deleteMutateAsync: vi.fn(),
    refetch: vi.fn(),
  };
});

vi.mock('@/hooks/useBotHolidays', () => ({
  useBotHolidays: () => ({
    data: {
      data: h.state.holidays,
      ...(h.state.timezone
        ? { meta: { timezone: h.state.timezone, today: '2026-12-20' } }
        : {}),
    },
    isLoading: h.state.isLoading,
    isError: false,
    error: null,
    refetch: h.refetch,
  }),
  useCreateBotHoliday: () => ({ mutateAsync: h.createMutateAsync, isPending: false }),
  useUpdateBotHoliday: () => ({ mutateAsync: h.updateMutateAsync, isPending: false }),
  useDeleteBotHoliday: () => ({ mutateAsync: h.deleteMutateAsync, isPending: false }),
}));

// Synthetic rows — never real product data (repo is PUBLIC)
const HOLIDAYS: BotHoliday[] = [
  {
    id: 5,
    bot_id: 26,
    name: 'วันหยุดปีใหม่',
    start_date: '2026-12-31',
    end_date: '2027-01-02',
    message: 'ทีมงานหยุดครับ',
    status: 'upcoming',
    created_at: '2026-12-20T00:00:00Z',
    updated_at: '2026-12-20T00:00:00Z',
  },
  {
    id: 6,
    bot_id: 26,
    name: null,
    start_date: '2026-12-20',
    end_date: '2026-12-20',
    message: null,
    status: 'active',
    created_at: '2026-12-20T00:00:00Z',
    updated_at: '2026-12-20T00:00:00Z',
  },
  {
    id: 7,
    bot_id: 26,
    name: 'หยุดเก่า',
    start_date: '2026-12-01',
    end_date: '2026-12-02',
    message: 'กลับมาแล้ว',
    status: 'past',
    created_at: '2026-12-01T00:00:00Z',
    updated_at: '2026-12-01T00:00:00Z',
  },
];

function renderTab(timezone = 'Asia/Bangkok') {
  return render(<TeamHolidaysTab botId={h.state.botId} timezone={timezone} />);
}

function openAddDialog() {
  fireEvent.click(screen.getByRole('button', { name: 'เพิ่มวันหยุด' }));
}

function fillForm(fields: { name?: string; start?: string; end?: string; message?: string }) {
  if (fields.name !== undefined)
    fireEvent.change(screen.getByLabelText('ชื่อวันหยุด (ไม่บังคับ)'), {
      target: { value: fields.name },
    });
  if (fields.start !== undefined)
    fireEvent.change(screen.getByLabelText('วันเริ่ม'), { target: { value: fields.start } });
  if (fields.end !== undefined)
    fireEvent.change(screen.getByLabelText('วันจบ'), { target: { value: fields.end } });
  if (fields.message !== undefined)
    fireEvent.change(screen.getByLabelText('ข้อความวันหยุด (ไม่บังคับ)'), {
      target: { value: fields.message },
    });
}

function submitForm() {
  fireEvent.click(screen.getByRole('button', { name: 'บันทึกวันหยุด' }));
}

describe('TeamHolidaysTab', () => {
  beforeEach(() => {
    h.createMutateAsync.mockReset();
    h.updateMutateAsync.mockReset();
    h.deleteMutateAsync.mockReset();
    h.refetch.mockReset();
    h.state.holidays = [];
    h.state.isLoading = false;
    h.state.timezone = 'Asia/Bangkok';
  });

  it('renders_empty_state_with_add_entry_and_timezone_hint', () => {
    h.state.timezone = 'Asia/Tokyo';
    renderTab('Asia/Tokyo');

    expect(screen.getByText('ยังไม่มีวันหยุด')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'เพิ่มวันหยุด' })).toBeInTheDocument();
    // Timezone comes from the bot's response-hours setting, shown clearly
    expect(screen.getByText(/วันหยุดนับตามเขตเวลา Asia\/Tokyo ของบอท/)).toBeInTheDocument();
  });

  it('renders_list_with_status_badges_dates_and_silent_mode_note', () => {
    h.state.holidays = HOLIDAYS;
    renderTab();

    // Status badges
    expect(screen.getByText('กำลังหยุด')).toBeInTheDocument();
    expect(screen.getByText('กำลังจะมา')).toBeInTheDocument();
    expect(screen.getByText('ผ่านมาแล้ว')).toBeInTheDocument();

    // Thai date labels: multi-day range, single day (no dash), name shown
    expect(screen.getByText('31 ธ.ค. 2026 – 2 ม.ค. 2027')).toBeInTheDocument();
    expect(screen.getByText('20 ธ.ค. 2026')).toBeInTheDocument();
    expect(screen.getByText('1 ธ.ค. 2026 – 2 ธ.ค. 2026')).toBeInTheDocument();
    expect(screen.getByText('วันหยุดปีใหม่')).toBeInTheDocument();

    // Empty message = silent mode, told to the user in plain words
    expect(screen.getByText('โหมดเงียบ — ไม่ส่งข้อความ')).toBeInTheDocument();
  });

  it('adds_single_day_and_multi_day_holidays_with_blank_fields_as_null', async () => {
    h.createMutateAsync.mockResolvedValue({ id: 9 });
    renderTab();

    // Single day, everything optional left blank → sent as null
    openAddDialog();
    expect(screen.getByRole('dialog')).toBeInTheDocument();
    // The silent-mode rule is explained inside the form
    expect(
      screen.getByText('เว้นว่าง = บอทจะเงียบ ไม่ส่งข้อความให้ลูกค้าในช่วงวันหยุดนี้')
    ).toBeInTheDocument();

    fillForm({ start: '2026-12-31', end: '2026-12-31' });
    submitForm();
    await waitFor(() => expect(h.createMutateAsync).toHaveBeenCalledTimes(1));
    expect(h.createMutateAsync).toHaveBeenCalledWith({
      name: null,
      start_date: '2026-12-31',
      end_date: '2026-12-31',
      message: null,
    });
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    // Multi-day with name and message kept as typed
    openAddDialog();
    fillForm({ name: 'ทดสอบ', start: '2026-12-31', end: '2027-01-02', message: 'สวัสดี' });
    submitForm();
    await waitFor(() => expect(h.createMutateAsync).toHaveBeenCalledTimes(2));
    expect(h.createMutateAsync).toHaveBeenLastCalledWith({
      name: 'ทดสอบ',
      start_date: '2026-12-31',
      end_date: '2027-01-02',
      message: 'สวัสดี',
    });
  });

  it('blocks_end_before_start_with_client_side_error', () => {
    renderTab();
    openAddDialog();

    fillForm({ start: '2027-01-05', end: '2027-01-01' });
    submitForm();

    expect(screen.getByTestId('holiday-end-error')).toHaveTextContent(
      'วันจบต้องไม่ก่อนวันเริ่ม'
    );
    expect(h.createMutateAsync).not.toHaveBeenCalled();
  });

  it('shows_422_overlap_error_inline_and_keeps_form_input', async () => {
    h.createMutateAsync.mockRejectedValueOnce({
      status: 422,
      message: 'The given data was invalid.',
      errors: { start_date: ['ช่วงวันที่นี้ทับซ้อนกับวันหยุดที่มีอยู่แล้ว'] },
    });
    renderTab();
    openAddDialog();

    fillForm({ name: 'วันหยุดชน', start: '2026-12-25', end: '2027-01-01' });
    submitForm();

    await waitFor(() =>
      expect(screen.getByTestId('holiday-form-error')).toHaveTextContent(
        'ช่วงวันที่นี้ทับซ้อนกับวันหยุดที่มีอยู่แล้ว'
      )
    );
    // Input is not lost on a failed save
    expect(screen.getByLabelText('ชื่อวันหยุด (ไม่บังคับ)')).toHaveDisplayValue('วันหยุดชน');
    expect(screen.getByRole('dialog')).toBeInTheDocument();
    expect(h.createMutateAsync).toHaveBeenCalledTimes(1);
  });

  it('shows_clean_permission_error_on_403', async () => {
    h.createMutateAsync.mockRejectedValueOnce({ status: 403, message: 'Forbidden' });
    renderTab();
    openAddDialog();

    fillForm({ start: '2026-12-31', end: '2026-12-31' });
    submitForm();

    await waitFor(() =>
      expect(screen.getByTestId('holiday-form-error')).toHaveTextContent(
        'ไม่มีสิทธิ์จัดการวันหยุดของบอทนี้'
      )
    );
  });

  it('edits_existing_holiday_prefilled_and_saves_via_update', async () => {
    h.updateMutateAsync.mockResolvedValue({ id: 5 });
    h.state.holidays = HOLIDAYS;
    renderTab();

    fireEvent.click(screen.getByRole('button', { name: 'แก้ไขวันหยุด วันหยุดปีใหม่' }));
    expect(screen.getByText('แก้ไขวันหยุด')).toBeInTheDocument();

    // Pre-populated values
    expect(screen.getByLabelText('ชื่อวันหยุด (ไม่บังคับ)')).toHaveDisplayValue('วันหยุดปีใหม่');
    expect(screen.getByLabelText('วันเริ่ม')).toHaveDisplayValue('2026-12-31');
    expect(screen.getByLabelText('วันจบ')).toHaveDisplayValue('2027-01-02');
    expect(screen.getByLabelText('ข้อความวันหยุด (ไม่บังคับ)')).toHaveDisplayValue(
      'ทีมงานหยุดครับ'
    );

    fillForm({ message: 'ข้อความใหม่' });
    submitForm();
    await waitFor(() => expect(h.updateMutateAsync).toHaveBeenCalledTimes(1));
    expect(h.updateMutateAsync).toHaveBeenCalledWith({
      id: 5,
      name: 'วันหยุดปีใหม่',
      start_date: '2026-12-31',
      end_date: '2027-01-02',
      message: 'ข้อความใหม่',
    });
  });

  it('deletes_after_confirmation_dialog', async () => {
    h.deleteMutateAsync.mockResolvedValue(undefined);
    h.state.holidays = HOLIDAYS;
    renderTab();

    fireEvent.click(screen.getByRole('button', { name: 'ลบวันหยุด วันหยุดปีใหม่' }));
    // Confirmation first, no delete before it
    expect(h.deleteMutateAsync).not.toHaveBeenCalled();
    expect(screen.getByText('ลบวันหยุด')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'ยืนยันลบ' }));
    await waitFor(() => expect(h.deleteMutateAsync).toHaveBeenCalledTimes(1));
    expect(h.deleteMutateAsync).toHaveBeenCalledWith(5);
  });

  it('counts_unicode_codepoints_and_refuses_over_1000', async () => {
    h.createMutateAsync.mockResolvedValue({ id: 9 });
    renderTab();
    openAddDialog();

    const editor = screen.getByLabelText('ข้อความวันหยุด (ไม่บังคับ)');

    // 1001 emoji = 1001 code points: destructive counter + error + blocked
    fireEvent.change(editor, { target: { value: '🙏'.repeat(1001) } });
    expect(screen.getByTestId('holiday-message-counter')).toHaveTextContent('1001 / 1000');
    expect(screen.getByTestId('holiday-message-counter')).toHaveClass('text-destructive');
    expect(screen.getByTestId('holiday-message-error')).toHaveTextContent(
      'ข้อความยาวเกิน 1000 ตัวอักษร'
    );
    expect(editor).toHaveAttribute('aria-invalid', 'true');
    submitForm();
    expect(h.createMutateAsync).not.toHaveBeenCalled();

    // 1000 code points exactly: accepted
    fireEvent.change(editor, { target: { value: '🙏'.repeat(1000) } });
    expect(screen.getByTestId('holiday-message-counter')).toHaveTextContent('1000 / 1000');
    expect(screen.queryByTestId('holiday-message-error')).toBeNull();
    fillForm({ start: '2026-12-31', end: '2026-12-31' });
    submitForm();
    await waitFor(() => expect(h.createMutateAsync).toHaveBeenCalledTimes(1));
  });

  it('delete_failure_shows_thai_error_keeps_dialog_open_and_refetches_on_404', async () => {
    // The holiday was already deleted elsewhere → the API answers 404
    h.deleteMutateAsync.mockRejectedValueOnce({ status: 404, message: 'Not Found' });
    h.state.holidays = HOLIDAYS;
    renderTab();

    fireEvent.click(screen.getByRole('button', { name: 'ลบวันหยุด วันหยุดปีใหม่' }));
    fireEvent.click(screen.getByRole('button', { name: 'ยืนยันลบ' }));

    // Thai failure line inside the dialog — never a silent close
    await waitFor(() =>
      expect(screen.getByTestId('holiday-delete-error')).toHaveTextContent(
        'ช่วงวันหยุดนี้ถูกลบไปแล้ว กำลังรีเฟรชรายการ'
      )
    );
    expect(screen.getByText('ลบวันหยุด')).toBeInTheDocument();
    // The stale row must go: a 404 refreshes the list
    expect(h.refetch).toHaveBeenCalledTimes(1);
  });

  it('delete_failure_without_404_shows_error_but_does_not_refetch', async () => {
    h.deleteMutateAsync.mockRejectedValueOnce({ status: 500, message: 'Server Error' });
    h.state.holidays = HOLIDAYS;
    renderTab();

    fireEvent.click(screen.getByRole('button', { name: 'ลบวันหยุด วันหยุดปีใหม่' }));
    fireEvent.click(screen.getByRole('button', { name: 'ยืนยันลบ' }));

    await waitFor(() =>
      expect(screen.getByTestId('holiday-delete-error')).toHaveTextContent(
        'ลบวันหยุดไม่สำเร็จ กรุณาลองใหม่อีกครั้ง'
      )
    );
    expect(screen.getByText('ลบวันหยุด')).toBeInTheDocument();
    expect(h.refetch).not.toHaveBeenCalled();
  });

  it('timezone_label_uses_api_meta_timezone_and_falls_back_to_prop', () => {
    // API truth wins over the page's (possibly unsaved) form value
    h.state.timezone = 'Asia/Singapore';
    const { rerender } = renderTab('Asia/Bangkok');
    expect(screen.getByText(/วันหยุดนับตามเขตเวลา Asia\/Singapore ของบอท/)).toBeInTheDocument();

    // Without meta in the response, fall back to the bot settings prop
    h.state.timezone = undefined;
    rerender(<TeamHolidaysTab botId={h.state.botId} timezone="Asia/Bangkok" />);
    expect(screen.getByText(/วันหยุดนับตามเขตเวลา Asia\/Bangkok ของบอท/)).toBeInTheDocument();
  });
});
