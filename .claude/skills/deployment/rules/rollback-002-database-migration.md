---
id: rollback-002-database-migration
title: Database Migration Safety and Recovery
impact: CRITICAL
impactDescription: "Unchecked production migrations or rollbacks can lock tables or cause data loss"
category: rollback
tags: [rollback, database, migration, neon, postgres]
relatedRules: [rollback-001-procedure, env-001-required-vars]
---

## Symptom

- A schema change broke the running application after deploy
- A migration failed mid-way on Neon PostgreSQL

## Root Cause

1. Destructive or non-backward-compatible migration deployed before code was ready
2. Running migration without testing on PostgreSQL (`pgvector/pgvector:0.8.7-pg17`) or staging first
3. Assuming container boot runs migrations (`RUN_MIGRATIONS_ON_BOOT=false` in live)

## Diagnosis

```bash
# Inspect migration files locally (read-only)
ls -la backend/database/migrations/

# Review backend/scripts/migrate-prod.php for the controlled migration procedure
```

## Solution

> **Approval Required:** Every production migration, schema change, or Neon point-in-time recovery requires explicit owner approval. Never run destructive SQL without approval.

1. **Prefer forward-fix migrations** over `migrate:rollback` when production data may have been written to new columns/tables.
2. **Use expand-and-contract pattern** for destructive changes (add column → deploy code → backfill → remove old column in a later PR).
3. **If data recovery is needed:** Use Neon branching / point-in-time restore (PITR) rather than ad-hoc manual edits on live tables.
4. **Never toggle `RUN_MIGRATIONS_ON_BOOT=true` in live `cloudflare.config.ts`.**

## Verification

- Confirm schema state and application `/api/health` (`200`) + `/api/health/realtime` (`200`)
- Confirm zero `SQLSTATE` errors in `cf o11y` logs (see [cf-003-log-analysis.md](cf-003-log-analysis.md)) and Sentry

## Prevention

- Test every migration against PostgreSQL CI (`backend-postgres-tests` in `.github/workflows/ci.yml`)
- Rehearse risky migrations on a Neon staging branch first

## Project-Specific Notes

**BotFacebook Context:**
- Production database is Neon PostgreSQL; `backend/composer.json` provides `composer run migrate:prod` (`backend/scripts/migrate-prod.php`)
- Never run migrations automatically via container startup
