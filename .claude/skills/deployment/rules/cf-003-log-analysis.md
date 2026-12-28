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
2. Wide time-range queries can hit the 1,000-row result cap and truncate critical events

## Diagnosis

All commands below start from the repository root.

```bash
# Discover query options for the installed cf version
(cd cloudflare/backend && npx cf o11y telemetry query --help)

# Query recent telemetry in short time windows (avoid truncated: true)
# Split by container instance ID when comparing old vs new versions during a rollout
```

Key log signals to check:
- Container boot: `boot: app_env=production ...` from `cloudflare/backend/entrypoint.sh`
- Supervisor startup: all programs `RUNNING` (`php-fpm`, `nginx`, `scheduler`, `queue-worker-llm`, `queue-worker-fast`, `reverb`)
- Queue jobs: `ProcessLINEWebhook`, `ProcessAggregatedMessages`, `ProcessCustomerFollowUps`, `ReconcileCustomerFollowUps` (`DONE` vs `FAIL`)
- Fatal signatures: `SQLSTATE[08006]`, `PHP Fatal`, `production.ERROR`, `TimeoutExceededException`, `SIGKILL`

## Solution

1. **Query short windows** (e.g. 5–15 minutes) so responses return `truncated: false`.
2. **Correlate with Sentry** (`mcp__sentry__search_issues`) for full PHP stack traces.
3. **Never paste raw customer messages, webhook payloads, tokens, or account IDs** into public issues, PRs, or repo docs.

## Verification

Confirm zero `SQLSTATE[08006]`, `PHP Fatal`, `production.ERROR`, and `SIGKILL` entries across the post-deploy observation window with `truncated: false`.

## Prevention

- Keep `observability: { logs: { enabled: true } }` enabled in `cloudflare/backend/cloudflare.config.ts`
- Always log structured IDs (`bot_id`, `room_id`, `exception_class`) without exception messages that may contain tokens or customer text

## Project-Specific Notes

**BotFacebook Context:**
- `bot-fb-backend` has Worker and Container observability enabled in `cloudflare/backend/cloudflare.config.ts`
- `bot-fb-frontend` has `observability: { enabled: false }` (static assets Worker)
