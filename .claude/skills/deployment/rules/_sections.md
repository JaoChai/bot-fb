# Deployment Rules Index

Quick reference to all Cloudflare deployment, environment, health check, troubleshooting, and rollback rules for `bot-fb`.

## Categories

### 1. Cloudflare Workers & Containers (`cf-`)
- [cf-001-deploy-failure](cf-001-deploy-failure.md) — **CRITICAL** — Deployment and container rollout failures
- [cf-002-build-error](cf-002-build-error.md) — **HIGH** — Container Docker and frontend asset build errors
- [cf-003-log-analysis](cf-003-log-analysis.md) — **HIGH** — Cloudflare Observability log analysis (`cf o11y`)
- [cf-004-service-config](cf-004-service-config.md) — **MEDIUM** — Worker, container, region, and supervisord configuration
- [cf-005-domain-setup](cf-005-domain-setup.md) — **MEDIUM** — Custom domains and WebSocket edge routing
- [cf-006-scaling](cf-006-scaling.md) — **LOW** — Container sizing, single-instance limits, and worker concurrency

### 2. Environment & Secrets (`env-`)
- [env-001-required-vars](env-001-required-vars.md) — **CRITICAL** — Required `plain_text` vars and `secret_text` keys
- [env-002-secrets-management](env-002-secrets-management.md) — **HIGH** — Secure stdin-only secret handling in a public repo
- [env-003-config-sync](env-003-config-sync.md) — **MEDIUM** — Syncing config across modes and restarting containers
- [env-004-env-mismatch](env-004-env-mismatch.md) — **MEDIUM** — Mode separation (`live` vs `staging`) and staging DB guard

### 3. Health Checks (`health-`)
- [health-001-endpoint-config](health-001-endpoint-config.md) — **HIGH** — `/up`, `/api/health`, `/api/health/realtime`, and frontend `/health`
- [health-002-component-checks](health-002-component-checks.md) — **HIGH** — Neon DB, file cache, database queue, and Reverb (`:8081`) checks
- [health-003-monitoring-setup](health-003-monitoring-setup.md) — **MEDIUM** — Cloudflare Observability, Sentry, keep-warm cron, and CI smoke

### 4. Troubleshooting (`troubleshoot-`)
- [troubleshoot-001-500-errors](troubleshoot-001-500-errors.md) — **CRITICAL** — Investigating production 500 errors
- [troubleshoot-002-slow-response](troubleshoot-002-slow-response.md) — **HIGH** — Latency, ENAM-to-Oregon RTT, and worker queue isolation
- [troubleshoot-003-connection-issues](troubleshoot-003-connection-issues.md) — **HIGH** — Neon, OpenRouter, R2, and Reverb connection diagnostics

### 5. Rollback & Recovery (`rollback-`)
- [rollback-001-procedure](rollback-001-procedure.md) — **CRITICAL** — Rolling back Workers and Containers with `cf`
- [rollback-002-database-migration](rollback-002-database-migration.md) — **CRITICAL** — Safe database migration and Neon recovery
