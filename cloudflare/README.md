# bot-fb on Cloudflare — Runbook

โครงสร้าง Cloudflare stack ทั้งหมดของ `bot-fb` (ย้ายจาก Railway โดยเก็บ Neon Postgres เดิม)
ตามดีไซน์ `docs/superpowers/specs/2026-12-09-cloudflare-migration-design.md`:

| Worker | โดเมน | หน้าที่ | Container |
|---|---|---|---|
| `bot-fb-frontend` | `www.botjao.com` | Static Assets + SPA fallback + `/health` (Task 3, แยก branch) | ไม่มี |
| `bot-fb-backend` | `api.botjao.com` | HTTP router ทุก path → container:8080 + Cron `* * * * *` keep-warm | `basic` (1 GiB RAM) |
| `bot-fb-reverb` | `ws.botjao.com` | WebSocket upgrade + REST probe → container:8080 | `lite` (256 MiB RAM) |

- ทุก env (secrets/vars) ที่ Worker เห็น จะถูกส่งต่อเป็น process env ของ container
  (`src/index.ts` forward ทุกค่าที่เป็น string) — แก้ env แล้วต้อง **restart container** (ด้านล่าง)
- Safety flags ของ backend เป็น **fail-closed**: ไม่ตั้ง/ตั้งผิด = `false` เสมอ

---

## 1. Secrets และ vars ที่ต้องตั้ง (ค่าทั้งหมดผ่าน `wrangler secret put` เท่านั้น ห้ามใส่ในไฟล์)

### `bot-fb-backend` (และ `-staging`)
```sh
wrangler secret put APP_KEY                # base64:... เดิมจาก Railway
wrangler secret put APP_URL                # https://cf-api.botjao.com (staging) / https://api.botjao.com (prod)
wrangler secret put DB_URL                 # Neon: staging → branch cf-staging / prod → production
wrangler secret put MHHA_ACC_DATABASE_URL  # ใส่เฉพาะ production (staging ไม่ใส่ ตาม design)
wrangler secret put OPENROUTER_API_KEY
wrangler secret put R2_ACCESS_KEY_ID
wrangler secret put R2_SECRET_ACCESS_KEY
wrangler secret put R2_BUCKET              # bot-fb-staging (staging) / bucket production
wrangler secret put R2_ENDPOINT
wrangler secret put REVERB_APP_ID
wrangler secret put REVERB_APP_KEY
wrangler secret put REVERB_APP_SECRET
```

### vars (ใช้ `wrangler.jsonc` `"vars"` หรือ env-specific) — ค่าที่ไม่ใช่ความลับ
| var | staging | production (cutover) |
|---|---|---|
| `QUEUE_CONNECTION` | `database` | `database` |
| `CACHE_STORE` | `database` | `database` |
| `SESSION_DRIVER` | `database` | `database` |
| `FILESYSTEM_DISK` | `r2` | `r2` (**บังคับ** — boot guard ปฏิเสธค่าอื่นเมื่อ APP_ENV=production) |
| `CACHE_PREFIX` | `botfb_cf_staging_` | `botfb_cf_` (กันชน key กับ Railway ช่วง parallel) |
| `APP_ENV` | `staging` | `production` |
| `APP_DEBUG` | `true` | `false` |
| `CLOUDFLARE_CONTAINER` | `true` | `true` |
| `CORS_ALLOWED_ORIGINS` | `https://cf-app.botjao.com` | `https://www.botjao.com` |
| `SANCTUM_STATEFUL_DOMAINS` | `cf-app.botjao.com` | `www.botjao.com` |
| `REVERB_HOST` | `cf-ws.botjao.com` | `ws.botjao.com` |
| `REVERB_ALLOWED_ORIGINS` | `cf-app.botjao.com` | `www.botjao.com` |
| `ENABLE_SCHEDULER` | **`false` รอบแรก** (เปิดหลัง sanitize เสร็จ — ด้านล่าง) | `false` จนถึง Phase 5 cutover → `true` |
| `ENABLE_QUEUE_WORKERS` | **`false` รอบแรก** (เปิดหลัง sanitize เสร็จ — ด้านล่าง) | `false` จนถึง Phase 5 cutover → `true` |
| `RUN_MIGRATIONS_ON_BOOT` | `false` | `false` (migrate รันเองด้วย `wrangler` exec ตอน deploy schema) |

