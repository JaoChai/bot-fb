---
id: sentry-004-release-tracking
title: Sentry Release Tracking on Cloudflare
impact: MEDIUM
impactDescription: "Linking Sentry events to git commit SHA and Cloudflare deployments speeds up regression triage"
category: sentry
tags: [sentry, releases, cloudflare, tracking]
relatedRules: [sentry-001-unresolved-errors, sentry-002-issue-analysis]
---

## Symptom

- Hard to tell whether a Sentry error started before or after a Cloudflare deploy
- Releases list in Sentry is empty or missing commit context

## Root Cause

1. `SENTRY_RELEASE` not set during build/deploy or not correlated with the deployed `origin/main` SHA
2. Worker deployment version ID not recorded alongside git SHA during release

## Diagnosis

```python
# Check recent Sentry releases
mcp__sentry__find_releases(
  organizationSlug='<sentry-org>',
  query='latest'
)
```

Cross-check against live Cloudflare deployments (from repository root):
```bash
(
  cd cloudflare/backend && \
  npx cf workers deployments list -m live --worker bot-fb-backend && \
  npx cf workers deployments list -m live --worker bot-fb-frontend
)
```

## Solution

1. **Record git SHA + Cloudflare Worker version ID + Container version/digest** for every live deploy in internal release notes (never commit internal account IDs to the public repo).
2. **If setting `SENTRY_RELEASE`:** Pass the git commit SHA via build/config (requires PR + approved deploy if changing `cloudflare.config.ts`).
3. **After every deploy:** Search Sentry for new or regressed issues (`firstSeen:-1h`, `environment:production`) and correlate timestamps with `started_at` of the new container instance.

## Verification

New Sentry events show `environment:production` and can be matched directly to the deployed git commit and Cloudflare Worker deployment timestamp.

## Prevention

- Always compare Sentry `firstSeen` timestamps against the Cloudflare rollout timestamp before deciding on rollback

## Project-Specific Notes

**BotFacebook Context:**
- `SENTRY_LARAVEL_DSN` is stored as a Cloudflare Worker `secret_text` binding on `bot-fb-backend` (`SENTRY_TRACES_SAMPLE_RATE=0.1` in `cloudflare/backend/cloudflare.config.ts`)
- Frontend uses `@sentry/react` (`frontend/package.json`)
