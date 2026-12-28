---
name: deployment
description: |
  Cloudflare Workers & Containers deployment specialist for production operations using the cf CLI. Handles deployments, environment variables, secrets, logs, troubleshooting production issues, and rollbacks.
  Triggers: 'deploy', 'production', 'Cloudflare', 'cf', 'environment', 'rollback', 'logs'.
  Use when: deploying to Cloudflare, debugging production errors, managing environment configuration, or rolling back releases.
allowed-tools:
  - Bash(cf*)
  - Bash(npx cf*)
  - Bash(npm*)
  - Bash(git*)
  - Read
  - Grep
context:
  - path: cloudflare/README.md
  - path: cloudflare/backend/cloudflare.config.ts
  - path: cloudflare/frontend/cloudflare.config.ts
  - path: cloudflare/backend/supervisord.conf.tpl
---

# Deployment (Cloudflare Workers & Containers)

Cloudflare deployment specialist for `bot-fb` production and staging.

> **Approval Required:** Explicit owner approval is mandatory before any production deploy, database migration, rollback, or env/secret change. Merging a PR into `main` does **not** auto-deploy.

> **CLI Rules:** Always use `cf` (`cf 1.1.0+`) with `-m <mode>` (`live` or `staging`). Never use `wrangler` for deploy/secrets, never run `cf auth login`, and never commit secrets, customer data, or account/project IDs to this public repo.

## Quick Start

All commands below start from the repository root and run in subshells so each block works standalone or sequentially in one shell.

```bash
# Verify auth (read-only; never run `cf auth login` if unauthenticated — stop and report)
(cd cloudflare/backend && npx cf auth whoami -m live)

# Dry-run before deploying (always require -m live or -m staging)
(cd cloudflare/backend && npx cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate --dry-run)

# Deploy backend (only after approval)
(cd cloudflare/backend && npm run deploy:live)

# Deploy frontend (build SPA first, only after approval)
(cd frontend && npm run build)
(cd cloudflare/frontend && npm run deploy:live)
```

## Production Stack

| Worker | Live Domains | Runtime |
|--------|--------------|---------|
| `bot-fb-backend` | `api.botjao.com`, `ws.botjao.com` | Cloudflare Worker + `basic` Container (`1 GiB` RAM, `maxInstances: 1`, `regions: ["ENAM"]`, `tiers: [1, 2]`) hosting PHP-FPM, Nginx `:8080`, Reverb `:8081`, scheduler, `queue-worker-llm`, and `queue-worker-fast` |
| `bot-fb-frontend` | `www.botjao.com` | Cloudflare Worker Static Assets + SPA fallback + `/health` |

- **Forbidden regions:** Never deploy to `APAC` (OpenRouter returns 403) and never revert to `OC`/`WNAM` (unstable route to Neon).

## Deployment Workflow

All workflow commands below start from the repository root.

### 1. Pre-Deploy Checks

```bash
# Confirm CI passed on main, then test locally if needed
(cd backend && php artisan test && vendor/bin/pint --test)
(cd frontend && npm run contract:check && npm run lint && npm run test && npm run build)
(cd cloudflare/backend && npm test && bash tests/entrypoint.test.sh)
(cd cloudflare/frontend && npm test)
```

Before deploying `live`, record the rollback targets in an internal note (never in the public repo):
```bash
(
  cd cloudflare/backend && \
  npx cf workers deployments list -m live --worker bot-fb-backend && \
  npx cf containers applications list -m live --name bot-fb-backend-backendcontainer && \
  npx cf containers applications versions list -m live --application-id <BACKEND_APP_ID>
)
```

### 2. Deploy (After Explicit Approval)

```bash
# Backend
(cd cloudflare/backend && npm run deploy:live)

# Frontend (only if frontend changed)
(cd frontend && npm run build)
(cd cloudflare/frontend && npm run deploy:live)
```

### 3. Post-Deploy Verification

1. Confirm container placement and constraints:
   ```bash
   (
     cd cloudflare/backend && \
     npx cf containers applications get <BACKEND_APP_ID> -m live && \
     npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live
   )
   ```
   Verify `location.region == "ENAM"`, `constraints.regions == ["ENAM"]`, and `constraints.tiers == [1, 2]`.
2. Wait `60–90` seconds for the first `health:check-realtime` scheduler tick, then verify endpoints:
   ```bash
   curl -sS -o /dev/null -w "%{http_code}\n" https://api.botjao.com/api/health
   curl -sS https://api.botjao.com/api/health/realtime
   curl -sS https://www.botjao.com/health
   ```
3. Check logs via `cf o11y telemetry query` (see [cf-003-log-analysis.md](rules/cf-003-log-analysis.md)) and check Sentry for new errors.

## Environment Variables & Secrets

- **Non-secret `plain_text` vars:** Declared in `cloudflare/backend/cloudflare.config.ts` per mode (`live` / `staging` / `staging-rehearsal`). `cf` sends `keepVars: false`, so every plain-text var must stay declared in `cloudflare.config.ts` (including `CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL=https://www.botjao.com` — never remove it).
- **Secrets (`secret_text`):** Updated only via stdin with `npx cf workers secrets update <NAME> -m <mode> --worker <worker> --type secret_text` (never CLI args, never committed). Changing env/secrets requires container restart/rollout and explicit approval.

## Troubleshooting Quick Table

| Issue | Check | Fix |
|-------|-------|-----|
| Build fails | Local Docker / `npm run build` output | Fix Dockerfile/code error; verify `Dockerfile.dockerignore` |
| Deploy fails | `cf deploy -m live --dry-run`, `cf containers applications get` | Fix config/mode mismatch; check auth status |
| 500 errors | `cf o11y telemetry query` ([cf-003](rules/cf-003-log-analysis.md)), Sentry | Inspect stack trace, verify secrets & `cloudflare.config.ts` vars |
| DB connection (`08006`) | Container region & `DB_URL` secret | Ensure `regions: ["ENAM"]`, `tiers: [1, 2]`, `DB_PERSISTENT=false` |
| OpenRouter 403 | Container location | Ensure container is in `ENAM`, never `APAC` |
| Queue / follow-up stuck | `/api/health/realtime`, `cf o11y` logs | Check `queue-worker-llm` / `queue-worker-fast` in `cloudflare/backend/supervisord.conf.tpl` |

## Detailed Guides

- **Canonical Runbook**: See [cloudflare/README.md](../../../cloudflare/README.md)
- **Cloudflare CLI Guide**: See [CLOUDFLARE_GUIDE.md](CLOUDFLARE_GUIDE.md)
- **Troubleshooting**: See [TROUBLESHOOT.md](TROUBLESHOOT.md)
- **Rule Index**: See [AGENTS.md](AGENTS.md)
