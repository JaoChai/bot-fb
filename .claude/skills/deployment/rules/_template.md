---
id: {prefix}-{number}-{slug}
title: {Title}
impact: CRITICAL|HIGH|MEDIUM|LOW
impactDescription: "{Brief impact statement}"
category: {category}
tags: [{tag1}, {tag2}, {tag3}]
relatedRules: [{related-rule-1}, {related-rule-2}]
---

## Symptom

- Observable problem 1
- Observable problem 2

## Root Cause

1. Primary cause
2. Secondary cause

## Diagnosis

### Quick Check

All commands below start from the repository root.

```bash
# Check container instances and recent observability logs (use -m live or -m staging)
(
  cd cloudflare/backend && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live && \
  npx cf o11y telemetry query --help  # runnable syntax in cf-003-log-analysis.md
)
```

## Solution

### Fix Steps

1. **Step one** (obtain explicit owner approval before any production deploy, migration, or env/secret change)
```bash
# Command or action using cf CLI (never wrangler, never cf auth login)
```

## Verification

```bash
curl -sS https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime
```

## Prevention

- Prevention measure 1
- Prevention measure 2

## Project-Specific Notes

**BotFacebook Context:**
- Production runs on Cloudflare Workers & Containers (`bot-fb-backend`, `bot-fb-frontend`)
- Container region pinned to `ENAM` (`tiers: [1, 2]`); never `APAC`, `OC`, or `WNAM`
- Public repo: never commit or log secrets, customer data, or account/project IDs
