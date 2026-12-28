---
id: health-002-service-checks
title: Service Component Checks
impact: HIGH
impactDescription: "Checking individual services isolates DB, queue, file cache, Reverb, or external API failures"
category: health
tags: [health, database, queue, reverb, cloudflare]
relatedRules: [health-001-endpoint-setup, metrics-003-resource-usage]
---

## Symptom

- One subsystem (Neon DB, queue workers, Reverb WebSocket, or OpenRouter) degrades while HTTP API stays up

## Root Cause

1. Neon connection drop (`SQLSTATE[08006]`) or wrong container region
2. `queue-worker-llm` or `queue-worker-fast` blocked/killed
3. Reverb process (`0.0.0.0:8081` inside the container; in-container app broadcasts to `127.0.0.1:8081`) stopped
4. External API (OpenRouter, LINE, Telegram) returning errors or timing out

## Diagnosis

All commands below start from the repository root.

```bash
# Check realtime & queue health snapshot
curl -sS https://api.botjao.com/api/health/realtime

# Check authenticated component latencies & circuit_breakers (auth:sanctum)
curl -sS -H "Authorization: Bearer <token>" https://api.botjao.com/api/health/detailed

# Check container instance state & region
(
  cd cloudflare/backend && \
  npx cf containers applications get <BACKEND_APP_ID> -m live && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live
)
```

## Solution

Verify each real production dependency:
1. **Database (Neon PostgreSQL):** Check `/api/health` (`200`), container region `ENAM` (`tiers: [1, 2]`), and `mcp__neon__list_slow_queries`.
2. **Queue (`QUEUE_CONNECTION=database`):** Check `checks.queue` in `/api/health/realtime` and inspect `jobs` / `failed_jobs` via read-only Neon SQL (never assume Redis).
3. **Cache (`CACHE_STORE=file`):** Single-container file cache in `storage/framework/cache/data`; check logs for `Permission denied` or disk errors.
4. **WebSocket (Reverb):** Check `checks.broadcasting.live: true` and `ws.botjao.com/app/probe` (`426`).
5. **External APIs & Circuit Breakers (OpenRouter / LINE):** Inspect `circuit_breakers` in `GET /api/health/detailed` and Sentry warnings/breadcrumbs emitted by `backend/app/Services/ResilienceMetricsService.php`, plus `cf o11y` logs for `403` (wrong region) or timeouts.

## Verification

`/api/health` (`200`), `/api/health/realtime` (`status: "healthy"`), and `0` component errors in `cf o11y` logs (see [cf-003-log-analysis.md](../../deployment/rules/cf-003-log-analysis.md)).

## Prevention

- Never run unapproved changes on live services; treat monitoring checks as strictly read-only

## Project-Specific Notes

**BotFacebook Context:**
- Production does not use Redis; queue is `database`, cache is `file`, sessions are `cookie`
