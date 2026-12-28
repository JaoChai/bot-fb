---
id: troubleshoot-002-slow-response
title: Slow Response and Queue Latency
impact: HIGH
impactDescription: "Slow API or blocked workers delay LINE customer replies and trigger job timeouts"
category: troubleshoot
tags: [troubleshoot, performance, slow, timeout, debugging]
relatedRules: [cf-006-scaling, troubleshoot-003-connection-issues]
---

## Symptom

- API responses exceed 2 seconds or LINE replies lag by 1–2 minutes
- Background jobs (`ProcessCustomerFollowUps`) approach or hit `$timeout`

## Root Cause

1. High per-item query count amplified by cross-region RTT between Cloudflare `ENAM` container and Neon Oregon
2. Long background job placed on a queue listened to by `queue-worker-llm` (`llm,webhooks,default`), blocking customer chat jobs
3. Missing database index or N+1 query
4. Slow external API call (OpenRouter / LINE / Jina)

## Diagnosis

1. **Check Neon slow queries:** `mcp__neon__list_slow_queries` (read-only).
2. **Check worker logs** via `cf o11y telemetry query` (see [cf-003-log-analysis.md](cf-003-log-analysis.md)): compare `ProcessLINEWebhook`, `ProcessAggregatedMessages`, and `ProcessCustomerFollowUps` durations.
3. **Check `/api/health/realtime`** for queue depth and `latency_ms`.

## Solution

1. **Reduce round-trip SQL queries** per loop iteration (e.g. combine queries and single-statement `upsert` as done in `FollowUpSalesProjector`, verified by `ProjectorQueryBudgetTest`).
2. **Keep long jobs on queue `low`** (`queue-worker-fast` only) so `queue-worker-llm` stays dedicated to chat replies.
3. **Ensure `$timeout` < `DB_QUEUE_RETRY_AFTER` (`360s`)** and external HTTP clients enforce explicit timeouts (`OPENROUTER_TIMEOUT=45`).

## Verification

- Measure endpoint latency and confirm `ProcessCustomerFollowUps` completes well under half its `240s` timeout (`<= 120s`) with zero `SIGKILL`.

## Prevention

- Add query-budget tests for periodic batch jobs
- Keep `ScanQueuePlacementTest` and `QueueRetryAfterTest` passing in CI

## Project-Specific Notes

**BotFacebook Context:**
- Production container sits in `ENAM` (`iad`) while Neon runs in AWS Oregon; per-query RTT matters for batch loops
