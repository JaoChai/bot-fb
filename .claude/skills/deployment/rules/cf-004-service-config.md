---
id: cf-004-service-config
title: Worker, Container, and Supervisord Configuration
impact: MEDIUM
impactDescription: "Misconfigured region, tiers, or supervisor workers causes DB disconnects, AI 403s, or chat delays"
category: cf
tags: [cloudflare, config, container, supervisord, region]
relatedRules: [cf-001-deploy-failure, env-001-required-vars, cf-006-scaling]
---

## Symptom

- OpenRouter returns HTTP `403` (container landed in `APAC`)
- Neon connections fail with `SQLSTATE[08006]` (container landed in `OC`/`WNAM` / `sea08`)
- `constraints.tiers` disappears after manual `cf containers applications edit`
- Queue workers or scheduler do not start on boot

## Root Cause

1. Wrong `constraints.regions` in `cloudflare/backend/cloudflare.config.ts` or manual edit omitting `tiers: [1, 2]`
2. Editing legacy `backend/Dockerfile` instead of live `cloudflare/backend/supervisord.conf.tpl`
3. Missing fail-closed flags (`ENABLE_SCHEDULER=true`, `ENABLE_QUEUE_WORKERS=true`, `FILESYSTEM_DISK=r2`)

## Diagnosis

All commands below start from the repository root.

```bash
(
  cd cloudflare/backend && \
  npx cf containers applications get <BACKEND_APP_ID> -m live && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live
)
```

Verify in repo files:
- `cloudflare/backend/cloudflare.config.ts`: `constraints: { regions: ["ENAM"] }`, `instanceType: "basic"`, `maxInstances: 1`
- `cloudflare/backend/supervisord.conf.tpl`: `queue-worker-llm` (`--queue=llm,webhooks,default`), `queue-worker-fast` (`--queue=webhooks,default,low`), `user=www-data`, `environment=HOME="/tmp"`

## Solution

1. **Keep `constraints.regions: ["ENAM"]`** in `cloudflare/backend/cloudflare.config.ts`. Never set `APAC`, `OC`, or `WNAM`.
2. **If `tiers` is ever missing on live** (only after approval or pre-approved post-deploy check), pass both `tiers` and `regions` together (from repository root):
   ```bash
   (cd cloudflare/backend && npx cf containers applications edit <BACKEND_APP_ID> -m live \
     --body '{"constraints":{"tiers":[1,2],"regions":["ENAM"]}}')
   ```
3. **Keep `RUN_MIGRATIONS_ON_BOOT=false`** so container restarts never run unapproved migrations.
4. **Always run background workers as `user=www-data` with `HOME="/tmp"`** so file cache permissions match `php-fpm` and `libpq` never probes `/root`.

## Verification

```bash
(
  cd cloudflare/backend && \
  npm test && \
  bash tests/entrypoint.test.sh && \
  npx cf containers applications get <BACKEND_APP_ID> -m live
)
```

## Prevention

- Run `cloudflare/backend/src/config.test.ts` and `entrypoint.test.sh` in CI on every PR
- Always inspect `cloudflare/backend/supervisord.conf.tpl` as the source of truth for live workers

## Project-Specific Notes

**BotFacebook Context:**
- `cloudflare/backend/entrypoint.sh` is fail-closed: non-production envs refuse to start workers/scheduler unless the staging DB contains `cloudflare_staging_guard`
