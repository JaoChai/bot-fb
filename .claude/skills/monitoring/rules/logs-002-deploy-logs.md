---
id: logs-002-deploy-logs
title: Inspecting Deploy and Container Boot Logs
impact: HIGH
impactDescription: "Verifying boot and rollout logs confirms the new container started cleanly without overlap"
category: logs
tags: [logs, deploy, cloudflare, cf, container]
relatedRules: [logs-001-error-filtering, logs-003-build-logs]
---

## Symptom

- Need to confirm a Cloudflare deploy actually restarted the container with the new image and env
- Need to verify old vs new container shutdown/startup order during a rollout

## Root Cause

1. Updating Worker bindings without triggering a container rollout leaves the old container running
2. Missing verification of `started_at` and supervisor `RUNNING` state after deploy

## Diagnosis

All commands below start from the repository root.

```bash
# 1. Confirm Worker deployment version and container state (constraints: ENAM, tiers [1, 2])
(
  cd cloudflare/backend && \
  npx cf workers deployments list -m live --worker bot-fb-backend && \
  npx cf containers applications get <BACKEND_APP_ID> -m live && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live
)
```

## Solution

In `cf o11y telemetry query` (see [cf-003-log-analysis.md](../../deployment/rules/cf-003-log-analysis.md)) after a deploy, verify:
1. Old container exited cleanly (`exit status 0`) before or during swap.
2. New container emitted `boot: app_env=production ...` (`cloudflare/backend/entrypoint.sh`).
3. All 6 supervisor programs entered `RUNNING`: `php-fpm`, `nginx`, `scheduler`, `queue-worker-llm`, `queue-worker-fast`, `reverb`.
4. Zero `FATAL`, `SQLSTATE[08006]`, or `Permission denied` lines after boot.

## Verification

`started_at` is newer than deploy start, all 6 supervisor programs are `RUNNING`, and `/api/health` + `/api/health/realtime` return `200`.

## Prevention

- Always deploy backend live with `npm run deploy:live` (`--containers-rollout immediate --durable-objects-code-update-mode immediate`) after owner approval

## Project-Specific Notes

**BotFacebook Context:**
- Split `cf o11y` queries by container instance ID when diagnosing a rollout swap
