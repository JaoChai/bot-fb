---
id: {prefix}-{number}-{slug}
title: {Title}
impact: CRITICAL | HIGH | MEDIUM | LOW
impactDescription: "{One-line impact description}"
category: sentry | logs | metrics | alerts | health
tags: [{tag1}, {tag2}, {tag3}]
relatedRules: [{related-rule-id}]
---

## Symptom

- Observable symptom 1
- Observable symptom 2

## Root Cause

1. Cause 1
2. Cause 2

## Diagnosis

### Quick Check

```bash
# Check health endpoints
curl -sS https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime

# Check Cloudflare logs or Sentry
# cf o11y telemetry query (runnable syntax in ../../deployment/rules/cf-003-log-analysis.md)
# mcp__sentry__search_issues(...)
```

## Solution

### Fix Steps

1. **Step one** (obtain explicit owner approval before any deploy, migration, or env/secret change)

## Verification

```bash
curl -sS https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime
```

## Prevention

- Preventive measure 1
- Preventive measure 2

## Project-Specific Notes

**BotFacebook Context:**
- Runtime: Cloudflare Workers & Containers (`bot-fb-backend` in `ENAM`, `bot-fb-frontend`)
- Logs: Cloudflare Observability (`cf o11y`) + Sentry
- Database: Neon PostgreSQL (`QUEUE_CONNECTION=database`, `CACHE_STORE=file`)
