# bot-fb on Cloudflare — Runbook

โครงสร้าง Cloudflare stack ทั้งหมดของ `bot-fb` (ย้ายจาก Railway โดยเก็บ Neon Postgres เดิม)
ตามดีไซน์ `docs/superpowers/specs/2026-12-09-cloudflare-migration-design.md`:

| Worker | โดเมน | หน้าที่ | Container |
|---|---|---|---|
| `bot-fb-frontend` | `www.botjao.com` | Static Assets + SPA fallback + `/health` (Task 3, รวม branch มาแล้ว) | ไม่มี |
| `bot-fb-backend` | `api.botjao.com`, `ws.botjao.com` *(โหมด `live` — ดู §6; `staging` ใช้ `cf-api`, `cf-ws.botjao.com`)* | HTTP API → container:8080 + Reverb บน container:8081 (WS `GET /app/<key>` ผ่าน `REVERB_WS_HOSTS`) + Cron `* * * * *` keep-warm *(ยกเว้น `staging` ไม่มี cron)* | `basic` (1 GiB RAM) |
| `bot-fb-reverb` | *(เป้าย้อนกลับหลังสลับ — ถือ `ws.botjao.com` จนกว่าจะ cutover)* | แยกเดิม — สลับไป `standby` เมื่อ cutover มา `bot-fb-backend` และลบหลัง soak 24–48 ชม. ตามอนุมัติเจ้านาย | `lite` (256 MiB RAM) |

- ทุก env (secrets/vars) ที่ Worker เห็น จะถูกส่งต่อเป็น process env ของ container
  (`src/index.ts` forward ทุกค่าที่เป็น string) — แก้ env แล้วต้อง **restart container** (ด้านล่าง)
- Safety flags ของ backend เป็น **fail-closed**: ไม่ตั้ง/ตั้งผิด = `false` เสมอ

---

## 1. Secrets และ vars ที่ต้องตั้ง (ค่าลับผ่าน `cf workers secrets update` ทาง stdin เท่านั้น ห้ามใส่ในไฟล์)

### `bot-fb-backend` (และ `-staging`)
ส่งค่าผ่าน `stdin` แบบไม่มี `\r\n` ท้ายบรรทัด ด้วย `npx cf workers secrets update <NAME> --worker <worker> --type secret_text` (ห้ามส่งค่าลับผ่านอาร์กิวเมนต์ CLI):
- `APP_KEY` (`base64:...` เดิมจาก Railway)
- `APP_URL` (บน staging เก็บเป็น `secret_text`; บน production อยู่ใน `cloudflare.config.ts` แบบ `plain_text` ตาม mode)
- `DB_URL` (Neon: staging → `cf-staging` / prod → `production` หรือ Oregon)
- `MHHA_ACC_DATABASE_URL` (ใส่เฉพาะ production; staging ไม่ใส่ ตาม design)
- `OPENROUTER_API_KEY`, `JINA_API_KEY` (prod), `SENTRY_LARAVEL_DSN` (prod)
- `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT`, `R2_URL`
- `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`
- `FACEBOOK_APP_SECRET` (`config/services.php` Meta Graph API)
- `TELEGRAM_ALERT_WEBHOOK_SECRET` (`config/services.php` Telegram alert webhook)

