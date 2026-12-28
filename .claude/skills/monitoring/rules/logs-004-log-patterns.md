---
id: logs-004-log-patterns
title: Production Log Patterns
impact: MEDIUM
impactDescription: "Recognizing key application log lines speeds up incident triage"
category: logs
tags: [logs, patterns, cloudflare, queue, reverb]
relatedRules: [logs-001-error-filtering, logs-002-deploy-logs]
---

## Symptom

- Unclear which log lines indicate healthy operation vs silent failure

## Root Cause

1. Different components (`nginx`, `php-fpm`, `scheduler`, `queue-worker-llm`, `queue-worker-fast`, `reverb`) all stream to container stdout/stderr

## Diagnosis

Review [LOG_PATTERNS.md](../LOG_PATTERNS.md) and query `cf o11y telemetry query` (see [cf-003-log-analysis.md](../../deployment/rules/cf-003-log-analysis.md)) for:
- **Healthy webhook:** `POST /index.php 200` → `ProcessLINEWebhook ... DONE` → `ProcessAggregatedMessages ... DONE`
- **Healthy follow-up scan:** `ReconcileCustomerFollowUps ... DONE` (~10s) and `ProcessCustomerFollowUps ... DONE` (`<= 120s` on `queue-worker-fast_00`)
- **Failure indicators:** `SQLSTATE[08006]`, `TimeoutExceededException`, `SIGKILL`, `OpenRouter ... 403`, `production.ERROR`

## Solution

Correlate container log timestamps (UTC in Cloudflare telemetry vs Asia/Bangkok in Laravel app timestamps) with Sentry issues and `/api/health/realtime` snapshots.

## Verification

Confirmed expected `DONE` lines and `0` error signatures in `cf o11y` with returned row count `< --limit`.

## Prevention

- Never log customer message bodies or secrets; log structured IDs and exception class names only

## Project-Specific Notes

**BotFacebook Context:**
- `Follow-up scan` (`ProcessCustomerFollowUps.php`) is `Log::info` (filtered out on live `LOG_LEVEL=warning`); live `cf o11y` shows `Follow-up scan room failed` (`Log::warning`) plus queue worker start/`DONE` lines on stdout
