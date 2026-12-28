---
id: health-001-endpoint-setup
title: Health Check Endpoints
impact: HIGH
impactDescription: "Health endpoints confirm API, Neon DB, Reverb, and database queue availability"
category: health
tags: [health, endpoints, monitoring, cloudflare]
relatedRules: [health-002-service-checks, alerts-001-error-alerts]
---

## Symptom

- Unable to verify whether API, DB, Reverb, or queue workers are healthy
- Hitting `https://api.botjao.com/health` returns 404 (wrong path)

## Root Cause

1. Checking wrong health path instead of `/api/health` and `/api/health/realtime`
2. Not waiting 60–90s after a fresh container boot for `health:check-realtime` to write its first snapshot

## Diagnosis

```bash
# Backend API + DB health
curl -sS -w "\nHTTP %{http_code}\n" https://api.botjao.com/api/health

# Backend Reverb + database queue health snapshot
curl -sS -w "\nHTTP %{http_code}\n" https://api.botjao.com/api/health/realtime

# Frontend Worker health
curl -sS -w "\nHTTP %{http_code}\n" https://www.botjao.com/health

# Authenticated detailed diagnostics (requires auth:sanctum Bearer token)
curl -sS -H "Authorization: Bearer <token>" https://api.botjao.com/api/health/detailed
```

## Solution

1. **Use all three public endpoints** for uptime/deploy checks, plus `/api/health/detailed` when authenticated debugging is needed:
   - `https://api.botjao.com/api/health` → checks Laravel + Neon PostgreSQL
   - `https://api.botjao.com/api/health/realtime` → reads snapshot written every minute by `health:check-realtime` (`backend/routes/console.php`) covering Reverb (`broadcasting.live`) and database queue (`checks.queue`)
   - `https://api.botjao.com/api/health/detailed` (`auth:sanctum`, `HealthController::detailed`) → returns per-component `checks` (`database`, `cache`, `queue` latencies/errors) and `circuit_breakers` statuses (`200` if `healthy`, else `503`)
   - `https://www.botjao.com/health` → confirms `bot-fb-frontend` Worker responds `{"status":"ok"}`
2. **Internal container liveness:** `GET /up` is used by the Cloudflare Worker keep-warm cron (`* * * * *`) and container `HEALTHCHECK`.

## Verification

All three public health endpoints return HTTP `200`, and `/api/health/realtime` reports `status: "healthy"`, `broadcasting.live: true`, `age_seconds <= 90`.

## Prevention

- Keep `.github/workflows/ci.yml` (`post-deploy-smoke`) verifying `/api/health`, `/api/health/realtime`, and `www.botjao.com/health`

## Project-Specific Notes

**BotFacebook Context:**
- `health:check-realtime` runs inline every minute (never queued) and writes to `/var/www/html/storage/framework/health`
