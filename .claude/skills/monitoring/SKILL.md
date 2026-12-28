---
name: monitoring
description: |
  Observability and monitoring for Sentry, Cloudflare Observability (cf o11y), and Neon metrics.
  Triggers: 'error tracking', 'logs', 'monitoring', 'alerts', 'health check', 'production issue'.
  Use when: debugging production issues, setting up alerts, analyzing application health.
allowed-tools:
  - Bash(curl*)
  - Bash(cf*)
  - Bash(npx cf*)
  - Read
  - Grep
context:
  - path: backend/config/sentry.php
  - path: backend/config/logging.php
  - path: cloudflare/README.md
---

# Monitoring & Observability

Production monitoring for `bot-fb` on Cloudflare Workers & Containers + Neon PostgreSQL + Sentry.

> **Safety Rule:** Monitoring is read-only. Never deploy, run migrations, or change env/secrets without explicit owner approval. Never run `wrangler` or `cf auth login`, and never log secrets or customer data.

## Quick Start

1. **Error occurred?** → Check Sentry first
2. **Runtime / deploy / worker issue?** → Query Cloudflare Observability logs (`cf o11y telemetry query` — see [cf-003-log-analysis.md](../deployment/rules/cf-003-log-analysis.md))
3. **Performance problem?** → Check Neon slow queries (`mcp__neon__list_slow_queries`) and container region (`ENAM`)
4. **Bot not responding?** → Check `/api/health`, `/api/health/realtime`, and use `/webhook-debug`

## Tools Available

| Tool | Commands | Use For |
|------|----------|---------|
| **Cloudflare (`cf` CLI)** | `cf o11y telemetry query` ([cf-003](../deployment/rules/cf-003-log-analysis.md)), `cf containers applications instances list`, `cf workers deployments list` | Runtime & container logs, deployment status |
| **Sentry** | `search_issues`, `get_issue_details`, `analyze_issue_with_seer`, `find_releases` | Error & stack trace analysis |
| **Neon** | `list_slow_queries`, `run_sql` (read-only) | Database metrics & slow queries |

## Health Endpoints

All commands below start from the repository root.

```bash
curl -sS https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime
curl -sS https://www.botjao.com/health

# Authenticated detailed diagnostics (auth:sanctum): DB/cache/queue latencies + circuit_breakers
curl -sS -H "Authorization: Bearer <token>" https://api.botjao.com/api/health/detailed
```

## Log Analysis (Cloudflare Observability)

`bot-fb-backend` writes Laravel and supervisor logs to `stderr`/`stdout` (`LOG_CHANNEL=stack`, `LOG_STACK=stderr`, `LOG_LEVEL=warning`).

```bash
(
  cd cloudflare/backend && \
  npx cf o11y telemetry query --help && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live
)
```

### Common Log Patterns

| Issue | Log Pattern |
|-------|-------------|
| PHP Error | `PHP Fatal error` / `production.ERROR` |
| Memory / Timeout | `Allowed memory size exhausted` / `TimeoutExceededException` / `SIGKILL` |
| DB Network Drop | `SQLSTATE[08006]` / `server closed the connection unexpectedly` |
| OpenRouter Geo-Block | `403` (verify container is in `ENAM`, never `APAC`) |
| Queue Failure | `FAIL` / `MaxAttemptsExceededException` |

## Database Metrics (Neon)

```python
mcp__neon__list_slow_queries(
  projectId='<neon-project-id>',
  minExecutionTime=1000  # ms
)
```

## Key Metrics

| Metric | Target | Alert |
|--------|--------|-------|
| API Response | < 500ms | > 2s |
| Error Rate | < 1% | > 5% |
| Database Queue Depth | 0–10 | > 100 |
| Follow-up Scan Duration | <= 120s (cap 240s) | > 180s or SIGKILL |
| DB Query | < 100ms | > 500ms |

## Application Observability

- **`backend/app/Services/ResilienceMetricsService.php`**: Records circuit breaker state transitions (`recordCircuitStateChange`) and fallbacks (`recordFallbackUsed`) via `Log::info` (suppressed in live Cloudflare logs because live runs `LOG_LEVEL=warning`), attaches Sentry breadcrumbs (`category: 'circuit_breaker'`), and captures a Sentry `warning` message when a circuit transitions to `open`. In production, inspect circuit breaker state via Sentry or `GET /api/health/detailed`.
- **`GET /api/health/detailed`** (`auth:sanctum`, `backend/app/Http/Controllers/Api/HealthController.php`): Exposes per-component `checks` (`database`, `cache`, `queue` latencies/errors) alongside live `circuit_breakers` statuses.

## Detailed Guides

- **Debug Workflows**: See [DEBUG_WORKFLOW.md](DEBUG_WORKFLOW.md)
- **Log Patterns**: See [LOG_PATTERNS.md](LOG_PATTERNS.md)
- **SQL Queries**: See [SQL_QUERIES.md](SQL_QUERIES.md)
- **Metrics Reference**: See [METRICS.md](METRICS.md)
- **Sentry Setup**: See [SENTRY_GUIDE.md](SENTRY_GUIDE.md)
- **Rule Index**: See [AGENTS.md](AGENTS.md)
