---
id: metrics-003-resource-usage
title: Container Memory and Queue Resource Usage
impact: MEDIUM
impactDescription: "Exceeding the 1 GiB container memory limit causes OOM kills and interrupted jobs"
category: metrics
tags: [metrics, resources, memory, queue, cloudflare]
relatedRules: [health-002-service-checks, metrics-002-slow-queries]
---

## Symptom

- Unexpected container restarts (`restart` count increases) or worker `SIGKILL`
- Database queue depth (`jobs` table) grows faster than workers drain it
- `Allowed memory size exhausted` in logs

## Root Cause

1. `basic` Cloudflare container is capped at `0.25 vCPU`, `1 GiB` RAM, and `4 GB` ephemeral disk (`cloudflare/backend/cloudflare.config.ts`)
2. Loading large Eloquent collections into memory instead of using `chunkById`
3. Long jobs blocking worker queues or repeated failed jobs piling up

## Diagnosis

All commands below start from the repository root.

```bash
# Check queue depth, failed_recent_5m, and realtime health
curl -sS https://api.botjao.com/api/health/realtime

# Check container status and restarts
(cd cloudflare/backend && npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live)
```

Check `cf o11y` logs (see [cf-003-log-analysis.md](../../deployment/rules/cf-003-log-analysis.md)) for `SIGKILL`, `Allowed memory size`, or worker respawns.

## Solution

1. **Stream/chunk large datasets** (`chunkById(200)`) in batch jobs and commands.
2. **Keep worker caps intact** in `cloudflare/backend/supervisord.conf.tpl` (`--max-jobs=1000 --max-time=3600`, `numprocs=1` per worker) and PHP-FPM tuned in `cloudflare/backend/php-fpm.conf`.
3. **Monitor database queue tables** (`jobs`, `failed_jobs`) via `/api/health/realtime` or read-only Neon queries — live does **not** use Redis.

## Verification

`/api/health/realtime` shows `queue.depth: 0`, `failed_recent_5m: 0`, and container shows `0` unexpected restarts.

## Prevention

- Keep `queue:prune-failed --hours=168` scheduled daily (`backend/routes/console.php`)
- Never raise `php-fpm` child count or worker `numprocs` without measuring memory within `1 GiB`

## Project-Specific Notes

**BotFacebook Context:**
- Container spec: Cloudflare `basic` (`0.25 vCPU`, `1 GiB` RAM, `4 GB` disk, `maxInstances: 1`)
- Queue: PostgreSQL (`QUEUE_CONNECTION=database`), Cache: `file` (`CACHE_STORE=file`)
