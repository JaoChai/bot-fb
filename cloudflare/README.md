# bot-fb on Cloudflare — Runbook

โครงสร้าง Cloudflare stack ปัจจุบันของ `bot-fb` (รวม Laravel Reverb เข้าใน container ของ `bot-fb-backend` แล้ว):

| Worker | โดเมน (`live`) | หน้าที่ | Container |
|---|---|---|---|
| `bot-fb-frontend` | `www.botjao.com` | Static Assets + SPA fallback + `/health` | ไม่มี |
| `bot-fb-backend` | `api.botjao.com`, `ws.botjao.com` | HTTP API (`:8080`) + Reverb WS (`0.0.0.0:8081` Worker ส่งต่อผ่าน `REVERB_WS_HOSTS`; แอปใน container ส่งข้อความเข้า `127.0.0.1:8081`) + Cron `* * * * *` keep-warm (`staging` ไม่มี cron) | `basic` (1 GiB RAM, region `["ENAM"]` — เส้นทางถึงฐานข้อมูล (AWS Oregon) เสถียรกว่า · **ห้าม APAC** เพราะ OpenRouter ตอบ 403) |

- ทุก env (secrets/vars) ที่ Worker เห็น จะถูกส่งต่อเป็น process env ของ container (`src/index.ts` forward ทุกค่าที่เป็น string) — แก้ env/secret แล้วต้อง rollout/restart container
- Safety flags ของ backend เป็น **fail-closed**: ไม่ตั้ง/ตั้งผิด = `false` เสมอ
- `bot-fb-backend` โหมด `live` ปิด `workersDev` และ `previewUrls` แล้ว (ยืนยันจาก logs ว่าไม่มีทราฟฟิกผ่าน `workers.dev`) ส่วน `bot-fb-frontend` คง `workersDev` และ `previewUrls` ไว้จนกว่าจะมีหลักฐานยืนยัน

---

## 1. Secrets และ vars ที่ต้องตั้ง (ค่าลับผ่าน `cf workers secrets update` ทาง stdin เท่านั้น ห้ามใส่ในไฟล์)

ส่งค่าผ่าน `stdin` แบบไม่มี `\r\n` ท้ายบรรทัด ด้วย `npx cf workers secrets update <NAME> -m <mode> --worker <worker> --type secret_text` (ห้ามส่งค่าลับผ่านอาร์กิวเมนต์ CLI):
- `APP_KEY`
- `APP_URL` (staging เก็บเป็น `secret_text`; `live` ประกาศเป็น `plain_text` ใน `cloudflare.config.ts`)
- `DB_URL`
- `MHHA_ACC_DATABASE_URL` (`live` เท่านั้น; staging ไม่ใส่)
- `OPENROUTER_API_KEY`, `JINA_API_KEY` (`live`), `SENTRY_LARAVEL_DSN` (`live`)
- `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT`, `R2_URL`
- `REVERB_APP_ID`, `REVERB_APP_KEY` (ใช้เฉพาะ `[A-Za-z0-9._-]`), `REVERB_APP_SECRET`
- `FACEBOOK_APP_SECRET`, `TELEGRAM_ALERT_WEBHOOK_SECRET`

### vars (ประกาศใน `cloudflare.config.ts` แยกตาม mode) — ค่าที่ไม่ใช่ความลับ
`cloudflare.config.ts` (`cf 1.1.0`) ส่ง `keepVars: false` เสมอแต่คง `secret_text` ไว้ จึงต้องประกาศ `plain_text` vars ครบทุกตัวในไฟล์นี้:
- **`live`:** `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://api.botjao.com`, `CORS_ALLOWED_ORIGINS=https://www.botjao.com`, `CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL=https://www.botjao.com` (ห้ามลบ — จำเป็นต่อ follow-up gate), `SANCTUM_STATEFUL_DOMAINS=www.botjao.com`, `DB_CONNECTION=pgsql`, `DB_PERSISTENT=false`, `FILESYSTEM_DISK=r2`, `CACHE_STORE=file`, `SESSION_DRIVER=cookie`, `QUEUE_CONNECTION=database`, `REGISTRATION_OPEN=false`, `RUN_MIGRATIONS_ON_BOOT=false`, `ENABLE_SCHEDULER=true`, `ENABLE_QUEUE_WORKERS=true`, `BROADCAST_CONNECTION=reverb`, `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8081`, `REVERB_SCHEME=http`, `REVERB_WS_HOSTS=ws.botjao.com`, `REVERB_ALLOWED_ORIGINS=www.botjao.com`, `REVERB_SCALING_ENABLED=false`, `SUPPORT_ROUTER_KB_SHADOW=true` (คงไว้จนกว่าจะมีผลเทียบคะแนนก่อน/หลัง), `SUPPORT_ROUTER_THRESHOLD=0.9`
- **`staging` / `staging-rehearsal`:** `APP_ENV=staging`, `APP_DEBUG=true`, `CACHE_PREFIX=botfb_cf_staging_`, `CORS_ALLOWED_ORIGINS=https://cf-app.botjao.com`, `REGISTRATION_OPEN=false`, `REVERB_WS_HOSTS=cf-ws.botjao.com`, `REVERB_ALLOWED_ORIGINS=cf-app.botjao.com`, `SANCTUM_STATEFUL_DOMAINS=cf-app.botjao.com`

