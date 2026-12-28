---
id: rollback-001-procedure
title: Cloudflare Worker and Container Rollback Procedure
impact: CRITICAL
impactDescription: "Fast, accurate rollback restores production without accidentally reverting to broken regions"
category: rollback
tags: [rollback, recovery, cloudflare, cf, production]
relatedRules: [cf-001-deploy-failure, cf-004-service-config, rollback-002-database-migration]
---

## Symptom

- Critical 5xx spike, fatal error, or broken webhook/chat after a deploy
- Container fails to start, enters crash loop, or lands in the wrong region
- Post-deploy health checks fail past rollback threshold

## Root Cause

1. Code regression in newly deployed Worker or Container image
2. Configuration or dependency defect introduced by latest release

## Diagnosis

Before rolling back, confirm the defect via `/api/health`, `/api/health/realtime`, `cf o11y telemetry query` (see [cf-003-log-analysis.md](cf-003-log-analysis.md)), or Sentry, and retrieve the pre-deploy `<PREV_WORKER_VERSION_ID>`, `<BACKEND_APP_ID>`, `<PREV_IMAGE_DIGEST>`, and `<PREV_FRONTEND_VERSION_ID>` from your internal pre-deploy notes (never stored in this public repo).

## Solution

> **Approval Required:** Rollback requires explicit owner approval (or pre-approved rollback criteria in the active release plan).

> **Region Rule:** Always preserve `regions: ["ENAM"]` and `tiers: [1, 2]` during rollback. Never revert to `OC`, `WNAM`, or `APAC`.

All commands below start from the repository root and run in subshells so each step works standalone or sequentially in one shell.

1. **Roll back Backend Worker (`bot-fb-backend`):**
   ```bash
   (cd cloudflare/backend && npx cf workers deployments create -m live \
     --worker bot-fb-backend \
     --strategy percentage \
     --versions '[{"version_id":"<PREV_WORKER_VERSION_ID>","percentage":100}]' \
     --durable-objects-code-update-mode immediate)
   ```
   *(Add `--bypass-deployment-checks` if env/secret bindings changed between versions.)*

2. **Enforce `ENAM` + `tiers: [1, 2]` on the Container App:**
   ```bash
   (cd cloudflare/backend && npx cf containers applications edit <BACKEND_APP_ID> -m live \
     --body '{"constraints":{"tiers":[1,2],"regions":["ENAM"]}}')
   ```

3. **Roll back Backend Container to `<PREV_IMAGE_DIGEST>`:**
   ```bash
   (cd cloudflare/backend && npx cf containers applications rollouts create <BACKEND_APP_ID> -m live \
     --description "rollback backend container" \
     --strategy rolling --kind full_auto --step-percentage 100 \
     --target-configuration-image "<PREV_IMAGE_DIGEST>" \
     --target-configuration-instance-type basic)
   ```
   *(Do **not** pass `--target-configuration-observability-logs-enabled`; top-level observability is already enabled and Cloudflare rejects the duplicate flag.)*

4. **Roll back Frontend Worker (`bot-fb-frontend`) if affected:**
   ```bash
   (cd cloudflare/frontend && npx cf workers deployments create -m live \
     --worker bot-fb-frontend \
     --strategy percentage \
     --versions '[{"version_id":"<PREV_FRONTEND_VERSION_ID>","percentage":100}]')
   ```

## Verification

1. Confirm `location.region == "ENAM"`, `constraints.regions == ["ENAM"]`, and `constraints.tiers == [1, 2]`.
2. Wait `60–90s` and verify `/api/health` (`200`), `/api/health/realtime` (`broadcasting.live: true`), `www.botjao.com/health` (`200`), and `wss://ws.botjao.com` (`101`).
3. Confirm error rate drops to 0 in `cf o11y` and Sentry.

## Prevention

- Always record previous Worker version IDs and container image digest before every deploy
- Test rollback commands with `--dry-run` before high-risk releases

## Project-Specific Notes

**BotFacebook Context:**
- Full canonical rollback commands are maintained in [cloudflare/README.md](../../../../cloudflare/README.md)
- Never use `wrangler rollback` or any deleted standalone Reverb worker
