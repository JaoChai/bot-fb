---
id: troubleshoot-003-connection-issues
title: Connection and Network Issues
impact: HIGH
impactDescription: "Network route or SSL issues break Neon DB, OpenRouter AI, R2 storage, or Reverb"
category: troubleshoot
tags: [troubleshoot, connection, database, network, timeout]
relatedRules: [health-002-component-checks, env-001-required-vars, cf-004-service-config]
---

## Symptom

- `SQLSTATE[08006]` / `server closed the connection unexpectedly`
- OpenRouter returns HTTP `403`
- WebSocket handshake fails or drops
- R2 upload/read fails

## Root Cause

1. Container placed in `OC`/`WNAM` (`sea08`, broken path to Neon) or `APAC` (`hkg`, OpenRouter 403)
2. `DB_PERSISTENT` accidentally enabled (`true`) or `DB_SSLMODE` not `require`
3. Invalid `DB_URL`, `OPENROUTER_API_KEY`, or `R2_*` secret
4. Missing `HOME="/tmp"` in `cloudflare/backend/supervisord.conf.tpl` causing `libpq` to fail reading `/root/.postgresql`

## Diagnosis

All commands below start from the repository root.

```bash
# 1. Verify container location and constraints
(
  cd cloudflare/backend && \
  npx cf containers applications get <BACKEND_APP_ID> -m live && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live
)

# 2. Check health endpoints
curl -sS https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime
```

Check `cf o11y telemetry query` (see [cf-003-log-analysis.md](cf-003-log-analysis.md)) for `SQLSTATE[08006]`, `OpenRouter`, `403`, or `Permission denied`.

## Solution

1. **Neon `SQLSTATE[08006]`:** Verify container is in `ENAM` (`tiers: [1, 2]`), `DB_PERSISTENT=false`, `DB_SSLMODE=require`, and `DB_EMULATE_PREPARES=true` in `cloudflare/backend/cloudflare.config.ts`.
2. **OpenRouter `403`:** Confirm container is in `ENAM` and **never** `APAC`.
3. **Cache / Queue:** Production does **not** use Redis — `CACHE_STORE=file` and `QUEUE_CONNECTION=database` are expected.
4. **Reverb WS:** Confirm `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8081`, `REVERB_SCHEME=http`, `REVERB_WS_HOSTS=ws.botjao.com`.

## Verification

- `/api/health` returns `200`, `/api/health/realtime` reports `broadcasting.live: true`, and `cf o11y` shows `0` connection errors.

## Prevention

- Never revert container region from `["ENAM"]`
- Keep `cloudflare/backend/tests/entrypoint.test.sh` verifying `user=www-data` and `HOME="/tmp"`

## Project-Specific Notes

**BotFacebook Context:**
- `Schedule::command('db:ping')->everyFourMinutes()` (`backend/routes/console.php`) keeps Neon warm
- External dependencies: OpenRouter, Jina (`JinaRerankerService`), LINE, Telegram, Cloudflare R2