### vars (ประกาศใน `cloudflare.config.ts` แยกตาม mode) — ค่าที่ไม่ใช่ความลับ
| var | staging | production (cutover) |
|---|---|---|
| `DB_CONNECTION` | `pgsql` (**บังคับ** — ค่าปริยายของ config คือ `sqlite` ถ้าไม่ตั้ง) | `pgsql` |
| `BROADCAST_CONNECTION` | `reverb` (**บังคับ** — ค่าปริยายคือ `null` จึงไม่มี realtime) | `reverb` |
| `QUEUE_CONNECTION` | `database` | `database` |
| `CACHE_STORE` | `file` (**ประกาศใน `cloudflare.config.ts` แล้ว** — ตัดรอบไป Neon ของ cache/rate-limit: container เดียว `max_instances: 1` ใช้ดิสก์ร่วมกันหมด (php-fpm + scheduler + queue workers) mutex ของ scheduler และควบคุม restart worker ยังล็อกที่ store `database` แยกต่างหากในโค้ดอยู่แล้ว ไม่ได้รับผล) | `file` (ค่าเดียวกัน) |
| `SESSION_DRIVER` | `cookie` (**ประกาศใน `wrangler.jsonc` แล้ว** — แอปเป็น API-only ใช้ Sanctum Bearer อยู่แล้ว ตัด query session ไป Neon ออก 100%) | `cookie` (ค่าเดียวกัน) |
| `REGISTRATION_OPEN` | `false` (**ปิดถาวรใน `cloudflare.config.ts` โหมด staging แล้ว ตั้งแต่รอบ 4 (2026-12-12) — ก่อนหน้านี้ไฟล์ยังเขียน `true` และ staging ถูกปิดชั่วคราวด้วย CLI `--var REGISTRATION_OPEN:false` ซึ่ง deploy ถัดไปจะอ่านค่าจากไฟล์กลับมา บัญชีทดสอบของ QA seed เข้าฐานตรงๆ แทน**) | `false` / ไม่ตั้ง (**ห้ามเปิด** — ปิดรับสมัครเป็นค่าเริ่มต้น) |
| `DB_PERSISTENT` | `false` (ค่าเริ่มต้นใน `cloudflare.config.ts` โหมด staging แล้ว — ทดลองรอบ 4 ใช้ connection PostgreSQL ซ้ำข้ามคำขอ HTTP (`PDO::ATTR_PERSISTENT`) โค้ดฉีดให้เฉพาะ HTTP/PHP-FPM CLI worker/scheduler ปิดเสมอ และ production vars / Railway **ห้ามใส่คีย์นี้** เวลาทดลอง DevOps ตั้ง `--var DB_PERSISTENT:true` แล้วต้องรีสตาร์ต container จนเห็น boot log `db_persistent=true`) | **ห้ามตั้ง** (คง connection ต่อคำขอตามเดิม) |
| `FILESYSTEM_DISK` | `local` (**ชั่วคราว** — ไม่มีกุญแจ R2 ของ staging ตอนนี้ ตั้งใน `cloudflare.config.ts` โหมด staging ไฟล์อยู่บนดิสก์ container และ**หายเมื่อ container รีสตาร์ต** ยอมรับได้เฉพาะ staging) | `r2` (**บังคับ** — boot guard ปฏิเสธค่าอื่นเมื่อ APP_ENV=production) |
| `CACHE_PREFIX` | `botfb_cf_staging_` | `botfb_cf_` (กันชน key กับ Railway ช่วง parallel) |
| `APP_ENV` | `staging` | `production` |
| `APP_DEBUG` | `true` | `false` |
| `CLOUDFLARE_CONTAINER` | `true` | `true` |
| `CORS_ALLOWED_ORIGINS` | `https://cf-app.botjao.com` | `https://www.botjao.com` |
| `CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL` | ไม่ตั้ง | `https://www.botjao.com` (ใน `standby` ใช้ `https://pre-app.botjao.com` — ต้องเป็น https origin ไม่งั้น `FollowUpCapabilities` ติด `admin_url_missing` และ `customer-follow-up-scan` หยุดเงียบ) |
| `SANCTUM_STATEFUL_DOMAINS` | `cf-app.botjao.com` | `www.botjao.com` |
| `REVERB_HOST` | `127.0.0.1` *(ทุกโหมด — loopback ภายใน container)* | `127.0.0.1` *(ทุกโหมด — loopback ภายใน container)* |
| `REVERB_PORT` | `8081` | `8081` |
| `REVERB_SCHEME` | `http` | `http` |
| `REVERB_WS_HOSTS` | `cf-ws.botjao.com` | `ws.botjao.com` *(โหมด `standby`: `pre-ws.botjao.com`)* |
| `REVERB_ALLOWED_ORIGINS` | `cf-app.botjao.com` | `www.botjao.com` |
| `REVERB_SCALING_ENABLED` | `false` (**ปิด** — ไม่มี Redis บน Cloudflare กัน reverb พยายามต่อ Redis pub/sub) | `false` |
| `ENABLE_SCHEDULER` | **`false` รอบแรก** (เปิดหลัง sanitize เสร็จ — ด้านล่าง) | `false` จนถึง Phase 5 cutover → `true` |
| `ENABLE_QUEUE_WORKERS` | **`false` รอบแรก** (เปิดหลัง sanitize เสร็จ — ด้านล่าง) | `false` จนถึง Phase 5 cutover → `true` |
| `RUN_MIGRATIONS_ON_BOOT` | `false` | `false` (migrate รันเองด้วย `wrangler` exec ตอน deploy schema) |

