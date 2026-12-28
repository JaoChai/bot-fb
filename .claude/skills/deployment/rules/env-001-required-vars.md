---
id: env-001-required-vars
title: Missing Required Environment Variables
impact: CRITICAL
impactDescription: "Application fails to start or silently blocks features without required vars/secrets"
category: env
tags: [environment, variables, config, production]
relatedRules: [cf-001-deploy-failure, env-002-secrets-management, env-003-config-sync]
---

## Symptom

- Container refuses to boot (`FATAL: APP_ENV=production requires FILESYSTEM_DISK=r2`)
- Follow-up scan exits silently (`admin_url_missing`)
- Database, OpenRouter, R2, or WebSocket calls fail with missing config

## Root Cause

1. Non-secret var omitted from `cloudflare/backend/cloudflare.config.ts` (`cf 1.1.0` sends `keepVars: false`, so omitted `plain_text` vars are removed on deploy)
2. Secret not uploaded via `cf workers secrets update`
3. Typo in variable name or set on wrong Worker/mode (`live` vs `staging`)

## Diagnosis

All commands below start from the repository root.

```bash
# Run config contract tests (asserts all required plain_text vars are declared)
(cd cloudflare/backend && npm test)

# Dry-run deploy to compare plain_text vars and secret bindings without deploying
(cd cloudflare/backend && npx cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate --dry-run)
```

## Solution

> **Approval Required:** Changing production env vars or secrets requires explicit owner approval.

1. **Non-secret vars (`plain_text`):** Declare in `cloudflare/backend/cloudflare.config.ts` under the appropriate `mode` (`live` / `staging` / `staging-rehearsal`) and update `cloudflare/backend/src/config.test.ts`.
   - Critical live vars include: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://api.botjao.com`, `DB_CONNECTION=pgsql`, `DB_PERSISTENT=false`, `DB_QUEUE_RETRY_AFTER=360`, `QUEUE_CONNECTION=database`, `QUEUE_LLM_SPLIT_ENABLED=true`, `CACHE_STORE=file`, `SESSION_DRIVER=cookie`, `FILESYSTEM_DISK=r2`, `RUN_MIGRATIONS_ON_BOOT=false`, `ENABLE_SCHEDULER=true`, `ENABLE_QUEUE_WORKERS=true`, `BROADCAST_CONNECTION=reverb`, `REVERB_WS_HOSTS=ws.botjao.com`, and **`CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL=https://www.botjao.com`** (never remove).
2. **Secrets (`secret_text`):** Upload via `stdin` from repository root (never CLI args, never committed):
   ```bash
   (cd cloudflare/backend && printf '%s' "$VALUE" | npx cf workers secrets update <NAME> -m live --worker bot-fb-backend --type secret_text)
   ```
   Required live secret names (see [cloudflare/README.md](../../../../cloudflare/README.md)): `APP_KEY`, `DB_URL`, `MHHA_ACC_DATABASE_URL`, `OPENROUTER_API_KEY`, `JINA_API_KEY`, `SENTRY_LARAVEL_DSN`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT`, `R2_URL`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `FACEBOOK_APP_SECRET`, `TELEGRAM_ALERT_WEBHOOK_SECRET`.
3. **Restart/rollout container** after env or secret changes (`src/index.ts` forwards env at container start).

## Verification

```bash
curl -sS https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime
```

## Prevention

- Never remove `plain_text` vars from `cloudflare.config.ts` without checking every caller in `backend/`
- Keep `cloudflare/backend/src/config.test.ts` updated with required var assertions

## Project-Specific Notes

**BotFacebook Context:**
- `CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL` is still required by `FollowUpCapabilities` (`admin_url_missing` gate) even though Telegram cards no longer display the room link
