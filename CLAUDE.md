# CLAUDE.md

Behavioral guidelines to reduce common LLM coding mistakes. Merge with project-specific instructions as needed.

**Tradeoff:** These guidelines bias toward caution over speed. For trivial tasks, use judgment.

## 1. Think Before Coding

**Don't assume. Don't hide confusion. Surface tradeoffs.**

Before implementing:
- State your assumptions explicitly. If uncertain, ask.
- If multiple interpretations exist, present them - don't pick silently.
- If a simpler approach exists, say so. Push back when warranted.
- If something is unclear, stop. Name what's confusing. Ask.

## 2. Simplicity First

**Minimum code that solves the problem. Nothing speculative.**

- No features beyond what was asked.
- No abstractions for single-use code.
- No "flexibility" or "configurability" that wasn't requested.
- No error handling for impossible scenarios.
- If you write 200 lines and it could be 50, rewrite it.

Ask yourself: "Would a senior engineer say this is overcomplicated?" If yes, simplify.

## 3. Surgical Changes

**Touch only what you must. Clean up only your own mess.**

When editing existing code:
- Don't "improve" adjacent code, comments, or formatting.
- Don't refactor things that aren't broken.
- Match existing style, even if you'd do it differently.
- If you notice unrelated dead code, mention it - don't delete it.

When your changes create orphans:
- Remove imports/variables/functions that YOUR changes made unused.
- Don't remove pre-existing dead code unless asked.

The test: Every changed line should trace directly to the user's request.

## 4. Goal-Driven Execution

**Define success criteria. Loop until verified.**

Transform tasks into verifiable goals:
- "Add validation" → "Write tests for invalid inputs, then make them pass"
- "Fix the bug" → "Write a test that reproduces it, then make it pass"
- "Refactor X" → "Ensure tests pass before and after"

For multi-step tasks, state a brief plan:
```
1. [Step] → verify: [check]
2. [Step] → verify: [check]
3. [Step] → verify: [check]
```

Strong success criteria let you loop independently. Weak criteria ("make it work") require constant clarification.

---

**These guidelines are working if:** fewer unnecessary changes in diffs, fewer rewrites due to overcomplication, and clarifying questions come before implementation rather than after mistakes.

---

# Project Guide: bot-fb

AI chatbot and CRM platform (LINE, Facebook Messenger, Telegram alerts; active live messaging channel is LINE) with admin web UI, follow-up automation, and real-time WebSocket updates.

## Repository Layout

- `backend/` — Laravel API, queue jobs, scheduler, Laravel Reverb WebSocket server
- `frontend/` — React + TypeScript + Vite admin web app
- `cloudflare/` — Production & staging Cloudflare Workers (`backend/`, `frontend/`) and deploy runbook
- `contracts/` — OpenAPI contract (`openapi.yaml`, `redocly.yaml`) shared with frontend codegen
- `docs/` — Architecture, debugging, gotchas, and operational guides

## Tech Stack & Versions

- **Backend:** PHP `^8.4` (`8.4.28` in production image), Laravel `^13.0`, Laravel Reverb `^1.6`, Sanctum `^4.0`, Pest `^4.0` / PHPUnit `^12.0`
- **Frontend:** React `^19.2.0`, TypeScript `~6.0.0`, Vite `^8.4.4`, Node `>=22.12.0`, Vitest `^4.0.18`, Playwright `^1.63.0`
- **Database & Storage:** PostgreSQL (Neon; CI uses `pgvector/pgvector:0.8.7-pg17`), Cloudflare R2 (`FILESYSTEM_DISK=r2`)

## Production Runtime (Cloudflare)

Full deploy, rollback, and secret procedures live in [cloudflare/README.md](cloudflare/README.md).