**การ deploy ด้วย `cloudflare.config.ts` (`cf 1.1.0`):** `cloudflare.config.ts` ไม่รองรับ `keep_vars` (`cf deploy` ส่ง `keepVars: false` เสมอ แต่คง `secret_text` ไว้ทั้งหมด) จึงประกาศ `plain_text` vars ทุกตัวไว้ใน `cloudflare.config.ts` ครบตาม mode แล้ว ส่วน `CACHE_STORE` / `SESSION_DRIVER` / `REGISTRATION_OPEN` เป็นค่าฝั่ง Cloudflare เท่านั้น **ห้ามเอาไปแตะค่าเดียวกันบน Railway** (ระบบจริงใช้ Redis และคนละสถาปัตยกรรม)

**Staging รอบแรกต้องขึ้นด้วย `ENABLE_SCHEDULER=false` + `ENABLE_QUEUE_WORKERS=false`** จนกว่าจะล้างข้อมูล
ตาม §3 เสร็จแล้ว จึงค่อยตั้ง `true` และ restart container ถ้า `DB_URL` ชี้ผิดไป production จะชนระบบจริงทันที
ชั้นกันที่สอง (entrypoint, fail-closed): `APP_ENV` **ทุกค่าที่ไม่ใช่ `production`** (ไม่สนตัวพิมพ์ รวมค่าว่าง/ไม่ได้ตั้ง/พิมพ์ผิด
เช่น `stagging`) ที่ขอเปิดงานพื้นหลัง entrypoint จะเช็คว่า DB ที่เชื่อมอยู่มี sentinel ตาราง `cloudflare_staging_guard`
ค่า `cf-staging` หรือไม่ — ไม่มี = บังคับปิด scheduler/workers ทันที (เจอใน log เป็น `GUARD: ... forcing ... off`)
ส่วน `APP_ENV=production` ไม่ต้องมี sentinel ทำงานตาม flag เดิม **ห้ามสร้าง sentinel นี้บน production DB เด็ดขาด**

