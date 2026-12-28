# Monitoring Rules Reference

> Auto-generated from rule files. Do not edit directly.
> Generated: 2026-12-28 14:52

## Table of Contents

**Total Rules: 17**

- [Sentry Error Tracking](#sentry) - 5 rules (1 CRITICAL)
- [Cloudflare Observability Logs](#logs) - 4 rules (2 HIGH)
- [Performance Metrics](#metrics) - 3 rules (2 HIGH)
- [Alerting](#alerts) - 3 rules (1 CRITICAL)
- [Health Checks](#health) - 2 rules (2 HIGH)

## Impact Levels

| Level | Description |
|-------|-------------|
| **CRITICAL** | Runtime failures, data loss, security issues |
| **HIGH** | UX degradation, performance issues |
| **MEDIUM** | Code quality, maintainability |
| **LOW** | Nice-to-have, minor improvements |

## Sentry Error Tracking
<a name="sentry"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [sentry-001-unresolved-errors](rules/sentry-001-unresolved-errors.md) | **CRITICAL** | Finding Unresolved Errors |
| [sentry-002-issue-analysis](rules/sentry-002-issue-analysis.md) | **HIGH** | Analyzing Sentry Issues |
| [sentry-003-performance-monitoring](rules/sentry-003-performance-monitoring.md) | MEDIUM | Sentry Performance Monitoring |
| [sentry-004-release-tracking](rules/sentry-004-release-tracking.md) | MEDIUM | Sentry Release Tracking on Cloudflare |
| [sentry-005-issue-management](rules/sentry-005-issue-management.md) | MEDIUM | Managing Sentry Issues |

## Cloudflare Observability Logs
<a name="logs"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [logs-001-error-filtering](rules/logs-001-error-filtering.md) | **HIGH** | Error Filtering in Cloudflare Observability Logs |
| [logs-002-deploy-logs](rules/logs-002-deploy-logs.md) | **HIGH** | Inspecting Deploy and Container Boot Logs |
| [logs-003-build-logs](rules/logs-003-build-logs.md) | MEDIUM | Diagnosing Build Logs (Docker & Vite) |
| [logs-004-log-patterns](rules/logs-004-log-patterns.md) | MEDIUM | Production Log Patterns |

## Performance Metrics
<a name="metrics"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [metrics-001-api-response-time](rules/metrics-001-api-response-time.md) | **HIGH** | Monitoring API Response Time |
| [metrics-002-slow-queries](rules/metrics-002-slow-queries.md) | **HIGH** | Monitoring Slow Database Queries |
| [metrics-003-resource-usage](rules/metrics-003-resource-usage.md) | MEDIUM | Container Memory and Queue Resource Usage |

## Alerting
<a name="alerts"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [alerts-001-error-alerts](rules/alerts-001-error-alerts.md) | **CRITICAL** | Error Alert Configuration |
| [alerts-002-performance-alerts](rules/alerts-002-performance-alerts.md) | **HIGH** | Performance Alert Configuration |
| [alerts-003-notification-config](rules/alerts-003-notification-config.md) | MEDIUM | Alert Notification Configuration |

## Health Checks
<a name="health"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [health-001-endpoint-setup](rules/health-001-endpoint-setup.md) | **HIGH** | Health Check Endpoints |
| [health-002-service-checks](rules/health-002-service-checks.md) | **HIGH** | Service Component Checks |

## Quick Reference by Tag

- **alerts**: alerts-001-error-alerts, alerts-002-performance-alerts, alerts-003-notification-config
- **analysis**: sentry-002-issue-analysis
- **apm**: sentry-003-performance-monitoring
- **build**: logs-003-build-logs
- **cf**: logs-001-error-filtering, logs-002-deploy-logs, logs-003-build-logs
- **cloudflare**: health-001-endpoint-setup, health-002-service-checks, logs-001-error-filtering, logs-002-deploy-logs, logs-003-build-logs, logs-004-log-patterns, metrics-001-api-response-time, metrics-003-resource-usage, sentry-004-release-tracking
- **container**: logs-002-deploy-logs
- **database**: health-002-service-checks, metrics-002-slow-queries
- **debugging**: sentry-002-issue-analysis
- **deploy**: logs-002-deploy-logs
- **docker**: logs-003-build-logs
- **email**: alerts-003-notification-config
- **endpoints**: health-001-endpoint-setup
- **errors**: alerts-001-error-alerts, logs-001-error-filtering, sentry-001-unresolved-errors
- **filtering**: logs-001-error-filtering
- **health**: health-001-endpoint-setup, health-002-service-checks
- **issues**: sentry-005-issue-management
- **latency**: alerts-002-performance-alerts, metrics-001-api-response-time
- **logs**: logs-001-error-filtering, logs-002-deploy-logs, logs-003-build-logs, logs-004-log-patterns
- **memory**: metrics-003-resource-usage
- **metrics**: metrics-001-api-response-time, metrics-002-slow-queries, metrics-003-resource-usage
- **monitoring**: health-001-endpoint-setup
- **neon**: metrics-002-slow-queries
- **notifications**: alerts-001-error-alerts, alerts-003-notification-config
- **patterns**: logs-004-log-patterns
- **performance**: alerts-002-performance-alerts, metrics-001-api-response-time, metrics-002-slow-queries, sentry-003-performance-monitoring
- **postgres**: metrics-002-slow-queries
- **production**: sentry-001-unresolved-errors
- **queue**: health-002-service-checks, logs-004-log-patterns, metrics-003-resource-usage
- **releases**: sentry-004-release-tracking
- **resources**: metrics-003-resource-usage
- **reverb**: health-002-service-checks, logs-004-log-patterns
- **root-cause**: sentry-002-issue-analysis
- **search**: sentry-001-unresolved-errors
- **sentry**: alerts-001-error-alerts, metrics-001-api-response-time, sentry-001-unresolved-errors, sentry-002-issue-analysis, sentry-003-performance-monitoring, sentry-004-release-tracking, sentry-005-issue-management
- **slack**: alerts-003-notification-config
- **thresholds**: alerts-002-performance-alerts
- **tracing**: sentry-003-performance-monitoring
- **tracking**: sentry-004-release-tracking
- **triage**: sentry-005-issue-management
- **workflow**: sentry-005-issue-management
