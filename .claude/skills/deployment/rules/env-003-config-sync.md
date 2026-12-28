---
id: env-003-config-sync
title: Environment Config Sync and Container Restart
impact: MEDIUM
impactDescription: "Updated Worker env vars or secrets do not reach a running container until it restarts"
category: env
tags: [environment, config, sync, production]
relatedRules: [env-001-required-vars, env-004-env-mismatch, cf-004-service-config]
---

## Symptom

- A var or secret was updated on Cloudflare, yet Laravel still behaves with the old value
- Staging and live drift in plain-text configuration

## Root Cause

1. `cloudflare/backend/src/index.ts` forwards Worker `env` into the container at `container.start({ env })` — updating a var/secret alone does not restart an already-running container
2. Laravel caches config at container boot (`php artisan config:cache` in `cloudflare/backend/entrypoint.sh`)
3. `plain_text` vars were changed manually outside `cloudflare.config.ts` and wiped on the next `cf deploy` (`keepVars: false`)

## Diagnosis

All commands below start from the repository root.

```bash
# Compare config.ts output against live bindings via dry-run
(cd cloudflare/backend && npx cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate --dry-run)

# Check the boot log line emitted by entrypoint.sh after restart:
# boot: app_env=... registration_open=... db_persistent=...
```

## Solution

> **Approval Required:** Deploying or restarting production containers requires explicit owner approval.

1. **Treat `cloudflare/backend/cloudflare.config.ts` as the single source of truth** for all non-secret vars.
2. **Apply changes through a PR** + `npm run deploy:live` (uses `--containers-rollout immediate --durable-objects-code-update-mode immediate` so the container restarts and re-runs `php artisan config:cache`).
3. **Never rely on out-of-band plain-text var edits** in Cloudflare Dashboard without syncing `cloudflare.config.ts`.

## Verification

Confirm container `started_at` is newer than the deploy time (`cf containers applications instances list`) and `boot: app_env=production ...` appears in `cf o11y` logs.

## Prevention

- Keep `cloudflare/backend/src/config.test.ts` validating live and staging env maps
- Run `--dry-run` before every deploy to catch unintended var diffs

## Project-Specific Notes

**BotFacebook Context:**
- `entrypoint.sh` runs `config:cache`, `event:cache`, and `route:cache` on every boot (never `php artisan optimize`, because this API has no `resources/views` directory)
