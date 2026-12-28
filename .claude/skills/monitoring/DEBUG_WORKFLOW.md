# Debug Workflows (Cloudflare + Neon + Sentry)

## 1. Error Reported

```
User reports: "Bot not responding"
    │
    ▼
┌─────────────────────┐
│ Check /api/health   │ ← Start here
│ & /api/health/      │
│   realtime          │
└─────────┬───────────┘
          │
     Healthy?
     ├── No  → Check container instance (cf containers applications instances list)
     │         and Cloudflare logs (cf o11y telemetry query — see ../deployment/rules/cf-003-log-analysis.md)
     └── Yes ↓
          │
┌─────────────────────┐
│ Check Sentry        │
│ for errors          │
└─────────┬───────────┘
          │
     Error found?
     ├── Yes → Analyze with Seer → Fix via PR
     └── No  → Query cf o11y logs for ProcessLINEWebhook / ProcessAggregatedMessages
```

## Decision Tree: Which Tool to Use

```
Issue Type
│
├── Build / image error  ──> Inspect local `cf deploy -m live --dry-run` / Docker build output
│
├── Runtime / worker error ──> `cf o11y telemetry query` ([cf-003](../deployment/rules/cf-003-log-analysis.md)) + Sentry `search_issues`
│
├── Performance / slow DB ──> `mcp__neon__list_slow_queries` + check container region (`ENAM`)
│
├── Auth / webhook / WS ──> Use `/webhook-debug` skill
│
└── Unknown outage       ──> Check `/api/health`, `/api/health/realtime`, `cf containers applications instances list`
```

## Decision Tree: Alert Response

```
Alert received
│
├── Error alert (Sentry)    ──> get_issue_details ──> analyze_issue_with_seer
│
├── Deploy / rollout issue  ──> cf workers deployments list + cf containers applications get
│
├── Performance alert       ──> list_slow_queries (Neon) ──> EXPLAIN ANALYZE
│
└── Health check fail       ──> curl /api/health & /api/health/realtime ──> check container + Neon
```

## Quick Reference: Sentry Queries

| Goal | Query |
|------|-------|
| Unresolved issues | `is:unresolved` |
| Last 24 hours | `firstSeen:-24h` |
| High frequency | `times_seen:>100` |
| Production only | `environment:production` |
| Specific endpoint | `transaction:/api/webhook/{token}` |

## Quick Reference: Cloudflare Observability & Container Commands

All commands below start from the repository root.

```bash
(
  cd cloudflare/backend && \
  npx cf containers applications get <BACKEND_APP_ID> -m live && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live && \
  npx cf workers deployments list -m live --worker bot-fb-backend && \
  npx cf o11y telemetry query --help
)
```
*(Verify region `ENAM` + `tiers: [1, 2]`, and query logs in short windows comparing returned rows against `--limit`; full query syntax in [cf-003-log-analysis.md](../deployment/rules/cf-003-log-analysis.md).)*

## Runbook: Health Check Failure

```
1. Identify failing endpoint:
   - GET https://api.botjao.com/api/health
   - GET https://api.botjao.com/api/health/realtime
   - GET https://www.botjao.com/health
2. For database failures (SQLSTATE 08006):
   - Confirm container region is ENAM + tiers [1, 2]
   - Confirm DB_PERSISTENT=false and Neon project is healthy
3. For cache / lock issues:
   - Live uses CACHE_STORE=file inside the singleton container (not Redis)
   - Verify permissions (www-data) and disk usage
4. For queue issues:
   - Live uses QUEUE_CONNECTION=database (`jobs` and `failed_jobs` tables)
   - Check queue-worker-llm and queue-worker-fast in cf o11y logs
5. For Reverb / WebSocket issues:
   - Check broadcasting.live in /api/health/realtime (wait 60-90s after boot)
   - Verify ws.botjao.com/app/probe returns 426 and /apps/1/channels returns 404
6. Escalate for owner approval before any deploy, restart, or rollback.
```
