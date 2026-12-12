# bot-fb on Cloudflare — Runbook

โครงสร้าง Cloudflare stack ทั้งหมดของ `bot-fb` (ย้ายจาก Railway โดยเก็บ Neon Postgres เดิม)
ตามดีไซน์ `docs/superpowers/specs/2026-12-09-cloudflare-migration-design.md`:

| Worker | โดเมน | หน้าที่ | Container |
|---|---|---|---|
| `bot-fb-frontend` | `www.botjao.com` | Static Assets + SPA fallback + `/health` (Task 3, รวม branch มาแล้ว) | ไม่มี |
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
wrangler secret put FACEBOOK_APP_SECRET       # config/services.php (Graph API ของ Meta)
wrangler secret put TELEGRAM_ALERT_WEBHOOK_SECRET  # config/services.php (webhook Telegram alert)
```

### vars (ใช้ `wrangler.jsonc` `"vars"` หรือ env-specific) — ค่าที่ไม่ใช่ความลับ
| var | staging | production (cutover) |
|---|---|---|
| `DB_CONNECTION` | `pgsql` (**บังคับ** — ค่าปริยายของ config คือ `sqlite` ถ้าไม่ตั้ง) | `pgsql` |
| `BROADCAST_CONNECTION` | `reverb` (**บังคับ** — ค่าปริยายคือ `null` จึงไม่มี realtime) | `reverb` |
| `QUEUE_CONNECTION` | `database` | `database` |
| `CACHE_STORE` | `file` (**ประกาศใน `wrangler.jsonc` แล้ว** — ตัดรอบไป Neon ของ cache/rate-limit: container เดียว `max_instances: 1` ใช้ดิสก์ร่วมกันหมด (php-fpm + scheduler + queue workers) mutex ของ scheduler และควบคุม restart worker ยังล็อกที่ store `database` แยกต่างหากในโค้ดอยู่แล้ว ไม่ได้รับผล) | `file` (ค่าเดียวกัน) |
| `SESSION_DRIVER` | `cookie` (**ประกาศใน `wrangler.jsonc` แล้ว** — แอปเป็น API-only ใช้ Sanctum Bearer อยู่แล้ว ตัด query session ไป Neon ออก 100%) | `cookie` (ค่าเดียวกัน) |
| `REGISTRATION_OPEN` | `false` (**ปิดถาวรใน `wrangler.jsonc` env.staging แล้ว ตั้งแต่รอบ 4 (2026-12-12) — ก่อนหน้านี้ไฟล์ยังเขียน `true` และ staging ถูกปิดชั่วคราวด้วย CLI `--var REGISTRATION_OPEN:false` ซึ่ง deploy ถัดไปจะอ่านค่าจากไฟล์กลับมา บัญชีทดสอบของ QA seed เข้าฐานตรงๆ แทน**) | `false` / ไม่ตั้ง (**ห้ามเปิด** — ปิดรับสมัครเป็นค่าเริ่มต้น) |
| `DB_PERSISTENT` | `false` (ค่าเริ่มต้นใน `wrangler.jsonc` env.staging แล้ว — ทดลองรอบ 4 ใช้ connection PostgreSQL ซ้ำข้ามคำขอ HTTP (`PDO::ATTR_PERSISTENT`) โค้ดฉีดให้เฉพาะ HTTP/PHP-FPM CLI worker/scheduler ปิดเสมอ และ production vars / Railway **ห้ามใส่คีย์นี้** เวลาทดลอง DevOps ตั้ง `--var DB_PERSISTENT:true` แล้วต้องรีสตาร์ต container จนเห็น boot log `db_persistent=true`) | **ห้ามตั้ง** (คง connection ต่อคำขอตามเดิม) |
| `FILESYSTEM_DISK` | `local` (**ชั่วคราว** — ไม่มีกุญแจ R2 ของ staging ตอนนี้ ตั้งใน `wrangler.jsonc` env.staging ไฟล์อยู่บนดิสก์ container และ**หายเมื่อ container รีสตาร์ต** ยอมรับได้เฉพาะ staging) | `r2` (**บังคับ** — boot guard ปฏิเสธค่าอื่นเมื่อ APP_ENV=production) |
| `CACHE_PREFIX` | `botfb_cf_staging_` | `botfb_cf_` (กันชน key กับ Railway ช่วง parallel) |
| `APP_ENV` | `staging` | `production` |
| `APP_DEBUG` | `true` | `false` |
| `CLOUDFLARE_CONTAINER` | `true` | `true` |
| `CORS_ALLOWED_ORIGINS` | `https://cf-app.botjao.com` | `https://www.botjao.com` |
| `SANCTUM_STATEFUL_DOMAINS` | `cf-app.botjao.com` | `www.botjao.com` |
| `REVERB_HOST` | `cf-ws.botjao.com` | `ws.botjao.com` |
| `REVERB_ALLOWED_ORIGINS` | `cf-app.botjao.com` | `www.botjao.com` |
| `REVERB_SCALING_ENABLED` | `false` (**ปิด** — ไม่มี Redis บน Cloudflare กัน reverb พยายามต่อ Redis pub/sub) | `false` |
| `ENABLE_SCHEDULER` | **`false` รอบแรก** (เปิดหลัง sanitize เสร็จ — ด้านล่าง) | `false` จนถึง Phase 5 cutover → `true` |
| `ENABLE_QUEUE_WORKERS` | **`false` รอบแรก** (เปิดหลัง sanitize เสร็จ — ด้านล่าง) | `false` จนถึง Phase 5 cutover → `true` |
| `RUN_MIGRATIONS_ON_BOOT` | `false` | `false` (migrate รันเองด้วย `wrangler` exec ตอน deploy schema) |