---

## 2. คำสั่ง deploy และ Modes (`cf` CLI)

ต้องระบุ `-m <mode>` ทุกครั้ง — **ไม่มีโหมดเริ่มต้น** และ `npm run deploy` เปล่าๆ จะหยุดพร้อม error ทันทีเพื่อกัน deploy ผิดโหมด:

| Worker | Modes ที่รองรับ | โดเมน |
|---|---|---|
| `cloudflare/backend` | `live`, `staging`, `staging-rehearsal` | `live`: `api.botjao.com`, `ws.botjao.com` · `staging`: `cf-api.botjao.com`, `cf-ws.botjao.com` · `staging-rehearsal`: เพิ่ม `rehearsal-cutover.botjao.com` |
| `cloudflare/frontend` | `live`, `staging` | `live`: `www.botjao.com` · `staging`: `cf-app.botjao.com` |

```sh
# Backend
cd cloudflare/backend
npm ci
npm run deploy:staging
npm run deploy:live        # cf deploy -m live --containers-rollout immediate --durable-objects-code-update-mode immediate

# Frontend (ต้อง build ../../frontend/dist และ npm run sync:headers ก่อน)
cd ../frontend
npm ci
npm run deploy:staging
npm run deploy:live        # npm run sync:headers && cf deploy -m live
```

หมายเหตุ:
- Dockerfile ของ backend build จาก **root ของ repo** (`buildContext: "../.."`) — ห้ามลบ `cloudflare/backend/Dockerfile.dockerignore` (กัน `.env` / `.git` หลุดเข้า image)
- `cloudflare/frontend/wrangler.config.ts` ระบุ `assetsDirectory: "../../frontend/dist"` สำหรับ Wrangler bundler ของ `cf`
- การเอาโดเมนออกจาก `cloudflare.config.ts` **ไม่ได้ปลด Custom Domain เดิมที่ผูกอยู่บน Cloudflare ออกเสมอไป** — หลัง deploy `live` ให้ตรวจรายการ custom domains ของ Worker และแจ้งขออนุมัติเจ้านายแยกหากต้องการถอดโดเมนเก่าที่ไม่ใช้แล้ว

---

## 3. ตรวจหลัง deploy และ Rollback

### ตรวจสุขภาพระบบ (`live`)
1. รอ `60–90` วินาทีให้ scheduler tick แรก (`health:check-realtime`) ทำงานก่อนตัดสิน `/api/health/realtime`
2. ตรวจ `GET https://api.botjao.com/api/health` = `200` และ `GET https://api.botjao.com/api/health/realtime` = `200` (`broadcasting.live: true`)
3. ตรวจ `GET https://www.botjao.com/health` = `200` (`{"status":"ok"}`)
4. ตรวจ WebSocket ภายนอก: `wss://ws.botjao.com/app/<key>` = `101`, `GET https://ws.botjao.com/apps/1/channels` = `404`, `GET https://ws.botjao.com/app/<key>` (ไม่มี Upgrade) = `426`, `GET https://api.botjao.com/app/<key>` = `404`
5. ตรวจว่า container instance ใหม่มี `started_at` ใหม่กว่าเวลา deploy และ `status.state` = `"running"`

### Rollback (ใช้เฉพาะรุ่น Worker/Container ก่อนหน้า ไม่ใช้โหมดหรือ Worker ที่ลบไปแล้ว)
ทุกบล็อกคำสั่งด้านล่างเริ่มจาก **root ของ repo** และระบุ `-m live` ครบทุกคำสั่ง `npx cf` (เพราะ `cloudflare.config.ts` บังคับระบุ mode)

