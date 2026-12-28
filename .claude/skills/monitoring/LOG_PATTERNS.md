# Log Patterns Reference

Common log patterns in `bot-fb` (`LOG_CHANNEL=stack`, `LOG_STACK=stderr`, `LOG_LEVEL=warning` on Cloudflare Containers).

## Important Patterns

### Errors & Fatals
- `PHP Fatal error` — Fatal PHP crash
- `production.ERROR` — Unhandled Laravel exception
- `Allowed memory size` — Memory limit exceeded (`512M` / container `1 GiB` RAM)
- `SQLSTATE[08006]` / `server closed the connection unexpectedly` — Neon connection dropped (check container region is `ENAM`)

### Queue & Scheduler
- `ProcessLINEWebhook` — Incoming LINE webhook processing (`DONE` / `FAIL`)
- `ProcessAggregatedMessages` — AI chat reply job on `queue-worker-llm` (`llm` queue)
- `ProcessCustomerFollowUps` — 15-minute follow-up scan on `queue-worker-fast` (`low` queue, `$timeout = 240`)
- `ReconcileCustomerFollowUps` — 5-minute follow-up reconcile job
- `TimeoutExceededException` / `SIGKILL` — Worker killed by job timeout or OOM
- `MaxAttemptsExceededException` — Single-try job re-popped after crash or release

### Boot & Supervisord
- `boot: app_env=production` — Emitted by `cloudflare/backend/entrypoint.sh` on real container restart
- `entered RUNNING state` — Supervisord program started (`php-fpm`, `nginx`, `scheduler`, `queue-worker-llm`, `queue-worker-fast`, `reverb`)

## Querying Logs in Cloudflare Observability (`cf o11y`)

All commands below start from the repository root.

```bash
# Check exact flags supported by the installed cf CLI
(cd cloudflare/backend && npx cf o11y telemetry query --help)
```

Best practices:
- Query short windows (5–15 minutes) and compare returned rows against `--limit` (if equal, treat results as potentially incomplete and narrow the window; runnable syntax and filter constraints in [cf-003-log-analysis.md](../deployment/rules/cf-003-log-analysis.md)).
- Filter by container instance ID during rollouts to separate old vs new container logs.
- Never print or paste secrets, tokens, or customer message text into public issues or PRs.

## Log Retention

| Source | Where to Inspect |
|--------|------------------|
| Local dev | `backend/storage/logs/` |
| Production runtime | Cloudflare Workers Observability (`cf o11y`) |
| Production exceptions | Sentry (`mcp__sentry__search_issues`) |
