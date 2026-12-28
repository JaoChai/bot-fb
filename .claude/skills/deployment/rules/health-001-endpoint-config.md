---
id: health-001-endpoint-config
title: Health Endpoint Configuration
impact: HIGH
impactDescription: "Checking the wrong URL or ignoring /api/health/realtime misses silent worker/Reverb outages"
category: health
tags: [health, endpoint, cloudflare, verification]
relatedRules: [cf-001-deploy-failure, health-002-component-checks, cf-005-domain-setup]
---

## Symptom

- `curl https://api.botjao.com/health` returns 404 (wrong path — backend route is `/api/health`)
- `/api/health` is 200 while Reverb or queue workers are degraded
- `/api/health/realtime` briefly appears stale right after a container restart

## Root Cause

1. Using outdated `/health` path on `api.botjao.com` instead of `/api/health` and `/api/health/realtime`
2. Checking `/api/health/realtime` before the first minute tick of `health:check-realtime` completes (wait `60–90s` after container boot)

## Diagnosis

```bash
# 1. Backend API + DB health
curl -sS -w "\nHTTP %{http_code}\n" https://api.botjao.com/api/health

# 2. Backend Reverb + Queue snapshot (produced every minute by scheduler)
curl -sS -w "\nHTTP %{http_code}\n" https://api.botjao.com/api/health/realtime

# 3. Frontend Worker health
curl -sS -w "\nHTTP %{http_code}\n" https://www.botjao.com/health

# 4. Authenticated detailed health (requires auth:sanctum Bearer token)
curl -sS -H "Authorization: Bearer <token>" https://api.botjao.com/api/health/detailed
```

## Solution

Always verify the public health layers after deploy or during incident triage, and use `/api/health/detailed` for authenticated debugging:
1. Container internal boot probe: `GET /up` (`cloudflare/backend/Dockerfile`, used by Worker `waitForReady` and keep-warm cron).
2. Backend DB health: `GET https://api.botjao.com/api/health` → `200` (returns `status` + `timestamp`; `503` if unhealthy).
3. Backend realtime & queue health: `GET https://api.botjao.com/api/health/realtime` → `200` with `status: "healthy"`, `checks.broadcasting.live: true`, `checks.queue.ok: true`, `age_seconds <= 90` (after waiting 60–90s post-boot).
4. Backend detailed diagnostics (`auth:sanctum`, `backend/routes/api.php`): `GET https://api.botjao.com/api/health/detailed` → returns per-component `checks` (`database`, `cache`, `queue` with latencies and error details) plus `circuit_breakers` statuses (`200` if `healthy`, else `503`).
5. Frontend health: `GET https://www.botjao.com/health` → `200` (`{"status":"ok"}`).

## Verification

All live endpoints return HTTP `200`, plus `ws.botjao.com/apps/1/channels` returns `404` and `ws.botjao.com/app/probe` returns `426`.

## Prevention

- Keep `.github/workflows/ci.yml` (`post-deploy-smoke`) aligned with `/api/health`, `/api/health/realtime`, and `www.botjao.com/health`
- Never report realtime health as failed before waiting 60–90s after a fresh container boot

## Project-Specific Notes

**BotFacebook Context:**
- `health:check-realtime` runs inline every minute (`backend/routes/console.php`) and writes snapshots to `/var/www/html/storage/framework/health`