ก่อน deploy ให้บันทึก `<PREV_WORKER_VERSION_ID>`, `<PREV_FRONTEND_VERSION_ID>`, `<BACKEND_APP_ID>` และ `<PREV_IMAGE_DIGEST>` ไว้ในเอกสารภายใน (ห้ามลงใน repo สาธารณะ) ด้วยคำสั่งแบบอ่านอย่างเดียวด้านล่าง:

```sh
# เริ่มจาก root ของ repo
cd cloudflare/backend
# <PREV_WORKER_VERSION_ID> (รายการแรกคือ deployment ปัจจุบัน)
npx cf workers deployments list -m live --worker bot-fb-backend
# <PREV_FRONTEND_VERSION_ID> (รายการแรกคือ deployment ปัจจุบัน)
npx cf workers deployments list -m live --worker bot-fb-frontend
# <BACKEND_APP_ID>
npx cf containers applications list -m live --name bot-fb-backend-backendcontainer
# <PREV_IMAGE_DIGEST> (ต้องบันทึกก่อน deploy)
npx cf containers applications versions list -m live --application-id <BACKEND_APP_ID>
```

*(แต่ละขั้นด้านล่างเริ่มจาก **root ของ repo**)*

1. **ถอย Worker `bot-fb-backend`:**
   ```sh
   # เริ่มจาก root ของ repo
   cd cloudflare/backend
   npx cf workers deployments create -m live \
     --worker bot-fb-backend \
     --strategy percentage \
     --versions '[{"version_id":"<PREV_WORKER_VERSION_ID>","percentage":100}]' \
     --durable-objects-code-update-mode immediate
   ```
   *(หากติด deployment check เพราะ env/secret เปลี่ยนระหว่างรุ่น ให้เพิ่ม `--bypass-deployment-checks`)*
2. **ถอย Container `bot-fb-backend`:**
   ```sh
   # เริ่มจาก root ของ repo
   cd cloudflare/backend
   npx cf containers applications rollouts create <BACKEND_APP_ID> -m live \
     --description "rollback backend container" \
     --strategy rolling --kind full_auto --step-percentage 100 \
     --target-configuration-image "<PREV_IMAGE_DIGEST>" \
     --target-configuration-instance-type basic
   ```
3. **ถอย Worker `bot-fb-frontend`** (หากกระทบหน้าเว็บ):
   ```sh
   # เริ่มจาก root ของ repo
   cd cloudflare/frontend
   npx cf workers deployments create -m live \
     --worker bot-fb-frontend \
     --strategy percentage \
     --versions '[{"version_id":"<PREV_FRONTEND_VERSION_ID>","percentage":100}]'
   ```
4. ตรวจสุขภาพระบบทั้ง 5 ข้อด้านบนอีกครั้ง

---

## 4. เตรียม staging DB (Neon Branch `cf-staging`)

```sh
# 1) สร้าง sentinel ของ guard บน branch staging เท่านั้น — ห้ามสร้างบน production DB เด็ดขาด
psql "$STAGING_DB_URL" -c "CREATE TABLE cloudflare_staging_guard (marker text NOT NULL); INSERT INTO cloudflare_staging_guard (marker) VALUES ('cf-staging');"
# 2) ล้างข้อมูลจริง/ข้อมูลลูกค้า (มี guard ปฏิเสธถ้าชื่อ DB เป็น prod หรือไม่มี sentinel)
psql "$STAGING_DB_URL" -v ON_ERROR_STOP=1 -f cloudflare/scripts/sanitize-staging-db.sql
# 3) ยืนยัน SELECT ท้ายสคริปต์เป็น 0 ทุกแถว และสร้าง webhook URL ใหม่ให้บอททดสอบผ่าน POST /api/bots/{bot}/regenerate-webhook
```

---

## 5. คำสั่งตรวจก่อน merge

```sh
cd cloudflare/backend && npm test && bash tests/entrypoint.test.sh
cd ../frontend && npm test
```

หมายเหตุ: `cloudflare/backend` `npm run typecheck` มีข้อผิดพลาดเดิมค้างอยู่ที่ `vitest.config.ts:9` (`TS2345`, exit `2`) จึงยังไม่รวมในชุดคำสั่งนี้และไม่ได้แก้ใน PR นี้ (CI ไม่ได้รัน `typecheck`)