### `bot-fb-reverb` (และ `-staging`)
ส่งผ่าน `npx cf workers secrets update <NAME> --worker <worker> --type secret_text` (ทาง `stdin` ไม่มี `\r\n`):
`APP_KEY`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`
vars: `REVERB_HOST` (= โดเมนตัวเอง), `REVERB_ALLOWED_ORIGINS` (= โดเมน frontend, hostname ล้วน),
`REVERB_SCALING_ENABLED=false` (**ปิด** — ไม่มี Redis บน Cloudflare กัน reverb พยายามต่อ Redis pub/sub),
`CACHE_STORE=array` (**บังคับ B3** — container ของ reverb ไม่มีไฟล์ฐานข้อมูล ค่าปริยาย `database`
ทำ Reverb crash ตอนบูต `Database file at path [.../database.sqlite] does not exist`; ใช้ cache ในหน่วยความจำ
ได้เพราะ Worker นี้รัน container เดียว `max_instances: 1` — ประกาศไว้แล้วใน `cloudflare.config.ts` ทั้ง production และ staging)
หมายเหตุ `REVERB_SERVER`: ค่า default (`reverb`) ไม่ต้องตั้ง — ส่วน `REVERB_SERVER_HOST/PORT` ควบคุมพอร์ตภายใน container ซึ่ง Dockerfile จัดให้แล้ว

---

## 2. คำสั่ง deploy และ Modes (`cf` CLI)

ทุก Worker ใช้ `cloudflare.config.ts` สลับตั้งค่าตาม `-m <mode>` (หากไม่ระบุ mode จะเลือก `standby` แบบ fail-closed):

| Worker | Modes ที่รองรับ | หน้าที่ |
|---|---|---|
| `cloudflare/backend` | `standby` *(default)*, `cutover-app`, `cutover-active`, `live`, `staging`, `staging-rehearsal` | `standby`: `pre-api`, worker OFF · `cutover-app`: URLs จริง, worker OFF · `cutover-active`: URLs จริง, worker ON · `live`: เพิ่ม `api.botjao.com` + `ws.botjao.com` · `staging` / `staging-rehearsal` *(ทุกโหมด production ใช้ Reverb loopback — ดู §6)* |
| `cloudflare/frontend` | `standby` *(default)*, `live`, `staging` | `standby`: `pre-app` · `live`: เพิ่ม `www.botjao.com` · `staging`: `cf-app` |
| `cloudflare/reverb` | `standby` *(default)*, `cutover`, `live`, `staging`, `staging-rehearsal` | `standby`: `pre-ws` · `cutover`: URLs จริง, คง `pre-ws` · `live`: เพิ่ม `ws.botjao.com` · `staging` / `staging-rehearsal` |

```sh
# Backend — staging / standby / cutover / triggers
cd cloudflare/backend
npm ci
npx cf deploy -m staging               # สร้าง image จาก repo root + push ขึ้น staging
# ⚠️ คำเตือน (ดู §6): หลังรวม Reverb เข้า backend ห้ามใช้ -m standby หรือ npm run deploy นอกลำดับ cutover
# หลัง cutover เสร็จแล้วให้ deploy backend ได้เฉพาะ -m live เท่านั้น
npx cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate

# Reverb
cd ../reverb
npm ci
npx cf deploy -m staging
npx cf deploy -m cutover --containers-rollout immediate --durable-objects-code-update-mode immediate
npx cf workers triggers deploy -m live # ผูก custom domain ws.botjao.com (S4)

