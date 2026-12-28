---
id: health-003-monitoring-setup
title: Production Monitoring and Keep-Warm Setup
impact: MEDIUM
impactDescription: "Without active observability and keep-warm pings, cold starts and silent outages go unnoticed"
category: health
tags: [monitoring, cloudflare, sentry, cron, health]
relatedRules: [health-001-endpoint-config, cf-003-log-analysis]
---

## Symptom

- LINE webhook hits cold-start latency (`>1.8s` cutoff)
- Background outages are only discovered when users report silence

## Root Cause

1. Keep-warm cron trigger (`* * * * *`) missing or disabled on `bot-fb-backend` live Worker
2. Observability disabled in `cloudflare.config.ts` or Sentry DSN missing
3. Confusing GitHub `post-deploy-smoke` with continuous uptime monitoring (it only runs on push to `main`)

## Diagnosis

```bash
# Confirm cron trigger is declared for live in cloudflare/backend/cloudflare.config.ts
grep -n 'triggers.scheduled' cloudflare/backend/cloudflare.config.ts

# Check live health endpoints
curl -sS https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime
```

## Solution

1. **Keep-warm cron:** Maintain `triggers.scheduled({ schedule: "* * * * *" })` on `bot-fb-backend` (`live`), which calls `ping()` → `GET /up` inside `BackendContainer` (`cloudflare/backend/src/index.ts`).
2. **Observability:** Keep `observability: { enabled: true }` (Worker) and `observability: { logs: { enabled: true } }` (Container) in `cloudflare/backend/cloudflare.config.ts`.
3. **Sentry:** Keep `SENTRY_LARAVEL_DSN` configured as a `secret_text` binding and check Sentry after every deploy.
4. **External alerting:** Note that GitHub's `post-deploy-smoke` only checks health once on push to `main`; use dedicated monitoring/alerts for continuous 24/7 outage detection.

## Verification

Confirm `cf o11y` receives live container logs, Sentry receives events, and `/api/health/realtime` stays `age_seconds <= 90`.

## Prevention

- Never enable keep-warm cron on `staging` unless intentionally needed (kept off in `cloudflare.config.ts`)
- Never deploy `bot-fb-backend` live with `observability.logs.enabled: false`

## Project-Specific Notes

**BotFacebook Context:**
- `BackendContainer` sets `INACTIVITY_TIMEOUT_MS = 10 * 60 * 1000`, re-armed every minute by the keep-warm cron
