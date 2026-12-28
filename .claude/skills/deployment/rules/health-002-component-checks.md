---
id: health-002-component-checks
title: Component Health Checks (DB, Queue, Cache, Reverb)
impact: HIGH
impactDescription: "API can stay 200 while database queue, file cache, or Reverb (:8081) is broken"
category: health
tags: [health, database, queue, reverb, cache]
relatedRules: [health-001-endpoint-config, troubleshoot-003-connection-issues]
---

## Symptom

- HTTP API responds, but bot stops replying to LINE messages or admin UI stops updating in real time
- `/api/health/realtime` reports `broadcasting.live: false` or growing queue backlog

## Root Cause

1. `queue-worker-llm` or `queue-worker-fast` crashed or blocked
2. Reverb process (listening on `0.0.0.0:8081` inside the container; in-container app broadcasts to `127.0.0.1:8081`) stopped or unreachable
3. `scheduler` stopped updating `/var/www/html/storage/framework/health` snapshot
4. Neon PostgreSQL connection degraded (`SQLSTATE[08006]`)

## Diagnosis

All commands below start from the repository root.

```bash
# Inspect realtime & queue health snapshot
curl -sS https://api.botjao.com/api/health/realtime

# Inspect per-component latencies (database, cache, queue) and circuit_breakers (auth:sanctum)
curl -sS -H "Authorization: Bearer <token>" https://api.botjao.com/api/health/detailed

# Check container running state and recent logs
(cd cloudflare/backend && npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live)
```

Check these fields in `/api/health/realtime`:
- `checks.broadcasting.ok` and `checks.broadcasting.live` (must be `true`)
- `checked_at` / `age_seconds` (must be `<= 90`)
- `checks.queue.ok`, `queue.depth`, `failed_recent_5m`

## Solution

1. **Queue issues:** Inspect `cf o11y` logs (see [cf-003-log-analysis.md](cf-003-log-analysis.md)) for `TimeoutExceededException`, `SIGKILL`, or `production.ERROR`. Remember `QUEUE_CONNECTION=database` (not Redis).
2. **Cache/lock issues:** Remember `CACHE_STORE=file` on the singleton container (`storage/framework/cache/data`); verify all background processes run as `www-data` in `cloudflare/backend/supervisord.conf.tpl`.
3. **Reverb issues:** Verify `reverb` program is `RUNNING` in container logs and `wss://ws.botjao.com/app/<key>` returns `101`.
4. **DB issues:** Verify container region is `ENAM` (`tiers: [1, 2]`) and check Neon status.

## Verification

`/api/health` returns `200` and `/api/health/realtime` returns `status: "healthy"` with `broadcasting.live: true` and `failed_recent_5m: 0`.

## Prevention

- Never place long background jobs on queues consumed by `queue-worker-llm`
- Keep `DB_QUEUE_RETRY_AFTER=360` higher than every job's `$timeout`

## Project-Specific Notes

**BotFacebook Context:**
- Production uses `QUEUE_CONNECTION=database`, `CACHE_STORE=file`, `SESSION_DRIVER=cookie`, and `BROADCAST_CONNECTION=reverb`
