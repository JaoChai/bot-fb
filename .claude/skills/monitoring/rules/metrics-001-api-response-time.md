---
id: metrics-001-api-response-time
title: Monitoring API Response Time
impact: HIGH
impactDescription: "High API latency degrades admin UX and risks LINE webhook timeout cutoffs"
category: metrics
tags: [metrics, performance, latency, sentry, cloudflare]
relatedRules: [metrics-002-slow-queries, alerts-002-performance-alerts]
---

## Symptom

- API requests exceed 2 seconds or `/api/health` latency spikes
- Admin UI feels sluggish or LINE webhooks time out

## Root Cause

1. Cross-region DB RTT multiplied by N+1 queries (Cloudflare `ENAM` container talking to Neon Oregon)
2. Slow external API call (OpenRouter / LINE) on request path
3. Cold container start (keep-warm cron failing)
4. Heavy synchronous work instead of queued job

## Diagnosis

```bash
# Measure live /api/health timing
curl -sS -o /dev/null -w "http=%{http_code} total=%{time_total}s\n" https://api.botjao.com/api/health
```

Also inspect:
- Sentry performance transactions (`mcp__sentry__search_events`, `SENTRY_TRACES_SAMPLE_RATE=0.1`)
- Neon slow queries (`mcp__neon__list_slow_queries`)
- Container region (from repo root: `(cd cloudflare/backend && npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live)` — must be `ENAM`)

## Solution

1. Eliminate N+1 queries and reduce round-trip statements per request/job.
2. Offload AI calls and heavy processing to database queue (`llm` or `low`).
3. Verify keep-warm cron (`* * * * *`) is keeping `BackendContainer` warm.

## Verification

`/api/health` responds steadily (`200`) and p95 latency stays within target in Sentry.

## Prevention

- Keep `SENTRY_TRACES_SAMPLE_RATE=0.1` enabled in `cloudflare/backend/cloudflare.config.ts`
- Add query-budget tests for hot endpoints and batch jobs

## Project-Specific Notes

**BotFacebook Context:**
- LINE webhook cold-start tolerance is tight (~1.8s), which is why `bot-fb-backend` uses a 1-minute keep-warm cron (`cloudflare/backend/src/index.ts`)