- **2 Workers (live):** `bot-fb-backend` (`api.botjao.com`, `ws.botjao.com`) and `bot-fb-frontend` (`www.botjao.com`). Reverb runs inside the backend container on `:8081`.
- **Container & Region:** Singleton `basic` container (1 GiB RAM, `maxInstances: 1`) pinned to `constraints.regions: ["ENAM"]` (`tiers: [1, 2]`). **Never use `APAC`** (OpenRouter returns 403) and **never revert to `OC`/`WNAM`** (unstable route to Neon).
- **Queue, Cache & Workers** (`cloudflare/backend/supervisord.conf.tpl`, *not* legacy `backend/Dockerfile`):
  - `QUEUE_CONNECTION=database`, `DB_QUEUE_RETRY_AFTER=360`, `CACHE_STORE=file`, `QUEUE_LLM_SPLIT_ENABLED=true`
  - `queue-worker-llm` (`numprocs=1`): `--queue=llm,webhooks,default --timeout=160`
  - `queue-worker-fast` (`numprocs=1`): `--queue=webhooks,default,low --timeout=160`
  - `scheduler`: `php artisan schedule:work` using `Schedule::useCache('database')` (`backend/routes/console.php`)

## Verification Commands (Match `.github/workflows/ci.yml`)

- **Backend (SQLite):** `cd backend && composer audit --ignore-severity=low --ignore-severity=medium --abandoned=report && php artisan test && vendor/bin/pint --test`
- **Backend (PostgreSQL):** `cd backend && php artisan test --exclude-group=sqlite-only` (with `DB_CONNECTION=pgsql`, `DB_EMULATE_PREPARES=true` against local/CI Postgres)
- **Frontend:** `cd frontend && npm run contract:check && npm audit --omit=dev --audit-level=high && npm run lint && npm run test && npm run build && npm run check:chunks && npx playwright test`
- **Cloudflare Workers & Entrypoint:** `cd cloudflare/backend && npm test && bash tests/entrypoint.test.sh` and `cd cloudflare/frontend && npm test`
- **CI Workflows:** `.github/workflows/ci.yml` and `.github/workflows/security.yml` (full-history `gitleaks`). `post-deploy-smoke` only checks live health URLs on push to `main`.

## Workflow & Safety Rules

- **PR-only into `main`:** Never push directly to `main`. Merging a PR does **not** auto-deploy; production updates happen only via `cf` deploy.
- **Cloudflare CLI (`cf`):** Use `cf` (`npm run deploy:live` / `npm run deploy:staging` in `cloudflare/backend` or `cloudflare/frontend`). **Never use `wrangler`** for deploy/secrets and **never run `cf auth login`**.
- **Approvals:** Explicit owner approval is required before any production deploy, database migration, or env/secret change.
- **Public Repository:** Never commit or log secrets, tokens, customer data, costs, Cloudflare account IDs, or Neon project IDs.
- **Database Isolation:** Tests must never connect to production databases (default `backend/phpunit.xml` uses SQLite `:memory:`).

## Known Gotchas

- **Do not remove `CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL`:** Required in `cloudflare/backend/cloudflare.config.ts`; omitting it silently blocks follow-up scans with `admin_url_missing` (`backend/app/Services/FollowUp/FollowUpCapabilities.php`).
- **Job timeout < `DB_QUEUE_RETRY_AFTER` (360s):** Every queued job's `$timeout` must stay below `360s` (`QueueRetryAfterTest`) to prevent duplicate reservation. `ProcessCustomerFollowUps` uses `$timeout = 240` with a `300s` `WithoutOverlapping` lock.
- **Keep long jobs on `low`:** Jobs dispatched to `low` (e.g. `ProcessCustomerFollowUps`, `ExtractEntitiesJob`) are not picked by `queue-worker-llm`, but `queue-worker-llm` still consumes `webhooks` and `default` (`--queue=llm,webhooks,default`), so unrouted or legacy jobs on `default` can still block customer replies. Always assign new long-running jobs explicitly to `low`.
- **Real production supervisor config:** Edit/inspect `cloudflare/backend/supervisord.conf.tpl` for live worker settings, not legacy `backend/Dockerfile`.
- **More references:** [docs/gotchas.md](docs/gotchas.md), [docs/debugging.md](docs/debugging.md), [docs/testing.md](docs/testing.md), [cloudflare/README.md](cloudflare/README.md).
