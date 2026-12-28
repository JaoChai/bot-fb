# Monitoring Rules Index

Quick reference to all monitoring, observability, logging, metrics, alerting, and health rules for `bot-fb`.

## Investigation Flow

```
Issue Reported
│
├── Found in Sentry?
│   └── Yes ──> get_issue_details ──> analyze_issue_with_seer
│
└── No ──> Query Cloudflare Observability logs (`cf o11y telemetry query` — see [cf-003-log-analysis.md](../../deployment/rules/cf-003-log-analysis.md))
            and check `/api/health` + `/api/health/realtime`
```

## Categories

- **Sentry (`sentry-`)**: `sentry-001` through `sentry-005`
- **Cloudflare Logs (`logs-`)**: `logs-001` through `logs-004`
- **Metrics (`metrics-`)**: `metrics-001` through `metrics-003`
- **Alerts (`alerts-`)**: `alerts-001` through `alerts-003`
- **Health (`health-`)**: `health-001` through `health-002`
