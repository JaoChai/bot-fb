---
id: metrics-002-slow-queries
title: Monitoring Slow Database Queries
impact: HIGH
impactDescription: "Slow PostgreSQL queries compound cross-region latency and stall queue workers"
category: metrics
tags: [metrics, database, neon, postgres, performance]
relatedRules: [metrics-001-api-response-time, metrics-003-resource-usage]
---

## Symptom

- API or background scan duration grows steadily
- `ProcessCustomerFollowUps` approaches its `240s` timeout
- High PostgreSQL CPU/IO on Neon

## Root Cause

1. Missing composite index on high-row tables (`messages`, `conversations`, `lead_recovery_logs`, `jobs`)
2. Sequential queries inside per-room loops instead of batched SQL/upserts
3. Unbounded table scans without `limit` or `chunkById`

## Diagnosis

```python
# Check slow queries on Neon (read-only)
mcp__neon__list_slow_queries(
  projectId='<neon-project-id>',
  minExecutionTime=500  # ms
)
```

Also inspect `cf o11y` logs for slow batch job durations (`ProcessCustomerFollowUps` should stay `<= 120s`).

## Solution

1. Run `EXPLAIN (ANALYZE, BUFFERS)` on a staging/local Postgres copy (including pgvector HNSW similarity queries on `document_chunks`, `messages`, and `rag_cache`; never run mutating SQL on live without approval).
2. Collapse repeated per-row queries into single statements or `upsert` (see `FollowUpSalesProjector` + `ProjectorQueryBudgetTest`).
3. Add targeted migrations/indexes via PR + approved migration run.

## Verification

Slow query duration drops below 100ms and batch jobs finish well within timeout.

## Prevention

- Test database-heavy code against PostgreSQL in CI (`backend-postgres-tests`)

## Project-Specific Notes

**BotFacebook Context:**
- Live database is Neon PostgreSQL (`pgvector` enabled for KB embeddings); `DB_EMULATE_PREPARES=true` and `DB_PERSISTENT=false`
