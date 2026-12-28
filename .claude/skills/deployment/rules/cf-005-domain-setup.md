---
id: cf-005-domain-setup
title: Custom Domains and WebSocket Routing
impact: MEDIUM
impactDescription: "Broken domain or WS host routing disrupts API webhooks, admin UI, and realtime chat updates"
category: cf
tags: [cloudflare, domain, dns, ssl, websocket]
relatedRules: [cf-004-service-config, health-001-endpoint-config]
---

## Symptom

- `api.botjao.com`, `ws.botjao.com`, or `www.botjao.com` returns 404/522/SSL error
- Admin WebSocket fails to upgrade (`101 Switching Protocols`)
- Removed staging/legacy domain still stays attached to a Worker

## Root Cause

1. Domain mismatch in `cloudflare/backend/cloudflare.config.ts` or `cloudflare/frontend/cloudflare.config.ts`
2. `REVERB_WS_HOSTS` / `REVERB_ALLOWED_ORIGINS` mismatch with `ws.botjao.com` / `www.botjao.com`
3. Removing a domain from `cloudflare.config.ts` does not automatically detach an already-bound Custom Domain on Cloudflare

## Diagnosis

```bash
# Edge routing checks for live domains
curl -sS -o /dev/null -w "%{http_code}\n" https://api.botjao.com/api/health        # expect 200
curl -sS -o /dev/null -w "%{http_code}\n" https://www.botjao.com/health            # expect 200
curl -sS -o /dev/null -w "%{http_code}\n" https://ws.botjao.com/apps/1/channels    # expect 404
curl -sS -o /dev/null -w "%{http_code}\n" https://ws.botjao.com/app/probe          # expect 426
curl -sS -o /dev/null -w "%{http_code}\n" https://api.botjao.com/app/probe         # expect 404
```

## Solution

1. **Verify domain declarations** in `cloudflare/backend/cloudflare.config.ts` (`["api.botjao.com", "ws.botjao.com"]`) and `cloudflare/frontend/cloudflare.config.ts` (`["www.botjao.com"]`).
2. **Verify Reverb routing vars** (`live`): `REVERB_WS_HOSTS=ws.botjao.com`, `REVERB_ALLOWED_ORIGINS=www.botjao.com`, `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8081`, `REVERB_SCHEME=http`.
3. **Detaching unused domains:** After deploy, check custom domains attached to the Worker and request explicit owner approval before removing any old domain.

## Verification

Re-run all five edge checks above plus an authenticated WebSocket handshake to `wss://ws.botjao.com/app/<key>` (expect `101`; never print the key in logs).

## Prevention

- Keep `cloudflare/backend/src/index.test.ts` and `config.test.ts` covering `classifyWsRequest` and live domain lists
- Never expose `workersDev` or `previewUrls` on live `bot-fb-backend`

## Project-Specific Notes

**BotFacebook Context:**
- `bot-fb-backend` serves both `api.botjao.com` (`:8080`) and `ws.botjao.com` (Worker forwards to Reverb on container port `8081`, bound to `0.0.0.0:8081`) from a single container
- `staging` uses `cf-api.botjao.com`, `cf-ws.botjao.com`, and `cf-app.botjao.com`