**การ deploy ที่ตามมาด้วย vars ในไฟล์:** `CACHE_STORE` / `SESSION_DRIVER` / `REGISTRATION_OPEN` เป็นค่าฝั่ง Cloudflare เท่านั้น **ห้ามเอาไปแตะค่าเดียวกันบน Railway** (ระบบจริงใช้ Redis และคนละสถาปัตยกรรม) ทั้ง `wrangler.jsonc` ของ backend และ reverb ตั้ง `keep_vars: true` ไว้แล้ว เพื่อให้ deploy ไม่ลบ vars ที่ตั้งไว้บน dashboard (APP_ENV, DB_CONNECTION, BROADCAST_CONNECTION, REVERB_HOST ฯลฯ ซึ่งยังอยู่บน dashboard ไม่ได้อยู่ในไฟล์) — ถ้าวันหนึ่งจะย้ายทุก var เข้าไฟล์ให้ลบ keep_vars ทิ้งพร้อมกันทั้งสองตัว

**Staging รอบแรกต้องขึ้นด้วย `ENABLE_SCHEDULER=false` + `ENABLE_QUEUE_WORKERS=false`** จนกว่าจะล้างข้อมูล
ตาม §3 เสร็จแล้ว จึงค่อยตั้ง `true` และ restart container ถ้า `DB_URL` ชี้ผิดไป production จะชนระบบจริงทันที
ชั้นกันที่สอง (entrypoint, fail-closed): `APP_ENV` **ทุกค่าที่ไม่ใช่ `production`** (ไม่สนตัวพิมพ์ รวมค่าว่าง/ไม่ได้ตั้ง/พิมพ์ผิด
เช่น `stagging`) ที่ขอเปิดงานพื้นหลัง entrypoint จะเช็คว่า DB ที่เชื่อมอยู่มี sentinel ตาราง `cloudflare_staging_guard`
ค่า `cf-staging` หรือไม่ — ไม่มี = บังคับปิด scheduler/workers ทันที (เจอใน log เป็น `GUARD: ... forcing ... off`)
ส่วน `APP_ENV=production` ไม่ต้องมี sentinel ทำงานตาม flag เดิม **ห้ามสร้าง sentinel นี้บน production DB เด็ดขาด**