# Frontend (ต้อง build ../../frontend/dist และ npm run sync:headers ก่อน cf deploy)
cd ../frontend
npm ci && npm run sync:headers
npx cf deploy -m staging
npx cf deploy -m standby
npx cf workers triggers deploy -m live # ผูก custom domain www.botjao.com (S4)
```

หมายเหตุ build: Dockerfile build จาก **root ของ repo** (`buildContext: "../.."`) —
`cloudflare/*/Dockerfile.dockerignore` กัน `.env` / `.git` / `frontend/` / `backend/vendor`
หลุดเข้า image แล้ว ห้ามลบไฟล์นั้น และ `cloudflare/frontend/wrangler.config.ts` ระบุ `assetsDirectory: "../../frontend/dist"` สำหรับ Wrangler bundler ของ `cf`

### Rollout/restart หลังเปลี่ยน env หรือ secret
เปลี่ยน env/secret แล้วต้องให้ container โหลดค่าใหม่ (supervisord + `config:cache`):
```sh
# ⚠️ สำหรับ bot-fb-backend หลัง cutover ให้ใช้ -m live เท่านั้น (ดู §6)
npx cf deploy -m <mode> --containers-rollout immediate --durable-objects-code-update-mode immediate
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

---

## 6. รวม Reverb เข้า `bot-fb-backend` (Production Cutover และ Rollback คู่)

### สถาปัตยกรรมและสถานะโหมด
- `supervisord` ใน container `bot-fb-backend` รัน `php artisan reverb:start --host=0.0.0.0 --port=8081 --no-interaction` (`user=www-data`, `HOME="/tmp"`, `stopwaitsecs=15`)
- **ทุกโหมด production (`standby`, `cutover-app`, `cutover-active`, `live`)** ตั้ง `REVERB_HOST="127.0.0.1"`, `REVERB_PORT="8081"`, `REVERB_SCHEME="http"` และตั้ง `REVERB_WS_HOSTS` (`pre-ws.botjao.com` ใน `standby`, `ws.botjao.com` ใน `cutover-app`/`cutover-active`/`live`); โหมด `live` ผูก `ws.botjao.com` เข้า `bot-fb-backend`
  - **⚠️ คำเตือนสำคัญ:** **ห้ามรัน `npm run deploy` (`cf deploy -m standby`) หรือ deploy `bot-fb-backend` โหมดใดนอกลำดับ cutover** เพราะจะสลับ backend ไปยิง loopback (`127.0.0.1:8081`) ขณะที่เบราว์เซอร์ยังเชื่อมต่อ `bot-fb-reverb` ทำให้ realtime เงียบทันที และ **หลัง cutover เสร็จแล้วให้ deploy backend ได้เฉพาะ `-m live` เท่านั้น**
- **โหมด `staging` / `staging-rehearsal`:** ใช้ loopback `http://127.0.0.1:8081` (`REVERB_WS_HOSTS="cf-ws.botjao.com"`, โดเมน `cf-ws.botjao.com`)
  - โดเมน WS: อนุญาตเฉพาะ `GET /app/<key>` + `Upgrade: websocket` → `getTcpPort(8081)` (ห้าม `%`, `.`, `..`, nested slash)
  - `/apps/*` และ path อื่นบนโดเมน WS → `404`, `GET /app/<key>` ไม่มี `Upgrade: websocket` → `426` (ปฏิเสธที่ Worker edge ก่อนปลุก DO และเช็กซ้ำใน DO)
  - โดเมน API → พอร์ต `8080` เท่านั้น (ต้องไม่หลุด `/app/<key>`)
- โหมด `staging` **ไม่มี cron trigger** (`triggers === undefined`) และต้องลบทรัพยากร staging (`bot-fb-backend-staging`, `bot-fb-frontend-staging`, `cf-api`/`cf-ws`/`cf-app`) หลัง QA PASS

### ตารางค่าโหมด Production (`cloudflare/backend/cloudflare.config.ts`)
*(55 `plain_text` vars ในโหมด production)*

| โหมด | `domains` | `REVERB_HOST` | `REVERB_PORT` | `REVERB_SCHEME` | `REVERB_WS_HOSTS` |
|---|---|---|---|---|---|
| `standby` | `["pre-api.botjao.com"]` | `"127.0.0.1"` | `"8081"` | `"http"` | `"pre-ws.botjao.com"` |
| `cutover-app` | `["pre-api.botjao.com"]` | `"127.0.0.1"` | `"8081"` | `"http"` | `"ws.botjao.com"` |
| `cutover-active` | `["pre-api.botjao.com"]` | `"127.0.0.1"` | `"8081"` | `"http"` | `"ws.botjao.com"` |
| `live` | `["pre-api.botjao.com", "api.botjao.com", "ws.botjao.com"]` | `"127.0.0.1"` | `"8081"` | `"http"` | `"ws.botjao.com"` |

### ผลซ้อมย้ายโดเมนข้าม Worker (S1 Rehearsal, `2026-12-19`)
ซ้อมจริงบน Worker ทดสอบ 2 ตัว (`cf-domain-rehearsal-a` / `-b`) และโดเมนทิ้ง `cf-domain-rehearsal.botjao.com` (ยิง HTTP ตรวจทุก 1 วินาที แล้วลบทุกอย่างทิ้ง):
- **`cf workers triggers deploy -m standby` (`domains: []`) ไม่ได้ปลด custom domain ออกทันที** — Worker เดิมยังตอบ `200` ตลอดช่วง `6.9s` (ขาไป) และ `3.8s` (ขากลับ)
- **`cf deploy -m live` / `cf workers triggers deploy -m live` ย้าย custom domain ข้าม Worker แบบ atomic ด้วยช่องว่าง HTTP = `0` วินาที** (ไม่มี request ล้มที่ความละเอียด 1 วินาที: ขาไป `A→B` สลับ `09:33:22.968Z A|200 → 09:33:24.065Z B|200`, ขากลับ `B→A` สลับ `09:33:42.164Z B|200 → 09:33:43.231Z A|200`)
- *หมายเหตุ:* ตอน cutover จริง active WebSocket บน `bot-fb-reverb` จะถูกตัดตอน edge ย้ายแล้ว `pusher-js` ต้อง reconnect เอง รวมถึงอาจมีเวลารอ container rollout หาก image เปลี่ยน จึงยังต้องจับเวลา WS ล่มจริงตอนสลับ

### ลำดับ Cutover (ต้องได้รับอนุมัติเจ้านายแยก และแนะนำช่วงทราฟฟิกต่ำ)
1. บันทึกเป้าย้อนกลับปัจจุบันไว้ในเอกสารภายใน (Worker version ID + container app ID/version/image digest ของ `bot-fb-backend` และ `bot-fb-reverb`) — ห้ามลงค่านี้ใน repo สาธารณะ
2. Merge PR config cutover นี้และรอ CI `main` เขียว *(ห้าม deploy backend โหมดใดก่อนอนุมัติ cutover)*
3. **เตรียม `bot-fb-reverb` เป็น `standby`:** `cd cloudflare/reverb && npx cf workers triggers deploy -m standby` *(คง `pre-ws.botjao.com` และ secret เดิมไว้เป็นเป้าย้อนกลับ; ขั้นนี้กันโดเมนหลุดกลับหากมีการ redeploy reverb ภายหลัง แต่โดเมนจริงยังไม่ย้ายจนขั้นที่ 4)* — **เริ่มจับเวลา WS ล่ม (R4)**
4. **Deploy `bot-fb-backend` โหมด `live` ครั้งเดียวเท่านั้น (O3):** `cd cloudflare/backend && npx cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate` *(ย้าย `ws.botjao.com` มา `bot-fb-backend` แบบ atomic)*
5. **ตรวจหลังสลับ (ห้ามดูแค่ `/api/health/realtime` เพราะ probe วิ่ง loopback มองไม่เห็นกรณีโดเมนชี้ผิดที่):**
   - **ขั้นแรกหลัง cutover (R4):** smoke ด้วยเบราว์เซอร์จริงของเจ้านาย 1 บัญชี — ยืนยัน `wss://ws.botjao.com/app/<key>` = `101`, `pusher-js` ต่อใหม่เองโดยไม่ต้องรีเฟรช, และกระตุ้นข้อความสด (เช่น สลับปุ่ม handover เปิด/ปิด ในบทสนทนาทดสอบเพื่อยิง `ConversationUpdated` หรือส่งข้อความในแชททดสอบเพื่อยิง `MessageSent`) แล้วดูอัปเดตสดบนหน้าแอดมิน **(S4)**
   - `GET https://api.botjao.com/api/health` = `200`, รอ `60–90` วินาทีหลัง deploy ก่อนตัดสิน `GET https://api.botjao.com/api/health/realtime` = `200` (`broadcasting.live: true`, `checked_at` ขยับ 2 รอบนาที) **(R1, R3)**
   - **เช็ก WebSocket จากภายนอก:** `wss://ws.botjao.com/app/<key>` = **`101 Switching Protocols`** + `pusher:connection_established` **(R3)**
   - **เช็กการบล็อก path ทั้ง 2 โดเมน:**
     - `GET https://ws.botjao.com/apps/1/channels` = `404`
     - `POST https://ws.botjao.com/apps/1/events` = `404`
     - `GET https://ws.botjao.com/app/<key>` (ไม่มี `Upgrade: websocket`) = `426`
     - `GET https://api.botjao.com/app/<key>` = **`404`** *(ยืนยันโดเมน API ไม่หลุด route ไปพอร์ต 8081)* **(S4)**
   - Cloudflare container metrics: RAM peak `< 85%` (`870 MiB`) ของ 1 GiB และ `bot-fb-reverb` มี `0` request
6. Soak 24–48 ชม. ก่อนขอลบ `bot-fb-reverb` แยก

### ข้อกำกับจาก QA (R1–R6)
- **R1 (เวลาตัดสิน realtime):** หลัง deploy/restart ต้องรอ `60–90` วินาทีให้ scheduler tick แรก (`health:check-realtime`) ทำงานก่อนตัดสินผล `/api/health/realtime` (ก่อน tick แรก API จะคืน `degraded` / `live: null` ตามปกติ)
- **R2 (ตั้งค่าก่อนผูกโดเมน + ยืนยัน container ใหม่):** ตั้ง secrets/vars ให้ครบก่อนผูกโดเมนใหม่เสมอ (พบจริงบน staging ว่า scanner ภายนอกยิงเข้าโดเมนใหม่ภายใน ~1 วินาทีหลังสร้างและปลุก container ก่อนใส่ secret) ใช้ `--containers-rollout immediate` แล้วตรวจด้วยคำสั่งจริง **(S3)**:
  - `npx cf containers applications get <BACKEND_APP_ID>` → ต้องเห็น `version` เพิ่มขึ้น
  - `npx cf containers applications instances list --application-id <BACKEND_APP_ID>` → ต้องเห็น `started_at` **ใหม่กว่าเวลาที่สั่ง deploy** และ `status.state` = `"running"` (พร้อม boot log `boot: app_env=production ...`)
  - หาก image digest เดิมแล้ว `cf deploy` ขึ้น `no changes` ให้บังคับ rollout ด้วย:
    `npx cf containers applications rollouts create <BACKEND_APP_ID> --description "restart for env" --strategy rolling --kind full_auto --step-percentage 100 --target-configuration-image "<IMAGE_DIGEST>" --target-configuration-instance-type basic`
- **R3 (พิสูจน์ env + WS ภายนอก):** ต้องเห็น `broadcasting.live: true` หลัง tick แรก (`checked_at` ขยับ 2 รอบนาที) ควบคู่กับ `wss://ws.botjao.com/app/<key>` ได้ `101 Switching Protocols` จากภายนอก
- **R4 (เกณฑ์ rollback ทันที + ผู้ตัดสิน + วัด downtime):** **ผู้ตัดสิน = Dev - DevOps สั่ง rollback คู่ทันทีโดยไม่ต้องรอถาม แล้วแจ้ง PM - Dev** เมื่อเข้าเกณฑ์ใดเกณฑ์หนึ่ง **(S2)**:
  1. `wss://ws.botjao.com/app/<key>` (`101`) ล้ม **≥ 3 ครั้งติดภายใน 2 นาที**
  2. WS ดับสะสมเกิน **30 วินาที** *(จากผลซ้อม S1 ช่องว่าง HTTP edge = 0s; ตั้งเพดาน 30s รองรับ reconnect/container rollout)*
  3. `broadcasting.live: false` เกิน **2 นาที** หลัง tick แรกของ scheduler (R1)
  4. RAM peak **≥ 85% (`870 MiB`)** ของ 1 GiB
  5. ข้อความสดไม่ถึงเบราว์เซอร์ภายใน **1 นาที** หลังกระตุ้น event ทดสอบ
  - ระหว่างสลับให้จับเวลาช่วง WS ล่มและยืนยัน `pusher-js` reconnect เองไม่ต้องรีเฟรช ขั้นแรกหลัง cutover คือ smoke ด้วยเบราว์เซอร์จริงของเจ้านาย 1 บัญชี
- **R5 (Teardown checklist หลังทดสอบ staging/rehearsal):** ลบเฉพาะทรัพยากรที่งานนั้นสร้าง — (1) custom domains (`cf-api`/`cf-ws`/`cf-app`) และตรวจ DNS ไม่มี `cf-*` ค้าง (2) Workers (`bot-fb-backend-staging`, `bot-fb-frontend-staging`) พร้อม secrets ของ staging (3) container app staging (4) ตรวจทั้ง 3 โดเมนไม่ route แล้ว (5) ตรวจ production 3 ตัว (`bot-fb-backend`, `bot-fb-frontend`, `bot-fb-reverb`) วันแก้ไขและ deployment ไม่เปลี่ยน (6) ให้ Backend คืนค่า/ล้าง DB staging แยก
- **R6 (รูปแบบ `REVERB_APP_KEY`):** ค่า `REVERB_APP_KEY` ต้องมีเฉพาะตัวอักษร `[A-Za-z0-9._-]` (แนะนำสุ่ม `[A-Za-z0-9]` ล้วน) ห้ามใช้ base64 ที่มี `+` หรือ `/` เพราะ regex ตรวจ path `/app/<key>` จะปฏิเสธเป็น `404`

### Rollback คู่ (< 3 นาที — 4 ขั้น; เวลา container rollout จริงยังไม่ได้วัด จะวัดตอนสลับ)
ดูค่า `<PREV_BACKEND_WORKER_VERSION_ID>`, `<BACKEND_APP_ID>`, `<PREV_BACKEND_IMAGE_DIGEST>` จากบันทึกเป้าย้อนกลับภายในก่อน cutover *(หมายเหตุ: `cf containers applications versions list` คืนเฉพาะ version ปัจจุบัน 1 รายการ จึงต้องจด `<PREV_BACKEND_IMAGE_DIGEST>` ไว้ก่อน cutover เสมอ; `scheduling_policy` ของทั้ง `bot-fb-backend` และ `bot-fb-reverb` เป็น `"default"` จึงใช้ `versions list` และ `rollouts create` ได้จริง)*:
- **เหตุผลลำดับขั้นที่ 1 → 2:** การถอย Worker version ด้วย `deployments create` **ไม่ได้ปลดโดเมน `ws.botjao.com`** หากถอย `bot-fb-backend` ก่อนขณะที่ `ws.botjao.com` ยังชี้มา backend รุ่นเก่า (ที่ไม่มี `REVERB_WS_HOSTS`) เบราว์เซอร์จะถูก route ไปพอร์ต `8080` แทน `8081` ดังนั้นจึง **คืน `ws.botjao.com` ให้ `bot-fb-reverb` เป็นขั้นที่ 1 ก่อน** (ผลซ้อม S1 ยืนยันย้ายโดเมนแบบ atomic ช่องว่าง HTTP = `0` วินาที) ช่วงระหว่างขั้นที่ 1 ถึงจบขั้นที่ 3 จะมีช่วงเงียบชั่วคราวที่ broadcast ฝั่ง backend ยังวิ่งเข้า loopback จนกว่าขั้นที่ 2–3 เสร็จ
1. **คืน `ws.botjao.com` ให้ `bot-fb-reverb` ก่อน (atomic):**
   ```sh
   cd cloudflare/reverb
   npx cf workers triggers deploy -m live
   ```
2. **ถอย Worker `bot-fb-backend` กลับรุ่นก่อน** (ซึ่งชี้ `REVERB_HOST=ws.botjao.com:443/https` — *อาจถูกบล็อกหาก secret เปลี่ยนระหว่างรุ่น ให้เพิ่ม `--bypass-deployment-checks`*):
   ```sh
   cd ../backend
   npx cf workers deployments create \
     --worker bot-fb-backend \
     --strategy percentage \
     --versions '[{"version_id":"<PREV_BACKEND_WORKER_VERSION_ID>","percentage":100}]' \
     --durable-objects-code-update-mode immediate
   ```
3. **ถอย Container `bot-fb-backend` กลับ image รุ่นก่อน** (ใช้ `<PREV_BACKEND_IMAGE_DIGEST>` ที่จดไว้ก่อน cutover):
   ```sh
   npx cf containers applications rollouts create <BACKEND_APP_ID> \
     --description "rollback backend container" \
     --strategy rolling --kind full_auto --step-percentage 100 \
     --target-configuration-image "<PREV_BACKEND_IMAGE_DIGEST>" \
     --target-configuration-instance-type basic
   ```
4. **ตรวจหลัง rollback:** `GET https://api.botjao.com/api/health/realtime` (`live: true`), `wss://ws.botjao.com/app/<key>` = `101`, `GET https://api.botjao.com/app/<key>` = `404`, และข้อความสดในหน้าแอดมิน (ยืนยัน `started_at` ของ container ใหม่กว่าเวลา rollback และ `version` ขยับ)
- **⚠️ หลัง rollback ห้าม deploy `bot-fb-backend` จาก `main` ซ้ำจนกว่าจะแก้ต้นเหตุ** (เพราะ `main` ยังตั้งค่าโหมด loopback ใหม่)
