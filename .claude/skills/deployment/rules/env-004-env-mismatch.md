---
id: env-004-env-mismatch
title: Environment Mode Mismatch (Live vs Staging)
impact: MEDIUM
impactDescription: "Deploying the wrong mode or pointing staging at production DB risks customer data"
category: env
tags: [environment, staging, production, debugging]
relatedRules: [env-003-config-sync, cf-004-service-config]
---

## Symptom

- `npm run deploy` fails with `Refusing bare deploy`
- Staging container boots with `GUARD: forcing ENABLE_SCHEDULER/ENABLE_QUEUE_WORKERS off`
- Staging app hits production CORS/domain or wrong cache prefix

## Root Cause

1. Missing explicit `-m live` or `-m staging` mode flag
2. Staging DB branch is missing the `cloudflare_staging_guard` sentinel table (`marker = 'cf-staging'`)
3. Wrong `CACHE_PREFIX` or `CORS_ALLOWED_ORIGINS` between modes

## Diagnosis

All commands below start from the repository root.

```bash
# Check mode definitions in cloudflare.config.ts
grep -n -E 'case "|workerName|domains|APP_ENV|CACHE_PREFIX' cloudflare/backend/cloudflare.config.ts

# Test entrypoint fail-closed behavior locally
bash cloudflare/backend/tests/entrypoint.test.sh
```

## Solution

1. **Always specify the exact mode script:**
   - Staging: `npm run deploy:staging` (`-m staging`)
   - Live (only after explicit owner approval): `npm run deploy:live` (`-m live`)
2. **For staging DB setup:** Follow section 4 of [cloudflare/README.md](../../../../cloudflare/README.md) to create `cloudflare_staging_guard` **only on the staging Neon branch** and run `cloudflare/scripts/sanitize-staging-db.sql`. **Never** create that sentinel table on production.
3. **Verify staging never receives production secrets** such as `MHHA_ACC_DATABASE_URL`.

## Verification

- `staging` serves `cf-api.botjao.com` / `cf-ws.botjao.com` / `cf-app.botjao.com` with `APP_ENV=staging` and `CACHE_PREFIX=botfb_cf_staging_`
- `live` serves `api.botjao.com` / `ws.botjao.com` / `www.botjao.com` with `APP_ENV=production` and `CACHE_PREFIX=botfb_cf_`

## Prevention

- Keep the bare `deploy` script failing fast in both `cloudflare/backend/package.json` and `cloudflare/frontend/package.json`
- Keep the fail-closed staging sentinel guard in `cloudflare/backend/entrypoint.sh`

## Project-Specific Notes

**BotFacebook Context:**
- `staging` has no keep-warm cron trigger in `cloudflare/backend/cloudflare.config.ts`; `live` runs `* * * * *`