**Staging รอบแรกต้องขึ้นด้วย `ENABLE_SCHEDULER=false` + `ENABLE_QUEUE_WORKERS=false`** จนกว่าจะล้างข้อมูล
ตาม §3 เสร็จแล้ว จึงค่อยตั้ง `true` และ restart container ถ้า `DB_URL` ชี้ผิดไป production จะชนระบบจริงทันที
ชั้นกันที่สอง (entrypoint, fail-closed): เมื่อ `APP_ENV=staging` ขอเปิดงานพื้นหลัง entrypoint จะเช็คว่า DB ที่เชื่อมอยู่
มี sentinel ตาราง `cloudflare_staging_guard` ค่า `cf-staging` หรือไม่ — ไม่มี = บังคับปิด scheduler/workers ทันที
(เจอใน log เป็น `STAGING GUARD: ... forcing ... off`) **ห้ามสร้าง sentinel นี้บน production DB เด็ดขาด**

### `bot-fb-reverb` (และ `-staging`)
```sh
wrangler secret put APP_KEY
wrangler secret put REVERB_APP_ID
wrangler secret put REVERB_APP_KEY
wrangler secret put REVERB_APP_SECRET
```
vars: `REVERB_HOST` (= โดเมนตัวเอง), `REVERB_ALLOWED_ORIGINS` (= โดเมน frontend, hostname ล้วน)

---

## 2. คำสั่ง deploy

```sh
# Backend — staging
cd cloudflare/backend
npm install
npx wrangler deploy -e staging         # สร้าง image จาก repo root + push ขึ้น Cloudflare

# Backend — production
npx wrangler deploy

# Reverb
cd ../reverb
npm install
npx wrangler deploy -e staging
npx wrangler deploy

# Frontend (Task 3 — อยู่บน branch feat/cloudflare-frontend)
cd ../frontend
npm install && npx wrangler deploy -e staging
```

หมายเหตุ build: Dockerfile build จาก **root ของ repo** (`image_build_context: "../.."`) —
`cloudflare/*/Dockerfile.dockerignore` กัน `.env` / `.git` / `frontend/` / `backend/vendor`
หลุดเข้า image แล้ว ห้ามลบไฟล์นั้น

### Rollout/restart หลังเปลี่ยน env หรือ secret
เปลี่ยน env/secret แล้วต้องให้ container โหลดค่าใหม่ (supervisord + `config:cache`):
```sh
npx wrangler deploy    # deploy ใหม่ = rollout ครั้งใหม่ (image เดิมถ้าไม่แก้ Dockerfile)
```
ยืนยันจาก log ว่าหลัง restart: scheduler/workers เข้าสถานะ RUNNING เฉพาะเมื่อ flag เป็น `true`

### ตรวจหลัง deploy
```sh
curl -fsS https://cf-api.botjao.com/up
curl -fsS https://cf-api.botjao.com/api/health
curl -fsS https://cf-api.botjao.com/api/health/realtime
curl -fsS https://cf-app.botjao.com/health          # {"status":"ok"}
```

---

## 3. เตรียม staging DB (Neon Branch `cf-staging`)

```sh
# 1) สร้าง branch cf-staging จาก production บน Neon แล้วตั้ง STAGING_DB_URL (env เท่านั้น)
# 2) สร้าง sentinel ของ guard บน branch เท่านั้น — **ห้ามสร้าง sentinel บน production DB เด็ดขาด**
#    (sentinel คือหลักฐานเดียวว่าสคริปต์ล้างข้อมูลและ entrypoint กำลังชี้ branch จริง)
psql "$STAGING_DB_URL" -c "CREATE TABLE cloudflare_staging_guard (marker text NOT NULL); INSERT INTO cloudflare_staging_guard (marker) VALUES ('cf-staging');"
# 3) ล้างข้อมูลจริง/งานค้าง + ข้อมูลส่วนตัวลูกค้า (มี guard ปฏิเสธถ้าไม่ใช่ staging):
#    - ปิด/ล้าง credentials: bots (token/secret/webhook_url/webhook_forwarder_enabled),
#      flow_plugins (telegram), bot_settings, bot_hitl_settings.lead_recovery_enabled, user_settings
#    - TRUNCATE ข้อมูลลูกค้า + งานค้าง: conversations, messages, customer_profiles,
#      lead_recovery_logs, follow_up_approvals, follow_up_sales_signals,
#      message_aggregation_groups, conversation_response_leases, orders, order_items,
#      slip_verifications, account_deliveries(+items), injection_attempts_log, rag_cache,
#      reply_phase_timings, activity_logs, notifications, idempotency_keys,
#      failed_jobs, job_batches, cache, cache_locks, jobs
#      (ชื่อตาราง/คอลัมน์ตรวจจาก migrations จริง; qa_evaluation_logs และ second_ai_logs
#      ถูก migration ลบทิ้งไปแล้วจึงไม่อยู่ในรายการ)
psql "$STAGING_DB_URL" -v ON_ERROR_STOP=1 -f cloudflare/scripts/sanitize-staging-db.sql
# 4) ตรวจ: SELECT verification ท้ายสคริปต์ต้องเป็น 0 ทุกแถว
```
สคริปต์ยืนยันแล้วบน Postgres จำลอง (pgvector, schema จาก `php artisan migrate` จริง): ล้าง/ทำให้ระบุตัว
ไม่ได้ครบทุกตาราง (verification เหลือ 0 ทุกแถว), guard abort เมื่อชื่อ DB มีคำว่า prod / ไม่มี sentinel /
ค่า sentinel ไม่ใช่ `cf-staging` และไม่แก้ข้อมูลใด ๆ เมื่อ abort (rollback ทั้ง transaction)

