# Deployment Rules Reference

> Auto-generated from rule files. Do not edit directly.
> Generated: 2026-12-28 14:52

## Table of Contents

**Total Rules: 18**

- [Cloudflare Workers & Containers](#cf) - 6 rules (1 CRITICAL)
- [Environment & Secrets](#env) - 4 rules (1 CRITICAL)
- [Health Checks](#health) - 3 rules (2 HIGH)
- [Troubleshooting](#troubleshoot) - 3 rules (1 CRITICAL)
- [Rollback & Recovery](#rollback) - 2 rules (2 CRITICAL)

## Impact Levels

| Level | Description |
|-------|-------------|
| **CRITICAL** | Runtime failures, data loss, security issues |
| **HIGH** | UX degradation, performance issues |
| **MEDIUM** | Code quality, maintainability |
| **LOW** | Nice-to-have, minor improvements |

## Cloudflare Workers & Containers
<a name="cf"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [cf-001-deploy-failure](rules/cf-001-deploy-failure.md) | **CRITICAL** | Cloudflare Deployment Failure |
| [cf-002-build-error](rules/cf-002-build-error.md) | **HIGH** | Container and Asset Build Errors |
| [cf-003-log-analysis](rules/cf-003-log-analysis.md) | **HIGH** | Cloudflare Observability Log Analysis |
| [cf-004-service-config](rules/cf-004-service-config.md) | MEDIUM | Worker, Container, and Supervisord Configuration |
| [cf-005-domain-setup](rules/cf-005-domain-setup.md) | MEDIUM | Custom Domains and WebSocket Routing |
| [cf-006-scaling](rules/cf-006-scaling.md) | LOW | Container Sizing and Worker Concurrency |

## Environment & Secrets
<a name="env"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [env-001-required-vars](rules/env-001-required-vars.md) | **CRITICAL** | Missing Required Environment Variables |
| [env-002-secrets-management](rules/env-002-secrets-management.md) | **HIGH** | Secrets Management Best Practices |
| [env-003-config-sync](rules/env-003-config-sync.md) | MEDIUM | Environment Config Sync and Container Restart |
| [env-004-env-mismatch](rules/env-004-env-mismatch.md) | MEDIUM | Environment Mode Mismatch (Live vs Staging) |

## Health Checks
<a name="health"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [health-001-endpoint-config](rules/health-001-endpoint-config.md) | **HIGH** | Health Endpoint Configuration |
| [health-002-component-checks](rules/health-002-component-checks.md) | **HIGH** | Component Health Checks (DB, Queue, Cache, Reverb) |
| [health-003-monitoring-setup](rules/health-003-monitoring-setup.md) | MEDIUM | Production Monitoring and Keep-Warm Setup |

## Troubleshooting
<a name="troubleshoot"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [troubleshoot-001-500-errors](rules/troubleshoot-001-500-errors.md) | **CRITICAL** | Debugging Production 500 Errors |
| [troubleshoot-002-slow-response](rules/troubleshoot-002-slow-response.md) | **HIGH** | Slow Response and Queue Latency |
| [troubleshoot-003-connection-issues](rules/troubleshoot-003-connection-issues.md) | **HIGH** | Connection and Network Issues |

## Rollback & Recovery
<a name="rollback"></a>

| Rule | Impact | Title |
|------|--------|-------|
| [rollback-001-procedure](rules/rollback-001-procedure.md) | **CRITICAL** | Cloudflare Worker and Container Rollback Procedure |
| [rollback-002-database-migration](rules/rollback-002-database-migration.md) | **CRITICAL** | Database Migration Safety and Recovery |

## Quick Reference by Tag

- **500**: troubleshoot-001-500-errors
- **api-keys**: env-002-secrets-management
- **build**: cf-002-build-error
- **cache**: health-002-component-checks
- **cf**: cf-001-deploy-failure, cf-003-log-analysis, rollback-001-procedure
- **cloudflare**: cf-001-deploy-failure, cf-002-build-error, cf-003-log-analysis, cf-004-service-config, cf-005-domain-setup, cf-006-scaling, health-001-endpoint-config, health-003-monitoring-setup, rollback-001-procedure
- **composer**: cf-002-build-error
- **config**: cf-004-service-config, env-001-required-vars, env-003-config-sync
- **connection**: troubleshoot-003-connection-issues
- **container**: cf-004-service-config
- **credentials**: env-002-secrets-management
- **cron**: health-003-monitoring-setup
- **database**: health-002-component-checks, rollback-002-database-migration, troubleshoot-003-connection-issues
- **debugging**: cf-003-log-analysis, env-004-env-mismatch, troubleshoot-001-500-errors, troubleshoot-002-slow-response
- **deploy**: cf-001-deploy-failure
- **dns**: cf-005-domain-setup
- **docker**: cf-002-build-error
- **domain**: cf-005-domain-setup
- **endpoint**: health-001-endpoint-config
- **environment**: env-001-required-vars, env-003-config-sync, env-004-env-mismatch
- **error**: troubleshoot-001-500-errors
- **failure**: cf-001-deploy-failure
- **health**: health-001-endpoint-config, health-002-component-checks, health-003-monitoring-setup
- **logs**: cf-003-log-analysis
- **migration**: rollback-002-database-migration
- **monitoring**: health-003-monitoring-setup
- **neon**: rollback-002-database-migration
- **network**: troubleshoot-003-connection-issues
- **npm**: cf-002-build-error
- **observability**: cf-003-log-analysis
- **performance**: cf-006-scaling, troubleshoot-002-slow-response
- **postgres**: rollback-002-database-migration
- **production**: cf-001-deploy-failure, env-001-required-vars, env-003-config-sync, env-004-env-mismatch, rollback-001-procedure, troubleshoot-001-500-errors
- **queue**: health-002-component-checks
- **recovery**: rollback-001-procedure
- **region**: cf-004-service-config
- **resources**: cf-006-scaling
- **reverb**: health-002-component-checks
- **rollback**: rollback-001-procedure, rollback-002-database-migration
- **scaling**: cf-006-scaling
- **secrets**: env-002-secrets-management
- **security**: env-002-secrets-management
- **sentry**: health-003-monitoring-setup
- **slow**: troubleshoot-002-slow-response
- **ssl**: cf-005-domain-setup
- **staging**: env-004-env-mismatch
- **supervisord**: cf-004-service-config
- **sync**: env-003-config-sync
- **timeout**: troubleshoot-002-slow-response, troubleshoot-003-connection-issues
- **troubleshoot**: troubleshoot-001-500-errors, troubleshoot-002-slow-response, troubleshoot-003-connection-issues
- **variables**: env-001-required-vars
- **verification**: health-001-endpoint-config
- **websocket**: cf-005-domain-setup
- **workers**: cf-006-scaling
