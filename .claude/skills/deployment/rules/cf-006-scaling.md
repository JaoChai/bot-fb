---
id: cf-006-scaling
title: Container Sizing and Worker Concurrency
impact: LOW
impactDescription: "Exceeding 1 GiB RAM or adding instances without shared cache breaks file locks and Reverb"
category: cf
tags: [cloudflare, scaling, performance, resources, workers]
relatedRules: [cf-004-service-config, troubleshoot-002-slow-response]
---

## Symptom

- Container OOM kills (`SIGKILL`) under peak load
- Queue backlog grows on `llm` or `low`
- Proposal to increase `maxInstances > 1` or worker `numprocs > 1`

## Root Cause

1. Live backend runs as a singleton `basic` container (`0.25 vCPU`, `1 GiB` RAM, `4 GB` disk, `maxInstances: 1`)
2. `CACHE_STORE=file` and single-node Reverb (`REVERB_SCALING_ENABLED=false`) assume one container instance
3. Putting long jobs on queues shared with `queue-worker-llm` starves customer chat replies

## Diagnosis

All commands below start from the repository root.

```bash
# Check queue depth and realtime health
curl -sS https://api.botjao.com/api/health/realtime

# Inspect container spec and instance state
(cd cloudflare/backend && npx cf containers applications get <BACKEND_APP_ID> -m live)
```

## Solution

1. **Preserve queue isolation** in `cloudflare/backend/supervisord.conf.tpl`:
   - `queue-worker-llm` (`numprocs=1`): `--queue=llm,webhooks,default`
   - `queue-worker-fast` (`numprocs=1`): `--queue=webhooks,default,low`
   - Keep long-running background jobs (e.g. `ProcessCustomerFollowUps`, `ExtractEntitiesJob`) on `low` only.
2. **Before ever raising `maxInstances > 1`:**
   - Migrate `CACHE_STORE` away from `file` (otherwise `WithoutOverlapping` file locks only protect one container).
   - Enable shared Reverb scaling and external queue/cache coordination.
   - Obtain explicit owner approval (instance type or count changes affect cost).
3. **Keep job `$timeout` < `DB_QUEUE_RETRY_AFTER` (`360s`)** so database queue never double-reserves a running job.

## Verification

Confirm `/api/health/realtime` reports `checks.queue.ok: true`, `failed_recent_5m: 0`, and container shows `0` OOM restarts.

## Prevention

- Enforce `QueueRetryAfterTest`, `QueueWorkerCoverageTest`, and `ScanQueuePlacementTest` in CI
- Keep PHP-FPM (`cloudflare/backend/php-fpm.conf`) and OPcache (`cloudflare/backend/opcache.ini`) tuned for `1 GiB` RAM

## Project-Specific Notes

**BotFacebook Context:**
- `bot-fb-backend` is intentionally singleton (`maxInstances: 1`, `basic`)
- Keep-warm cron (`* * * * *`) pings `GET /up` so the container stays awake for LINE webhooks