### `bot-fb-reverb` (และ `-staging`)
```sh
wrangler secret put APP_KEY
wrangler secret put REVERB_APP_ID
wrangler secret put REVERB_APP_KEY
wrangler secret put REVERB_APP_SECRET
```
vars: `REVERB_HOST` (= โดเมนตัวเอง), `REVERB_ALLOWED_ORIGINS` (= โดเมน frontend, hostname ล้วน),
`REVERB_SCALING_ENABLED=false` (**ปิด** — ไม่มี Redis บน Cloudflare กัน reverb พยายามต่อ Redis pub/sub),
`CACHE_STORE=array` (**บังคับ B3** — container ของ reverb ไม่มีไฟล์ฐานข้อมูล ค่าปริยาย `database`
ทำ Reverb crash ตอนบูต `Database file at path [.../database.sqlite] does not exist`; ใช้ cache ในหน่วยความจำ
ได้เพราะ Worker นี้รัน container เดียว `max_instances: 1` — ประกาศไว้แล้วใน `wrangler.jsonc` ทั้ง production และ staging)
หมายเหตุ `REVERB_SERVER`: ค่า default (`reverb`) ไม่ต้องตั้ง — ส่วน `REVERB_SERVER_HOST/PORT` ควบคุมพอร์ตภายใน container ซึ่ง Dockerfile จัดให้แล้ว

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

