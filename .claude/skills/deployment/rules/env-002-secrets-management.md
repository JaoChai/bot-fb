---
id: env-002-secrets-management
title: Secrets Management Best Practices
impact: HIGH
impactDescription: "Exposed secrets in this public repository lead to immediate credential compromise"
category: env
tags: [secrets, security, api-keys, credentials]
relatedRules: [env-001-required-vars, env-003-config-sync]
---

## Symptom

- Secrets passed on command lines, printed in logs, or committed to git
- `.github/workflows/security.yml` (`gitleaks`) fails on PR or push

## Root Cause

1. Passing secret values as CLI arguments or shell history
2. Printing `.env` files or response headers/tokens to stdout/logs
3. Putting secret values in `cloudflare.config.ts` (`bindings.text`) instead of Cloudflare Worker `secret_text`

## Diagnosis

All commands below start from the repository root.

```bash
# Verify .env files are never tracked by git
git ls-files | grep -E '(^|/)\.env$' || echo "OK: no .env tracked"

# Check .gitignore and Docker ignore rules
grep -n '\.env' .gitignore cloudflare/backend/Dockerfile.dockerignore
```

## Solution

> **Approval Required:** Updating or rotating live secrets requires explicit owner approval.

1. **Always pass secrets via `stdin` to `cf` (no trailing newline):**
   ```bash
   (cd cloudflare/backend && printf '%s' "$SECRET_VALUE" | npx cf workers secrets update <NAME> -m live --worker bot-fb-backend --type secret_text)
   ```
2. **Never commit secrets or internal IDs** (Cloudflare account IDs, Neon project IDs, tokens, customer data) into this public repo.
3. **Keep `cloudflare/backend/Dockerfile.dockerignore`** excluding `.env*` and `.git`.
4. **If a secret is ever exposed:** Stop immediately, report to owner/PM, and rotate the credential.

## Verification

Confirm `.github/workflows/security.yml` (`secrets (gitleaks, full history)`) passes on the PR.

## Prevention

- Reference secrets only by env var name, never by value
- Keep all non-secret vars in `cloudflare.config.ts` and all secrets in Cloudflare Worker `secret_text` bindings

## Project-Specific Notes

**BotFacebook Context:**
- `JaoChai/bot-fb` is a **public repository** scanned on every PR and weekly by `gitleaks`
- Never use `wrangler secret put`; always use `cf workers secrets update` via stdin
