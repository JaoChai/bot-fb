---
id: cf-002-build-error
title: Container and Asset Build Errors
impact: HIGH
impactDescription: "Build errors block container image creation and frontend asset deployment"
category: cf
tags: [cloudflare, build, docker, composer, npm]
relatedRules: [cf-001-deploy-failure, env-001-required-vars]
---

## Symptom

- `cf deploy` / `cf build` fails during Docker image build for `bot-fb-backend`
- Composer or npm install fails inside container build
- `cloudflare/frontend` deploy fails because `../../frontend/dist` or `_headers` is missing

## Root Cause

1. `cloudflare/backend/Dockerfile` builds from repo root (`buildContext: "../.."`) — broken relative `COPY` paths or missing `Dockerfile.dockerignore`
2. Out-of-sync `backend/composer.lock` or `frontend/package-lock.json`
3. TypeScript or Vite build failure in `frontend/` (`npm run build` not run prior to `cloudflare/frontend` deploy)
4. Local Docker daemon not running when building the backend container image

## Diagnosis

All commands below start from the repository root.

```bash
# Confirm Docker daemon is running (required for container builds)
docker info --format '{{.ServerVersion}} {{.OSType}}'

# Test backend worker & entrypoint tests
(cd cloudflare/backend && npm test && bash tests/entrypoint.test.sh)

# Test frontend production build and chunk guard
(cd frontend && npm run build && npm run check:chunks)

# Dry-run cf build/deploy without uploading
(cd cloudflare/backend && npx cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate --dry-run)
```

## Solution

1. **Backend container:** Fix PHP/Composer/Dockerfile issue in a PR branch; keep `cloudflare/backend/Dockerfile.dockerignore` intact so `.env` and `.git` never enter the image.
2. **Frontend Worker:** From the repository root, always run `(cd frontend && npm run build)` before `(cd cloudflare/frontend && npm run deploy:live)` (which runs `npm run sync:headers` to copy `_headers` into `frontend/dist/_headers`).
3. **Frontend vendor chunk splitting (`frontend/vite.config.ts`):** Vite 8 / Rolldown uses `build.rolldownOptions.output.codeSplitting.groups` (`chunkSizeWarningLimit: 500`, `minify: "oxc"`, `sourcemap: false`) with explicit `priority` values (`vendor-react`: 60, `vendor-utils`: 50, `vendor-radix`/`vendor-query`/`vendor-state`/`vendor-icons`: 40, `vendor-charts`: 10). Explicit `priority` (not array order) decides chunk ownership; keep `vendor-charts` lowest so shared deps (`clsx`, `react`) stay in eager groups. When adding a large library, add it to an appropriate group in `frontend/vite.config.ts` and verify with `(cd frontend && npm run build && npm run check:chunks)`.
4. **Verify CI green** on GitHub Actions (`.github/workflows/ci.yml`) before deploying.

## Verification

```bash
(cd cloudflare/backend && npx cf deploy -m live --dry-run)
(cd cloudflare/frontend && npm run sync:headers && npx cf deploy -m live --dry-run)
```

## Prevention

- Keep `composer.lock` and `package-lock.json` committed and audited
- Never delete `cloudflare/backend/Dockerfile.dockerignore`
- Run `npm run build` and `--dry-run` before requesting deploy approval

## Project-Specific Notes

**BotFacebook Context:**
- Production backend image uses `cloudflare/backend/Dockerfile` (`php:8.4.28-fpm-alpine`), not legacy `backend/Dockerfile`
- `cloudflare/frontend/wrangler.config.ts` points `assetsDirectory` to `../../frontend/dist` for `cf`'s bundler; still deploy only via `cf`