---

## 4. Checklist สลับ DNS จริง (Phase 5 — ต้องได้รับอนุมัติเจ้านาย, ช่วง 04:30–05:30 น. เวลาไทย)

1. [ ] Build/deploy `bot-fb-frontend` production ให้เสร็จ **ก่อน** หยุด Railway
2. [ ] ตรวจคิว Railway: `/api/health/realtime` → `queue.depth === 0`
3. [ ] หยุด Railway `backend` service (ตัด scheduler/worker เดิม)
4. [ ] อัปเดต env ของ `bot-fb-backend`/`bot-fb-reverb` เป็นโดเมน production ตามตาราง §1
      + `ENABLE_SCHEDULER=true`, `ENABLE_QUEUE_WORKERS=true` แล้ว **restart containers**
5. [ ] ลบ CNAME เดิม `api.botjao.com` / `www.botjao.com` (→ `8z84b99q.up.railway.app`)
      แล้วผูก Custom Domains: `api.botjao.com`→backend, `www.botjao.com`→frontend,
      `ws.botjao.com`→reverb
6. [ ] ตรวจ 5 จุด: `/api/health`, `/up`, `/api/health/realtime` (queue.ok=true),
      `www.botjao.com/health` `{"status":"ok"}`, WebSocket เชื่อมต่อผ่านหน้าแชท
7. [ ] เฝ้าดูรอบเช้า 08:00–10:00 (follow-up รอบ 08:15/09:00, Neon CU/connections)

### Rollback (< 3 นาที)
1. `ENABLE_SCHEDULER=false` + `ENABLE_QUEUE_WORKERS=false` แล้ว **restart `BackendContainer`**
   จนยืนยันใน log ว่า scheduler/workers หยุดจริง (กันซ้อนกับ Railway)
2. ถอด Custom Domains ทั้งสาม แล้วคืน CNAME เดิมของ Railway (`8z84b99q.up.railway.app`)
3. สตาร์ท Railway `backend` → ตรวจ `/api/health` + `/api/health/realtime` + `/health` กลับมา 200
4. ข้อมูลไม่หาย (ใช้ Neon ก้อนเดิม)

---

## 5. คำสั่งตรวจก่อน merge (ทีม Backend ใช้แล้ว ผ่านครบ)

```sh
# Unit/feature tests ของ Worker + entrypoint
cd cloudflare/backend && npm test && bash tests/entrypoint.test.sh
cd ../reverb && npm test

# Docker build + ตรวจไม่มี .env หลุดเข้า image
docker build -f cloudflare/backend/Dockerfile -t bot-fb-cf-backend:test .
docker run --rm --entrypoint sh bot-fb-cf-backend:test -c 'test ! -f /var/www/html/.env && echo CLEAN'
docker build -f cloudflare/reverb/Dockerfile -t bot-fb-cf-reverb:test .
docker run --rm --entrypoint sh bot-fb-cf-reverb:test -c 'test ! -f /var/www/html/.env && echo CLEAN'

# Backend (Railway-compatible) ทั้งชุด
cd backend && ./vendor/bin/phpunit && ./vendor/bin/pint --test
```
