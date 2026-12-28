---
id: logs-003-build-logs
title: Diagnosing Build Logs (Docker & Vite)
impact: MEDIUM
impactDescription: "Local Docker and Vite build logs identify packaging errors before touching live Cloudflare"
category: logs
tags: [logs, build, docker, cloudflare, cf]
relatedRules: [logs-002-deploy-logs]
---

## Symptom

- `cf deploy` or `cf build` fails before uploading Worker/Container
- Frontend asset sync fails before deploy

## Root Cause

1. Docker build error in `cloudflare/backend/Dockerfile` (PHP extension, Composer, or `COPY` path)
2. Frontend TypeScript/Vite build failure in `frontend/`
3. `cloudflare/backend/cloudflare.config.ts` syntax or mode error

## Diagnosis

All commands below start from the repository root.

```bash
# Backend dry-run build check
(cd cloudflare/backend && npm test && npx cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate --dry-run)

# Frontend build check
(cd frontend && npm run build && npm run check:chunks)
(cd cloudflare/frontend && npm test && npm run sync:headers && npx cf deploy -m live --dry-run)
```

## Solution

1. Read the first failing build step in local `cf` / Docker / Vite stdout rather than retrying blindly.
2. Verify `.github/workflows/ci.yml` jobs (`backend-tests`, `backend-postgres-tests`, `frontend-checks`, `cloudflare-workers`, `cloudflare-entrypoint`) are all green.

## Verification

Both `--dry-run` commands exit `0` with no errors.

## Prevention

- Always run `--dry-run` on the merged `origin/main` commit prior to live deploy

## Project-Specific Notes

**BotFacebook Context:**
- Backend container images are built locally by Docker during `cf build` / `cf deploy` and pushed to Cloudflare's managed registry
