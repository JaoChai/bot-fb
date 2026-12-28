# Cloudflare Deployment Guide (`cf` CLI)

Operational reference for deploying, inspecting, and rolling back `bot-fb` on Cloudflare Workers and Containers using `cf` (`cf 1.1.0+`).

> **Rules:** Never use `wrangler` for deploy/secrets, never run `cf auth login`, never deploy without explicit owner approval, and never commit secrets or account IDs.

## Modes and Workers

Every `cf` command in `cloudflare/backend` and `cloudflare/frontend` requires `-m <mode>` (`cloudflare.config.ts` refuses bare runs):

| Directory | Worker (`live`) | Modes | Live Domains |
|-----------|-----------------|-------|--------------|
| `cloudflare/backend` | `bot-fb-backend` | `live`, `staging`, `staging-rehearsal` | `api.botjao.com`, `ws.botjao.com` |
| `cloudflare/frontend` | `bot-fb-frontend` | `live`, `staging` | `www.botjao.com` |

## Common `cf` CLI Commands

All commands below start from the repository root and run in subshells so each block works standalone or sequentially in one shell.

### Authentication & Dry-Run

```bash
# Check auth status (read-only)
(cd cloudflare/backend && npx cf auth whoami -m live)

# Validate build and config without deploying
(cd cloudflare/backend && npx cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate --dry-run)
```

### Deployments

```bash
# Backend live (after approval)
(cd cloudflare/backend && npm run deploy:live)

# Backend staging
(cd cloudflare/backend && npm run deploy:staging)

# Frontend live (after approval; build SPA first)
(cd frontend && npm run build)
(cd cloudflare/frontend && npm run deploy:live)
```

### Inspection (Workers, Containers & Logs)

```bash
(
  cd cloudflare/backend && \
  npx cf workers deployments list -m live --worker bot-fb-backend && \
  npx cf workers deployments list -m live --worker bot-fb-frontend && \
  npx cf containers applications list -m live --name bot-fb-backend-backendcontainer && \
  npx cf containers applications get <BACKEND_APP_ID> -m live && \
  npx cf containers applications versions list -m live --application-id <BACKEND_APP_ID> && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live && \
  npx cf o11y telemetry query --help
)
```
*(Use short time windows in `cf o11y telemetry query` and compare returned rows against `--limit` — see [cf-003-log-analysis.md](rules/cf-003-log-analysis.md) for the runnable query syntax and filter constraints.)*

### Secrets Management (After Approval)

Send secret values via `stdin` with no trailing `\r\n` (never pass secrets in CLI arguments):

```bash
(cd cloudflare/backend && printf '%s' "$SECRET_VALUE" | npx cf workers secrets update <NAME> -m live --worker bot-fb-backend --type secret_text)
```

### Container Constraints Guard (`ENAM` + `tiers: [1, 2]`)

Never run `cf containers applications edit` with only `regions` (it can drop `tiers`). Always send both `tiers` and `regions` in `--body`:

```bash
(cd cloudflare/backend && npx cf containers applications edit <BACKEND_APP_ID> -m live \
  --body '{"constraints":{"tiers":[1,2],"regions":["ENAM"]}}')
```

## Rollback Runbook

See [cloudflare/README.md](../../../cloudflare/README.md) section 3 for exact rollback commands:

1. Roll back Worker `bot-fb-backend` to `<PREV_WORKER_VERSION_ID>` via `npx cf workers deployments create -m live`.
2. Ensure container constraints keep `regions: ["ENAM"]` and `tiers: [1, 2]`.
3. Roll back Container `bot-fb-backend-backendcontainer` to `<PREV_IMAGE_DIGEST>` via `npx cf containers applications rollouts create <BACKEND_APP_ID> -m live` (omit `--target-configuration-observability-logs-enabled`, as top-level observability is already enabled).
4. If needed, roll back `bot-fb-frontend` to `<PREV_FRONTEND_VERSION_ID>`.
5. Verify `/api/health`, `/api/health/realtime`, `www.botjao.com/health`, and `wss://ws.botjao.com`.

## Database Migrations

`RUN_MIGRATIONS_ON_BOOT=false` is set in `cloudflare/backend/cloudflare.config.ts`. Migrations never run automatically on container boot. Obtain explicit owner approval, verify a Neon branch/backup, and run migrations via the controlled production script (`backend/scripts/migrate-prod.php`) before or after deploy as planned.
