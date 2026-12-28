---
id: cf-001-deploy-failure
title: Cloudflare Deployment Failure
impact: CRITICAL
impactDescription: "Failed deploy or container rollout can leave production degraded or stale"
category: cf
tags: [cloudflare, cf, deploy, failure, production]
relatedRules: [cf-002-build-error, troubleshoot-001-500-errors, rollback-001-procedure]
---

## Symptom

- `npm run deploy:live` (`cf deploy -m live ...`) exits non-zero
- Worker uploads but container rollout fails or stays stuck
- `/api/health` returns 503 or container fails to enter `running` state

## Root Cause

1. Missing `-m <mode>` flag or invalid mode in `cloudflare.config.ts`
2. Expired Cloudflare CLI session (do **not** run `cf auth login`; stop and report)
3. Container boot failure (e.g. `FILESYSTEM_DISK != r2` in `production`, failing fail-closed boot guard in `cloudflare/backend/entrypoint.sh`)
4. Missing build artifacts (e.g. `frontend/dist` not built before deploying `cloudflare/frontend`)
5. Interrupted deploy command mid-rollout

## Diagnosis

All commands below start from the repository root.

```bash
# 1. Verify CLI authentication (read-only)
(cd cloudflare/backend && npx cf auth whoami -m live)

# 2. Validate build and spec without deploying
(cd cloudflare/backend && npx cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate --dry-run)

# 3. Inspect current live deployments and container state
(
  cd cloudflare/backend && \
  npx cf workers deployments list -m live --worker bot-fb-backend && \
  npx cf containers applications get <BACKEND_APP_ID> -m live && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live
)
```

## Solution

1. **Do not retry blindly if a deploy failed mid-flight.** Inspect Worker deployment version and container state first.
2. **Never Ctrl+C a running `cf deploy`** once rollout has started; wait for it to settle, then evaluate rollback criteria.
3. **Fix root cause** (missing `frontend/dist`, Dockerfile error, or config error), re-run `--dry-run`, and deploy only after explicit owner approval.
4. **If live health fails after rollout**, execute [rollback-001-procedure](rollback-001-procedure.md) immediately while preserving `regions: ["ENAM"]` and `tiers: [1, 2]`.

## Verification

```bash
curl -sS -o /dev/null -w "%{http_code}\n" https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime
curl -sS https://www.botjao.com/health
```

## Prevention

- Always run `--dry-run` on the exact merged `origin/main` commit before deploying
- Deploy backend in quiet windows between 15-minute follow-up scans when queue depth is 0
- Record previous Worker version IDs and container image digest before starting deploy

## Project-Specific Notes

**BotFacebook Context:**
- Merging to `main` never auto-deploys; deploys require explicit owner approval
- Use `cf` CLI only (`cf 1.1.0+`); never use `wrangler` or `cf auth login`
