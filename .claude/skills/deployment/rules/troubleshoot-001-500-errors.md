---
id: troubleshoot-001-500-errors
title: Debugging Production 500 Errors
impact: CRITICAL
impactDescription: "HTTP 500 errors break admin UI and LINE webhook processing"
category: troubleshoot
tags: [troubleshoot, 500, error, production, debugging]
relatedRules: [cf-003-log-analysis, env-001-required-vars, rollback-001-procedure]
---

## Symptom

- `api.botjao.com` returns HTTP `500`
- LINE webhooks fail or admin UI actions show server error
- Sentry records a new unhandled exception

## Root Cause

1. Unhandled PHP exception or regression in latest deploy
2. Missing `plain_text` var in `cloudflare.config.ts` or missing Worker secret
3. Database schema mismatch (pending migration) or Neon connectivity error
4. File cache permission issue if a background process ran as `root` instead of `www-data`

## Diagnosis

1. **Check Sentry first:** `mcp__sentry__search_issues` → `get_issue_details` → `analyze_issue_with_seer`.
2. **Check Cloudflare Observability logs:** `cf o11y telemetry query` (see [cf-003-log-analysis.md](cf-003-log-analysis.md) for runnable syntax; use a short time window and filter for `ERROR` / `PHP Fatal` / `500`).
3. **Check health endpoints:**
   ```bash
   curl -sS -i https://api.botjao.com/api/health
   curl -sS https://api.botjao.com/api/health/realtime
   ```

## Solution

1. **If caused by a fresh deploy:** Consider [rollback-001-procedure](rollback-001-procedure.md) immediately (with approval / rollback criteria) to restore service before debugging deeply.
2. **If caused by a code bug:** Reproduce with a failing test in `backend/tests/`, fix in a PR branch, verify CI green, and deploy after approval.
3. **If caused by missing env/secret:** Add to `cloudflare/backend/cloudflare.config.ts` or update secret via `cf workers secrets update` (after approval) and rollout container.

## Verification

- `/api/health` returns `200`, affected endpoint returns expected `2xx`, and Sentry shows no new occurrences after deploy.

## Prevention

- Run full backend SQLite + PostgreSQL test suites in CI before merging
- Never turn `APP_DEBUG=true` on `live`

## Project-Specific Notes

**BotFacebook Context:**
- `LOG_CHANNEL=stack` with `LOG_STACK=stderr` and `LOG_LEVEL=warning` in live; Sentry captures exceptions via `SENTRY_LARAVEL_DSN`
