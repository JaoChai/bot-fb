<?php

namespace App\Console\Commands;

use App\Models\Bot;
use App\Services\LINEService;
use App\Services\Payment\TelegramAlertBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled LINE push quota watchdog (2026-12-30 incident: the monthly push
 * quota ran out silently and the bot 429'd for hours before anyone noticed).
 *
 * Alerts the owner via Telegram once per level (80% / full) per bot per
 * month, showing used/total. Reply messages are quota-free — only push
 * counts — but the fallback path and customer follow-ups still need push,
 * so the owner must know before the quota runs out.
 *
 * A failed quota read never alerts (no false alarms); disabled and
 * non-LINE bots are skipped; a missing Telegram target does not burn the
 * monthly slot.
 */
class CheckLineQuotaCommand extends Command
{
    protected $signature = 'line:quota-check';

    protected $description = 'Alert the owner via Telegram when a LINE bot\'s monthly push quota reaches 80% or is exhausted';

    private const LEVEL_80 = '80';

    private const LEVEL_FULL = 'full';

    public function handle(LINEService $line, TelegramAlertBotService $telegram): int
    {
        $bots = Bot::query()
            ->where('status', 'active')
            ->where('channel_type', 'line')
            ->get();

        foreach ($bots as $bot) {
            $this->checkBot($bot, $line, $telegram);
        }

        return Command::SUCCESS;
    }

    private function checkBot(Bot $bot, LINEService $line, TelegramAlertBotService $telegram): void
    {
        $quota = $line->followUpQuota($bot);

        if (! $quota['ok']) {
            // A failed read must never produce a false alert. LOG_LEVEL=warning
            // on the container swallows Log::info — the failure must be a
            // warning so it reaches the container log (brief item 2).
            Log::warning('LINE quota check skipped: quota read failed', [
                'bot_id' => $bot->id,
                'reason' => $quota['reason'] ?? 'unknown',
            ]);

            return;
        }

        if ($quota['type'] !== 'limited') {
            // 'none' = the account has no target limit for this month.
            return;
        }

        $limit = $quota['value'];
        $used = $quota['total_usage'];

        if (! is_int($limit) || $limit <= 0 || ! is_int($used)) {
            return;
        }

        // One line per bot per round (brief item 2): bot id, used/total and
        // percent — no secrets, no customer data. Goes to the command output,
        // which the schedule entry redirects to /dev/stderr → container log.
        $percent = $used / $limit * 100;
        $this->line(sprintf('line:quota-check bot=%d used=%d/%d (%s%%)', $bot->id, $used, $limit, number_format($percent, 1)));

        $level = $percent >= 100 ? self::LEVEL_FULL : ($percent >= 80 ? self::LEVEL_80 : null);

        if ($level === null) {
            return;
        }

        if (! $telegram->hasAlertTarget($bot)) {
            Log::debug('LINE quota alert: no Telegram target', [
                'bot_id' => $bot->id,
                'level' => $level,
            ]);

            return;
        }

        // Once per level per bot per month PER LIMIT: the key carries the
        // year-month (a new month starts fresh) AND the quota limit — so a
        // mid-month limit change re-arms the alert against the new quota.
        // The TTL only keeps the cache table from growing (end of month + 1h
        // buffer).
        $key = 'line_quota_alert:'.$bot->id.':'.$level.':'.$limit.':'.now()->format('Y-m');
        $ttlSeconds = (int) now()->diffInSeconds(now()->endOfMonth()->addHour());

        // Atomic reserve: Cache::add returns false when the slot is already
        // taken (an alert for this level+limit already went out this month).
        if (! Cache::add($key, 1, $ttlSeconds)) {
            return;
        }

        // Send the alert. If it does NOT go out (no target / Telegram down),
        // RELEASE the slot so the next run retries — a failed send must not
        // burn the month's alert (2026-12-30 incident class: the quota ran
        // out and the owner was never told).
        $sent = $telegram->notifyLineQuota($bot, $level, $used, $limit);

        if (! $sent) {
            Cache::forget($key);

            Log::warning('LINE quota alert NOT sent — slot released, next run will retry', [
                'bot_id' => $bot->id,
                'level' => $level,
                'used' => $used,
                'limit' => $limit,
            ]);

            return;
        }

        Log::info('LINE quota alert sent', [
            'bot_id' => $bot->id,
            'level' => $level,
            'used' => $used,
            'limit' => $limit,
        ]);
    }
}
