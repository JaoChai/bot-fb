import { useState } from 'react';
import { CalendarOff, Loader2, Pencil, Plus, Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Panel } from '@/components/common';
import { cn } from '@/lib/utils';
import {
  useBotHolidays,
  useCreateBotHoliday,
  useDeleteBotHoliday,
  useUpdateBotHoliday,
} from '@/hooks/useBotHolidays';
import { getErrorMessage } from '@/lib/api';
import type { BotHoliday, BotHolidayStatus } from '@/types/api';

const MESSAGE_LIMIT = 1000;

interface TeamHolidaysTabProps {
  botId: number | null;
  /** The bot's response-hours timezone — holidays count by it (plan §4). */
  timezone: string;
}

// Thai date labels rendered from the stored YYYY-MM-DD. Parsing the parts by
// hand avoids timezone shifts from `new Date('YYYY-MM-DD')` (UTC midnight).
const THAI_MONTHS = [
  'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.',
  'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.',
] as const;

function formatThaiDate(ymd: string): string {
  const [y, m, d] = ymd.split('-').map(Number);
  const month = THAI_MONTHS[m - 1];
  return month ? `${d} ${month} ${y}` : ymd;
}

function holidayRangeLabel(holiday: Pick<BotHoliday, 'start_date' | 'end_date'>): string {
  const start = formatThaiDate(holiday.start_date);
  return holiday.start_date === holiday.end_date
    ? start
    : `${start} – ${formatThaiDate(holiday.end_date)}`;
}

const STATUS_BADGES: Record<BotHolidayStatus, { label: string; variant: 'success' | 'info' | 'inactive' }> = {
  active: { label: 'กำลังหยุด', variant: 'success' },
  upcoming: { label: 'กำลังจะมา', variant: 'info' },
  past: { label: 'ผ่านมาแล้ว', variant: 'inactive' },
};

const countCodePoints = (value: string) => [...value].length;

/** Map a mutation failure to one clean Thai line (422 overlap, 403, other). */
function holidaySaveErrorLine(error: unknown): string {
  const e = error as { status?: number; errors?: Record<string, unknown> } | null | undefined;
  if (e?.status === 403) return 'ไม่มีสิทธิ์จัดการวันหยุดของบอทนี้';
  if (e?.status === 422) {
    const entry = e.errors?.start_date ?? e.errors?.end_date ?? e.errors?.name ?? e.errors?.message;
    const raw =
      typeof entry === 'string'
        ? entry
        : Array.isArray(entry) && typeof entry[0] === 'string'
          ? entry[0]
          : undefined;
    if (raw) return raw;
  }
  return getErrorMessage(error) || 'บันทึกวันหยุดไม่สำเร็จ กรุณาลองใหม่อีกครั้ง';
}

/** Map a delete failure to one clean Thai line (404 = already gone, other). */
function holidayDeleteErrorLine(error: unknown): string {
  const e = error as { status?: number } | null | undefined;
  if (e?.status === 404) return 'ช่วงวันหยุดนี้ถูกลบไปแล้ว กำลังรีเฟรชรายการ';
  return 'ลบวันหยุดไม่สำเร็จ กรุณาลองใหม่อีกครั้ง';
}

interface HolidayFormState {
  name: string;
  startDate: string;
  endDate: string;
  message: string;
}

const EMPTY_FORM: HolidayFormState = { name: '', startDate: '', endDate: '', message: '' };