# Frontend (Task 3 — รวมใน branch นี้แล้ว)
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
#      sessions, personal_access_tokens, password_reset_tokens (QA N2 — ไม่แตะ users)
#      (ชื่อตาราง/คอลัมน์ตรวจจาก migrations จริง; qa_evaluation_logs และ second_ai_logs
#      ถูก migration ลบทิ้งไปแล้วจึงไม่อยู่ในรายการ)
psql "$STAGING_DB_URL" -v ON_ERROR_STOP=1 -f cloudflare/scripts/sanitize-staging-db.sql
# 4) ตรวจ: SELECT verification ท้ายสคริปต์ต้องเป็น 0 ทุกแถว
# 5) ก่อนทดสอบข้อความเข้า (QA N3): สร้าง webhook URL ใหม่ให้บอททดสอบก่อนเสมอ —
#    sanitize ตั้ง bots.webhook_url = NULL แล้ว และ controller ขาเข้าทุกช่องทางหาบอทจาก
#    คอลัมน์นี้ (Bot::where('webhook_url', …) ใน LINEWebhookController / FacebookWebhookController /
#    TelegramWebhookController) บอทที่ webhook_url เป็น NULL จะรับข้อความเข้าไม่ได้เลย
#    วิธี (จากโค้ดจริง ไม่ใช่การเดา): ใส่ credentials บอททดสอบกลับเข้ามาก่อน (sanitize ล้าง
#    channel_access_token/channel_secret ทิ้ง) แล้วเรียก POST /api/bots/{bot}/regenerate-webhook
#    (routes/api.php:136 → BotController::regenerateWebhook) ซึ่งสร้าง URL ใหม่ด้วย
#    generateWebhookUrl(): config('app.url') + /api/webhook/ + Str::random(32)
#    (telegram ใช้ /api/webhook/telegram/) — ตั้ง secret APP_URL ให้ตรงโดเมน staging ก่อน
#    Telegram: regenerateWebhook เรียก setupTelegramWebhook() ยิง setWebhook ให้ Telegram เอง
#    เมื่อมี channel_access_token; LINE/Facebook: เอา URL ใหม่ไปตั้งที่ LINE Developers Console /
#    Meta App dashboard เอง (ระบบไม่ยิงลงทะเบียนให้ช่องทางนี้)
```
สคริปต์ยืนยันแล้วบน Postgres จำลอง (pgvector, schema จาก `php artisan migrate` จริง): ล้าง/ทำให้ระบุตัว
ไม่ได้ครบทุกตาราง (verification เหลือ 0 ทุกแถว), guard abort เมื่อชื่อ DB มีคำว่า prod / ไม่มี sentinel /
ค่า sentinel ไม่ใช่ `cf-staging` และไม่แก้ข้อมูลใด ๆ เมื่อ abort (rollback ทั้ง transaction)

**ใช้ได้เฉพาะ DB ที่โคลนจาก production** (QA Minor): รายการ TRUNCATE รวมตาราง legacy/backup ที่มีแค่บน
production (เช่น bots_backup, checkout_sessions) — ถ้ารันบน DB ที่เกิดจาก `php artisan migrate` อย่างเดียว
สคริปต์จะ error `table does not exist` และ abort ทั้ง transaction (fail-safe โดยตั้งใจ: ไม่มีการล้างครึ่ง ๆ)

**ต้องวัดจริงตอน staging (Phase 3):** Reverb container ไม่มี cron keep-warm — WebSocket ที่ว่างอาจถูกตัด
เร็วกว่าที่ตั้งไว้ (`setInactivityTimeout` 10 นาที) ต้องวัดจริงว่า idle WebSocket รอดกี่นาที และ backend
container หลับระหว่างรอบ cron keep-warm หรือไม่ บันทึกผลก่อนตัดสินใจ cutover

---

## 4. Checklist สลับ DNS จริง (Phase 5 — ต้องได้รับอนุมัติเจ้านาย, ช่วง 04:30–05:30 น. เวลาไทย)

1. [ ] Build/deploy `bot-fb-frontend` production ให้เสร็จ **ก่อน** หยุด Railway
2. [ ] ตรวจคิว Railway: `/api/health/realtime` → `queue.depth === 0`
3. [ ] **เทียบชื่อ env กับ Railway ทีละตัวโดยไม่พิมพ์ค่า** (พิมพ์/บันทึกได้แค่ "ชื่อตัวแปร") —
      ดึงรายชื่อ env ฝั่ง Railway, จับคู่กับรายการ §1 ของ Worker แต่ละตัว ต้องครบทุกชื่อที่ระบบใช้จริง
      ตัวไหนขาดให้เพิ่มเป็น secret/var ก่อนสลับ ห้ามเอาค่าจาก Railway มาพิมพ์ลง log/แชท/โค้ด
4. [ ] หยุด Railway `backend` service (ตัด scheduler/worker เดิม)
5. [ ] อัปเดต env ของ `bot-fb-backend`/`bot-fb-reverb` เป็นโดเมน production ตามตาราง §1
      + `ENABLE_SCHEDULER=true`, `ENABLE_QUEUE_WORKERS=true` แล้ว **restart containers**
6. [ ] ลบ CNAME เดิม **2 ตัวเท่านั้น** (ค่าจริงตามไฟล์สำรอง DNS):
      `api.botjao.com` → `k4c57o94.up.railway.app` (proxied **true**) และ
      `www.botjao.com` → `8z84b99q.up.railway.app` (proxied **false**)
      ห้ามแตะ TXT `_railway-verify.api.botjao.com` และ record ของโปรเจกต์อื่น
      แล้วผูก Custom Domains: `api.botjao.com`→backend, `www.botjao.com`→frontend,
      `ws.botjao.com`→reverb
7. [ ] ตรวจ 5 จุด: `/api/health`, `/up`, `/api/health/realtime` (queue.ok=true),
      `www.botjao.com/health` `{"status":"ok"}`, WebSocket เชื่อมต่อผ่านหน้าแชท
8. [ ] เฝ้าดูรอบเช้า 08:00–10:00 (follow-up รอบ 08:15/09:00, Neon CU/connections)

### Rollback (< 3 นาที) — ค่าจริงอ้างจาก `/var/lib/openbot/OpenBot/Shared/dev-team/2026-12-09-botjao-dns-before-cloudflare.md`
1. `ENABLE_SCHEDULER=false` + `ENABLE_QUEUE_WORKERS=false` แล้ว **restart `BackendContainer`**
   จนยืนยันใน log ว่า scheduler/workers หยุดจริง (กันซ้อนกับ Railway)
2. ถอด Custom Domains ทั้งสาม แล้วคืน DNS **ตามค่าจริงก่อน cutover**:
   - `api.botjao.com` → CNAME `k4c57o94.up.railway.app` (proxied **true**)
   - `www.botjao.com` → CNAME `8z84b99q.up.railway.app` (proxied **false**)
   - `ws.botjao.com`: **ไม่เคยมี record นี้ในโซนเดิม** ต้องลบ Custom Domain ทิ้ง ไม่ใช่ "คืน"
   - **ห้ามแตะ** TXT `_railway-verify.api.botjao.com` และ record อื่นของโปรเจกต์อื่น
     (song/app/dashboard/hermes/mufaza/spec/stock + `_railway-verify.stock`)
3. เช็คว่า Railway `reverb` (`reverb-production-7ec8.up.railway.app`) **ยังรันอยู่ก่อน**
   (bundle ของหน้าเว็บ Railway ชี้ WS ตรงที่นี่) จากนั้นสตาร์ท Railway `backend`
   → ตรวจ `/api/health` + `/api/health/realtime` + `/health` กลับมา 200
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
