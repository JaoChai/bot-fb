---
id: logs-001-error-filtering
title: Error Filtering in Cloudflare Observability Logs
impact: HIGH
impactDescription: "Targeted telemetry queries locate root causes without hitting truncation limits"
category: logs
tags: [logs, cloudflare, cf, filtering, errors]
relatedRules: [logs-002-deploy-logs, logs-004-log-patterns]
---

## Symptom

- Need to isolate errors from normal container/Worker logs in production
- Broad queries hit `--limit` and omit events

## Root Cause

1. Querying too wide a time window in `cf o11y telemetry query`
2. Searching without filtering by worker/container instance or error keywords

## Diagnosis

All commands below start from the repository root.

```bash
# View supported query options in cf CLI
(cd cloudflare/backend && npx cf o11y telemetry query --help)
```

Search for these high-signal strings across 5–15 minute windows:
- `production.ERROR` / `PHP Fatal`
- `SQLSTATE[08006]` / `server closed the connection unexpectedly`
- `TimeoutExceededException` / `MaxAttemptsExceededException` / `SIGKILL`
- `OpenRouter` / `403`

## Solution

1. **Split queries into short time windows** (5–15 min) using the runnable `cf o11y telemetry query` command in [cf-003-log-analysis.md](../../deployment/rules/cf-003-log-analysis.md) and compare returned rows against `--limit` (if equal, narrow the window).
2. **Cross-reference with Sentry** (`mcp__sentry__search_issues`) to obtain full stack traces.
3. **Redact sensitive data** before sharing findings (never include customer text, tokens, or internal account IDs).

## Verification

Confirmed error count across the target time range with returned row count `< --limit`.

## Prevention

- Keep `LOG_LEVEL=warning` in live `cloudflare/backend/cloudflare.config.ts` so normal info noise does not crowd out errors

## Project-Specific Notes

**BotFacebook Context:**
- Container stdout/stderr is captured by Cloudflare Observability (`observability.logs.enabled: true`)