export function TeamHolidaysTab({ botId, timezone }: TeamHolidaysTabProps) {
  const { data, isLoading, isError, error, refetch } = useBotHolidays(botId);
  const createMutation = useCreateBotHoliday(botId);
  const updateMutation = useUpdateBotHoliday(botId);
  const deleteMutation = useDeleteBotHoliday(botId);

  // Add / edit dialog state (self-contained CRUD — never the page's main Save)
  const [dialogOpen, setDialogOpen] = useState(false);
  const [editing, setEditing] = useState<BotHoliday | null>(null);
  const [form, setForm] = useState<HolidayFormState>(EMPTY_FORM);
  const [endError, setEndError] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);

  // Delete confirmation state
  const [deleteTarget, setDeleteTarget] = useState<BotHoliday | null>(null);
  const [deleteError, setDeleteError] = useState<string | null>(null);

  const holidays = data?.data ?? [];
  const isSaving = createMutation.isPending || updateMutation.isPending;
  const messageCount = countCodePoints(form.message);
  const messageOverLimit = messageCount > MESSAGE_LIMIT;

  const openAdd = () => {
    setEditing(null);
    setForm(EMPTY_FORM);
    setEndError(null);
    setFormError(null);
    setDialogOpen(true);
  };

  const openEdit = (holiday: BotHoliday) => {
    setEditing(holiday);
    setForm({
      name: holiday.name ?? '',
      startDate: holiday.start_date,
      endDate: holiday.end_date,
      message: holiday.message ?? '',
    });
    setEndError(null);
    setFormError(null);
    setDialogOpen(true);
  };

  const closeDialog = () => {
    setDialogOpen(false);
    setEditing(null);
    setForm(EMPTY_FORM);
    setEndError(null);
    setFormError(null);
  };

  const handleSubmit = async () => {
    setEndError(null);
    setFormError(null);
    if (!form.startDate || !form.endDate) {
      setEndError('กรุณาเลือกวันให้ครบทั้งสองช่อง');
      return;
    }
    if (form.endDate < form.startDate) {
      setEndError('วันจบต้องไม่ก่อนวันเริ่ม');
      return;
    }
    if (messageOverLimit) return;
    if (!botId) return;

    // Trimmed-blank optional fields save as null (backend stores NULL;
    // a null message = silent mode, told in the form note).
    const payload = {
      name: form.name.trim() === '' ? null : form.name.trim(),
      start_date: form.startDate,
      end_date: form.endDate,
      message: form.message.trim() === '' ? null : form.message,
    };

    try {
      if (editing) {
        await updateMutation.mutateAsync({ id: editing.id, ...payload });
      } else {
        await createMutation.mutateAsync(payload);
      }
      closeDialog();
    } catch (saveError) {
      setFormError(holidaySaveErrorLine(saveError));
    }
  };

  const handleConfirmDelete = async () => {
    if (!deleteTarget) return;
    try {
      await deleteMutation.mutateAsync(deleteTarget.id);
      setDeleteTarget(null);
    } catch (confirmError) {
      // Keep the dialog open and explain the failure in Thai; a 404 means the
      // row is already gone elsewhere, so refresh the stale list.
      setDeleteError(holidayDeleteErrorLine(confirmError));
      if ((confirmError as { status?: number } | null | undefined)?.status === 404) {
        refetch();
      }
    }
  };

  const loadErrorStatus = (error as { status?: number } | null)?.status;

  return (
    <>
      <Panel
        icon={CalendarOff}
        title="วันหยุดทีมงาน"
        description="วันหยุดจะปิดการตอบของบอททั้งวัน (ทับเวลาทำการรายสัปดาห์ แม้ปิดสวิตช์เวลาทำการ) ส่งข้อความให้ลูกค้า 1 ครั้งต่อคนต่อช่วงวันหยุด และงดตามลูกค้าอัตโนมัติ"
        actions={
          <Button type="button" size="sm" onClick={openAdd} className="h-11">
            <Plus className="size-4" strokeWidth={1.5} />
            เพิ่มวันหยุด
          </Button>
        }
      >
        <div className="space-y-4">
          <p className="text-xs text-muted-foreground">
            วันหยุดนับตามเขตเวลา {data?.meta?.timezone ?? timezone} ของบอท (แก้ได้ที่แท็บ "เวลาตอบกลับ") วันเริ่มและวันจบรวมวันนั้นด้วย ตั้งวันเดียวได้
          </p>

          {isLoading && (
            <div className="flex items-center justify-center py-10">
              <Loader2 className="size-7 animate-spin text-muted-foreground" />
            </div>
          )}

          {isError && (
            <div className="rounded-lg border border-destructive/40 bg-destructive/5 px-4 py-3 text-sm text-destructive">
              {loadErrorStatus === 403
                ? 'ไม่มีสิทธิ์จัดการวันหยุดของบอทนี้'
                : 'โหลดรายการวันหยุดไม่สำเร็จ'}
              <Button
                type="button"
                variant="outline"
                size="sm"
                className="ml-3 h-8"
                onClick={() => refetch()}
              >
                ลองโหลดอีกครั้ง
              </Button>
            </div>
          )}

          {!isLoading && !isError && holidays.length === 0 && (
            <div className="flex flex-col items-center justify-center py-10 text-center">
              <div className="mb-4 flex size-14 items-center justify-center rounded-full bg-muted/50">
                <CalendarOff className="size-7 text-muted-foreground" strokeWidth={1.5} />
              </div>
              <p className="mb-1 text-sm font-medium">ยังไม่มีวันหยุด</p>
              <p className="max-w-xs text-xs text-muted-foreground">
                เพิ่มช่วงวันหยุดเพื่อให้บอทหยุดตอบและงดตามลูกค้าในวันดังกล่าว
              </p>
            </div>
          )}

          {!isLoading && !isError && holidays.length > 0 && (
            <div className="space-y-2">
              {holidays.map((holiday) => {
                const rangeLabel = holidayRangeLabel(holiday);
                const rowLabel = holiday.name ?? rangeLabel;
                const badge = STATUS_BADGES[holiday.status];
                return (
                  <div
                    key={holiday.id}
                    className="flex items-start justify-between gap-3 rounded-lg border px-4 py-3"
                  >
                    <div className="min-w-0 space-y-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="text-sm font-medium">{rangeLabel}</span>
                        <Badge variant={badge.variant}>{badge.label}</Badge>
                      </div>
                      {holiday.name && (
                        <p className="text-xs text-muted-foreground">{holiday.name}</p>
                      )}
                      <p
                        className={cn(
                          'text-xs',
                          holiday.message
                            ? 'text-muted-foreground'
                            : 'text-muted-foreground/80 italic'
                        )}
                      >
                        {holiday.message ?? 'โหมดเงียบ — ไม่ส่งข้อความ'}
                      </p>
                    </div>
                    <div className="flex shrink-0 gap-1">
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label={`แก้ไขวันหยุด ${rowLabel}`}
                        onClick={() => openEdit(holiday)}
                      >
                        <Pencil className="size-4" strokeWidth={1.5} />
                      </Button>
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label={`ลบวันหยุด ${rowLabel}`}
                        onClick={() => {
                          setDeleteError(null);
                          setDeleteTarget(holiday);
                        }}
                      >
                        <Trash2 className="size-4 text-destructive" strokeWidth={1.5} />
                      </Button>
                    </div>
                  </div>
                );
              })}
            </div>
          )}
        </div>
      </Panel>

      {/* Add / edit dialog */}
      <Dialog open={dialogOpen} onOpenChange={(open) => (open ? undefined : closeDialog())}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>{editing ? 'แก้ไขวันหยุด' : 'เพิ่มวันหยุด'}</DialogTitle>
            <DialogDescription>
              บันทึกแล้วมีผลทันที ไม่ต้องกดปุ่มบันทึกตั้งค่าด้านล่างหน้า
            </DialogDescription>
          </DialogHeader>

          <form
            className="space-y-4"
            onSubmit={(e) => {
              e.preventDefault();
              void handleSubmit();
            }}
          >
            <div className="space-y-2">
              <Label htmlFor="holiday-name">ชื่อวันหยุด (ไม่บังคับ)</Label>
              <Input
                id="holiday-name"
                value={form.name}
                onChange={(e) => setForm((prev) => ({ ...prev, name: e.target.value }))}
                placeholder="ตัวอย่าง: วันหยุดปีใหม่"
                maxLength={120}
              />
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label htmlFor="holiday-start">วันเริ่ม</Label>
                <Input
                  id="holiday-start"
                  type="date"
                  value={form.startDate}
                  onChange={(e) => setForm((prev) => ({ ...prev, startDate: e.target.value }))}
                />
              </div>
              <div className="space-y-2">
                <Label htmlFor="holiday-end">วันจบ</Label>
                <Input
                  id="holiday-end"
                  type="date"
                  value={form.endDate}
                  aria-invalid={endError ? true : undefined}
                  aria-describedby={endError ? 'holiday-end-error' : undefined}
                  onChange={(e) => setForm((prev) => ({ ...prev, endDate: e.target.value }))}
                />
                {endError && (
                  <p id="holiday-end-error" data-testid="holiday-end-error" className="text-xs text-destructive">
                    {endError}
                  </p>
                )}
              </div>
            </div>

            <div className="space-y-2">
              <div className="flex items-center justify-between gap-2">
                <Label htmlFor="holiday-message">ข้อความวันหยุด (ไม่บังคับ)</Label>
                <span
                  data-testid="holiday-message-counter"
                  className={cn(
                    'text-xs tabular-nums text-muted-foreground',
                    messageOverLimit && 'text-destructive'
                  )}
                >
                  {messageCount} / {MESSAGE_LIMIT}
                </span>
              </div>
              <Textarea
                id="holiday-message"
                value={form.message}
                rows={3}
                aria-invalid={messageOverLimit ? true : undefined}
                aria-describedby={cn('holiday-message-counter', messageOverLimit && 'holiday-message-error')}
                onChange={(e) => setForm((prev) => ({ ...prev, message: e.target.value }))}
                placeholder="ตัวอย่าง: ทีมงานหยุดวันที่ 31 ธ.ค. - 2 ม.ค. จะกลับมาตอบในวันที่ 3 ม.ค. ครับ"
              />
              <p className="text-xs text-muted-foreground">
                เว้นว่าง = บอทจะเงียบ ไม่ส่งข้อความให้ลูกค้าในช่วงวันหยุดนี้
              </p>
              {messageOverLimit && (
                <p id="holiday-message-error" data-testid="holiday-message-error" className="text-xs text-destructive">
                  ข้อความยาวเกิน {MESSAGE_LIMIT} ตัวอักษร
                </p>
              )}
            </div>

            {formError && (
              <p data-testid="holiday-form-error" className="text-sm text-destructive" role="alert">
                {formError}
              </p>
            )}

            <DialogFooter className="gap-2">
              <Button type="button" variant="outline" onClick={closeDialog}>
                ยกเลิก
              </Button>
              <Button type="submit" disabled={isSaving || messageOverLimit || !botId}>
                {isSaving ? (
                  <>
                    <Loader2 className="mr-2 size-4 animate-spin" />
                    กำลังบันทึก...
                  </>
                ) : (
                  'บันทึกวันหยุด'
                )}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Delete confirmation */}
      <AlertDialog
        open={!!deleteTarget}
        onOpenChange={(open) => (open ? undefined : setDeleteTarget(null))}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>ลบวันหยุด</AlertDialogTitle>
            <AlertDialogDescription>
              {deleteTarget
                ? `ยืนยันการลบ "${deleteTarget.name ?? holidayRangeLabel(deleteTarget)}" หรือไม่ การลบไม่สามารถยกเลิกได้`
                : ''}
            </AlertDialogDescription>
          </AlertDialogHeader>
          {deleteError && (
            <p data-testid="holiday-delete-error" role="alert" className="text-sm text-destructive">
              {deleteError}
            </p>
          )}
          <AlertDialogFooter>
            <AlertDialogCancel>ยกเลิก</AlertDialogCancel>
            <AlertDialogAction
              onClick={(e) => {
                e.preventDefault();
                void handleConfirmDelete();
              }}
              className="bg-destructive text-white hover:bg-destructive/90"
            >
              {deleteMutation.isPending ? (
                <>
                  <Loader2 className="mr-2 size-4 animate-spin" />
                  กำลังลบ...
                </>
              ) : (
                'ยืนยันลบ'
              )}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </>
  );
}
