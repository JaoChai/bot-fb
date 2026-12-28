# Production Troubleshooting Guide (Cloudflare + Neon)

Quick diagnostic workflows for `bot-fb` running on Cloudflare Workers & Containers and Neon PostgreSQL.

## Decision Tree

```
Production Issue
│
├── 500 Internal Server Error
│   ├── 1. Check Sentry unresolved issues
│   ├── 2. Query Cloudflare logs (cf o11y telemetry query — see rules/cf-003-log-analysis.md)
│   ├── 3. Verify plain_text vars in cloudflare/backend/cloudflare.config.ts
│   └── 4. Verify secrets are present (never print values)
│
├── 502 / 503 Container Unavailable
│   ├── 1. Inspect container status (cf containers applications instances list)
│   ├── 2. Check boot/supervisord logs via cf o11y telemetry query
│   └── 3. Confirm /up answers 200 inside container
│
├── Slow Responses / Timeout
│   ├── 1. Check container location (must be ENAM, not APAC/OC/WNAM)
│   ├── 2. Check Neon slow queries (mcp__neon__list_slow_queries)
│   ├── 3. Check queue isolation (queue-worker-llm vs queue-worker-fast)
│   └── 4. Check OpenRouter latency/errors in logs
│
├── Database Connection Errors (SQLSTATE 08006)
│   ├── 1. Verify container region is ENAM + tiers [1, 2]
│   ├── 2. Confirm DB_PERSISTENT=false and DB_SSLMODE=require
│   └── 3. Check Neon project health
│
├── Follow-up Scan Not Running / Failing
│   ├── 1. Verify CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL is set in cloudflare.config.ts
│   ├── 2. Check ProcessCustomerFollowUps runs on queue `low` (queue-worker-fast)
│   └── 3. Confirm job $timeout (240s) < DB_QUEUE_RETRY_AFTER (360s)
│
└── WebSocket / Reverb Disconnected
    ├── 1. Check GET https://api.botjao.com/api/health/realtime (broadcasting.live)
    ├── 2. Check GET https://ws.botjao.com/apps/1/channels (404) & /app/probe (426)
    └── 3. Confirm REVERB_WS_HOSTS=ws.botjao.com and reverb process RUNNING
```

## Quick Health Verification

All commands below start from the repository root.

```bash
# Backend DB health (public)
curl -sS -i https://api.botjao.com/api/health

# Backend detailed health (authenticated via auth:sanctum: checks DB/cache/queue latencies + circuit_breakers)
curl -sS -H "Authorization: Bearer <token>" https://api.botjao.com/api/health/detailed

# Backend realtime & queue snapshot (wait 60-90s after deploy for first tick)
curl -sS https://api.botjao.com/api/health/realtime

# Frontend Worker health
curl -sS https://www.botjao.com/health

# WS edge routing checks
curl -sS -o /dev/null -w "%{http_code}\n" https://ws.botjao.com/apps/1/channels  # expect 404
curl -sS -o /dev/null -w "%{http_code}\n" https://ws.botjao.com/app/probe       # expect 426
```

## Common Build Failures

### TypeScript Interface Not Matching Backend Model

- **Symptom:** Frontend build (`tsc -b && vite build`) fails with `Property 'x' does not exist on type 'Y'`.
- **Root cause:** A backend model or API response adds a field, while the frontend TypeScript types in `frontend/src/types/api.ts` (or generated contract types in `frontend/src/types/generated/auth-chat.ts` from `contracts/openapi.yaml`) have not been updated yet.
- **Fix (from repository root):**
  1. Check the backend model/resource or `contracts/openapi.yaml` for the added fields.
  2. Update the matching interface in `frontend/src/types/api.ts` (and update `contracts/openapi.yaml` when the contract covers that endpoint).
  3. Regenerate and verify types + production build:
     ```bash
     (cd frontend && npm run contract:generate && npm run contract:check && npm run build)
     ```

## Common Failure Signatures

| Signature | Likely Cause | Action |
|-----------|--------------|--------|
| `SQLSTATE[08006]` / `server closed the connection unexpectedly` | Container placed in bad network path (`sea08`/`OC`/`WNAM`) or Neon drop | Verify `constraints.regions == ["ENAM"]` and `tiers == [1, 2]` |
| OpenRouter HTTP `403` | Container routed through blocked region (`APAC`/`hkg`) | Keep `constraints.regions: ["ENAM"]` |
| `admin_url_missing` in follow-up gate | `CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL` missing from `cloudflare.config.ts` | Restore in `cloudflare/backend/cloudflare.config.ts` via PR + approved deploy |
| `TimeoutExceededException` on scan job | Scan exceeded `$timeout` or query count regressed | Inspect projector query budget and worker logs (`queue-worker-fast`) |
| `Permission denied` on `storage/framework/cache` | Worker/reverb running as wrong user | Confirm `user=www-data` in `cloudflare/backend/supervisord.conf.tpl` |
