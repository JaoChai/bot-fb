import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiDelete, apiGet, apiPost, apiPut } from '@/lib/api';
import { queryKeys } from '@/lib/query';
import type {
  ApiResponse,
  BotHoliday,
  BotHolidayPayload,
  BotHolidayUpdatePayload,
  BotHolidaysResponse,
} from '@/types/api';

// Team holidays ("วันหยุดทีมงาน") per the API contract in the plan §4:
// GET/POST /api/bots/{bot}/holidays, PUT/DELETE /api/bots/{bot}/holidays/{holiday}.
// CRUD is self-contained on the holidays tab — it never touches the settings
// PUT that the page's main Save button performs.

// List holidays for a bot (ordered by start_date ASC, id ASC from the API).
export function useBotHolidays(botId: number | null) {
  return useQuery({
    queryKey: queryKeys.bots.holidays(botId ?? 0),
    queryFn: async () => {
      const response = await apiGet<BotHolidaysResponse>(`/bots/${botId}/holidays`);
      return response;
    },
    enabled: !!botId,
  });
}

function useInvalidateHolidays(botId: number | null) {
  const queryClient = useQueryClient();
  return () => {
    if (!botId) return;
    queryClient.invalidateQueries({ queryKey: queryKeys.bots.holidays(botId) });
  };
}

// Create a holiday range. Blank name/message are normalized to null by the
// caller so the backend stores NULL (= silent mode when message is null).
export function useCreateBotHoliday(botId: number | null) {
  const invalidate = useInvalidateHolidays(botId);

  return useMutation({
    mutationFn: async (payload: BotHolidayPayload) => {
      if (!botId) throw new Error('Bot ID is required');
      const response = await apiPost<ApiResponse<BotHoliday>>(`/bots/${botId}/holidays`, payload);
      return response.data;
    },
    onSuccess: invalidate,
  });
}

// Update an existing holiday range (422 when dates overlap another range).
export function useUpdateBotHoliday(botId: number | null) {
  const invalidate = useInvalidateHolidays(botId);

  return useMutation({
    mutationFn: async ({ id, ...payload }: BotHolidayUpdatePayload) => {
      if (!botId) throw new Error('Bot ID is required');
      const response = await apiPut<ApiResponse<BotHoliday>>(
        `/bots/${botId}/holidays/${id}`,
        payload
      );
      return response.data;
    },
    onSuccess: invalidate,
  });
}

// Delete a holiday range (the backend cascades its dedupe notifications).
export function useDeleteBotHoliday(botId: number | null) {
  const invalidate = useInvalidateHolidays(botId);

  return useMutation({
    mutationFn: async (holidayId: number) => {
      if (!botId) throw new Error('Bot ID is required');
      await apiDelete(`/bots/${botId}/holidays/${holidayId}`);
      return holidayId;
    },
    onSuccess: invalidate,
  });
}
