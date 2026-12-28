---
id: cf-003-log-analysis
title: Cloudflare Observability Log Analysis
impact: HIGH
impactDescription: "Without structured log queries, production issues take much longer to diagnose"
category: cf
tags: [cloudflare, cf, logs, observability, debugging]
relatedRules: [troubleshoot-001-500-errors, cf-001-deploy-failure]
---

## Symptom

- Production error occurred but cause is unclear
- Need to verify queue worker completion (`ProcessCustomerFollowUps`, `ProcessLINEWebhook`) or boot sequence
- Need to confirm no `SQLSTATE[08006]`, `OpenRouter 403`, or `SIGKILL` occurred after deploy

## Root Cause

1. Logs are emitted to `stderr`/`stdout` inside the Cloudflare container (`LOG_CHANNEL=stack`, `LOG_STACK=stderr`, `LOG_LEVEL=warning`) and collected by Cloudflare Workers Observability
2. Wide time-range queries can reach `--limit` (default `50`; `1000` works in live queries, while `2001` returns HTTP `400` — exact ceiling between `1000` and `2001` is unverified) and omit older events

## Diagnosis

All commands below start from the repository root.

```bash
# Query live container/worker events from the last 15 minutes (run from repo root)
(
  cd cloudflare/backend && NOW=$(date +%s) && \
  npx cf o11y telemetry query -m live --query-id adhoc --view events --limit 1000 \
    --timeframe-from "$((NOW - 900))000" --timeframe-to "${NOW}000" \
    --parameters-filters '[{"key":"$metadata.message","operation":"includes","type":"string","value":"DONE"}]'
)
```

```bash
# Discover all query options for the installed cf version
(cd cloudflare/backend && npx cf o11y telemetry query --help)
```

Query constraints (verified against the installed `cf` CLI):
- `--query-id` is required when running non-interactively (omitting it fails with `--query-id is required`).
- Provide at least one `--parameters-filters` or `--parameters-datasets` filter; omitting both passes `--dry-run` but returns HTTP `400` at runtime.
- Filtering by `$metadata.service` = `bot-fb-backend` returns Worker logs only and excludes container logs.
- Split or filter by container instance using key `$containers.container.id` (useful during rollout swaps).
- `--limit` defaults to `50`; `1000` succeeds in live queries and `2001` returns HTTP `400` (exact ceiling between `1000` and `2001` is unverified).
- The API response has no `truncated` field; compare the returned event count against `--limit` — if `count == --limit`, treat the result as potentially incomplete and narrow the timeframe.

Key log signals to check:
- Container boot: `boot: app_env=production ...` from `cloudflare/backend/entrypoint.sh`
- Supervisor startup: all programs `RUNNING` (`php-fpm`, `nginx`, `scheduler`, `queue-worker-llm`, `queue-worker-fast`, `reverb`)
- Queue jobs: `ProcessLINEWebhook`, `ProcessAggregatedMessages`, `ProcessCustomerFollowUps`, `ReconcileCustomerFollowUps` (`DONE` vs `FAIL`)
- Fatal signatures: `SQLSTATE[08006]`, `PHP Fatal`, `production.ERROR`, `TimeoutExceededException`, `SIGKILL`

## Solution

1. **Query short windows** (e.g. 5–15 minutes) and compare returned event count against `--limit` (if equal, narrow the window).
2. **Correlate with Sentry** (`mcp__sentry__search_issues`) for full PHP stack traces.
3. **Never paste raw customer messages, webhook payloads, tokens, or account IDs** into public issues, PRs, or repo docs.

## Verification

Confirm zero `SQLSTATE[08006]`, `PHP Fatal`, `production.ERROR`, and `SIGKILL` entries across the post-deploy observation window with returned event count `< --limit`.

## Prevention

- Keep `observability: { logs: { enabled: true } }` enabled in `cloudflare/backend/cloudflare.config.ts`
- Always log structured IDs (`bot_id`, `room_id`, `exception_class`) without exception messages that may contain tokens or customer text

## Project-Specific Notes

**BotFacebook Context:**
- `bot-fb-backend` has Worker and Container observability enabled in `cloudflare/backend/cloudflare.config.ts`
- `bot-fb-frontend` has `observability: { enabled: false }` (static assets Worker)
