# bot-fb Railway-to-Cloudflare Migration Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** ย้าย `bot-fb` ทั้งระบบ (Frontend, Backend Laravel + Queue + Scheduler, Reverb WebSocket, Storage) จาก Railway ไปรันบน Cloudflare แบบแยกขนานโดยคงฐานข้อมูล Neon Postgres เดิมและไม่กระทบระบบเดิมจนกว่าจะสลับจริง

**Architecture:** แยกโครงสร้าง Cloudflare ทั้งหมดไว้ใต้โฟลเดอร์ใหม่ `cloudflare/` (ไม่แตะไฟล์ Railway) โดยใช้ Workers Static Assets สำหรับ Frontend SPA (`www.botjao.com`), Cloudflare Containers (`basic` 1 GiB RAM) + Cron Trigger ทุก 1 นาทีสำหรับ Backend/Queue/Scheduler (`api.botjao.com`), Cloudflare Containers (`lite` 256 MiB RAM) สำหรับ Laravel Reverb (`ws.botjao.com`), ตัด Redis ไปใช้ Neon Postgres (`database` driver) และใช้ Cloudflare R2 สำหรับไฟล์อัปโหลด ทดสอบคู่ขนานบน Neon Branch + บอททดสอบก่อนสลับ DNS

**Tech Stack:** Cloudflare Workers Paid, Cloudflare Containers (GA), Durable Objects, Workers Static Assets, Cron Triggers, Cloudflare R2, Wrangler v4+, TypeScript, PHP 8.4 / Laravel 13.44.1, React 19 / Vite 8, Neon Postgres (`pgsql` + `mhha_acc`).

**Spec:** `docs/superpowers/specs/2026-12-09-cloudflare-migration-design.md`

---

## Global Constraints

- ห้ามแก้ไข ลบ หรือทำให้ไฟล์ Railway เดิมใช้งานไม่ได้ (`backend/Dockerfile`, `backend/Dockerfile.reverb`, `frontend/railway.json`, `frontend/nixpacks.toml`, `frontend/Procfile`, `frontend/server.js`) จนกว่าจะผ่าน Phase 6 และเจ้านายอนุมัติ
- ห้ามใส่ API key, token, database URL หรือรหัสผ่านลงในโค้ด, `wrangler.jsonc`, คำสั่ง CLI หรือ log (ใช้ `wrangler secret put` หรือไฟล์สิทธิ์ 0600 เท่านั้น)
- ห้ามให้ระบบ Cloudflare ช่วงทดสอบต่อเข้า Neon Production DB โดยที่ `ENABLE_SCHEDULER=true`, `ENABLE_QUEUE_WORKERS=true` หรือ `RUN_MIGRATIONS_ON_BOOT=true`
- ห้าม commit, push, deploy หรือสร้างทรัพยากรบน Cloudflare/DNS/Railway โดยไม่ได้รับอนุมัติจากเจ้านายตาม gate ของแต่ละ Phase
- โค้ดที่แก้ใน `backend/` ต้อง backward-compatible 100% กับ Railway ที่ยังใช้ `QUEUE_CONNECTION=redis` และ `CACHE_STORE=failover` และต้องผ่าน `./vendor/bin/phpunit` + `./vendor/bin/pint --test` ทั้งหมด
- `backend/Dockerfile` เวอร์ชัน Cloudflare ต้องใช้ PHP `8.4.27-fpm-alpine` (และ `8.4.27-cli-alpine` สำหรับ Reverb) ตรงกับ security pin ปัจจุบัน

## Review Focus

1. **LINE Webhook Cold-Start Cut-off (~1.8s):** หาก Container หลับหรือกำลัง recycle ระหว่างมี LINE webhook เข้ามา Worker router ต้องไม่ค้างเกิน timeout และ Cron keep-warm ต้องรักษา Container ให้ตื่นเสมอ (ปักหมุดเทสต์ใน Task 4 และ Task 7)
2. **No-Redis Health & Throttling Latency:** เมื่อ `QUEUE_CONNECTION=database` และ `CACHE_STORE=database` ห้ามโค้ดพยายามเชื่อมต่อ Redis แล้วติด connect timeout 0.5–1.05 วิทุก request และ `/api/health/realtime` ต้องไม่รายงาน `queue.ok = false` เมื่อไม่มี Redis (ปักหมุดเทสต์ใน Task 1 และ Task 2)
3. **Safety Flags Fail-Closed on Production DB:** ใน `cloudflare/backend/entrypoint.sh` หากไม่ได้ตั้งค่า `ENABLE_SCHEDULER`, `ENABLE_QUEUE_WORKERS`, `RUN_MIGRATIONS_ON_BOOT` หรือตั้งค่าผิดรูป ต้อง **default เป็น `false` (fail-closed)** เสมอ เพื่อกันเผลอสตาร์ท scheduler/worker ซ้อนกับ Railway (ปักหมุดเทสต์ใน Task 4)
4. **Ephemeral Disk Media Loss:** Container disk หายเมื่อ restart/sleep — หากเผลอตั้ง `FILESYSTEM_DISK=local` บน Cloudflare การอัปโหลดเอกสาร/รูปจะหายทันที จึงต้องมี boot guard เตือน/ปฏิเสธเมื่อ `APP_ENV=production` และ `CLOUDFLARE_CONTAINER=true` แต่ `FILESYSTEM_DISK != r2` (ปักหมุดเทสต์ใน Task 4)
5. **Reverb WebSocket + REST Probe Dual Traffic:** `ws.botjao.com` ต้องรองรับทั้ง WebSocket upgrade จากเบราว์เซอร์ (`laravel-echo`) และ HTTP REST API (`GET /apps/{id}/channels`, `POST /apps/{id}/events`) จาก `RealtimeHealthProbe` และ Laravel broadcaster พร้อมกันโดยไม่ตัดกันเอง (ปักหมุดเทสต์ใน Task 5 และ Task 7)

---

## File Structure Overview

- **Modify (backward-compatible ใน `backend/` — แค่ 2 ไฟล์):**
  - `backend/app/Support/QueueRouter.php` — ข้ามการเช็ค `RedisHealthGate` เมื่อ `config('queue.default') === 'database'`
  - `backend/app/Console/Commands/CheckRealtimeHealth.php` — ข้าม loop `size()` 4 รอบที่ซ้ำซ้อนเมื่อ `config('queue.default') === 'database'` โดยคง `available_at <= now()->timestamp` และโครงสร้าง `['database' => $database]`
- **Create (แยกทั้งหมดภายใต้ `cloudflare/`):**
  - `cloudflare/README.md` — คู่มือ runbook ของ Cloudflare stack
  - `cloudflare/frontend/wrangler.jsonc`, `cloudflare/frontend/src/index.ts`, `cloudflare/frontend/package.json`
  - `cloudflare/backend/Dockerfile`, `cloudflare/backend/Dockerfile.dockerignore`, `cloudflare/backend/php-fpm.conf`, `cloudflare/backend/opcache.ini`, `cloudflare/backend/supervisord.conf.tpl`, `cloudflare/backend/entrypoint.sh`, `cloudflare/backend/wrangler.jsonc`, `cloudflare/backend/src/index.ts`, `cloudflare/backend/package.json`
  - `cloudflare/reverb/Dockerfile`, `cloudflare/reverb/Dockerfile.dockerignore`, `cloudflare/reverb/wrangler.jsonc`, `cloudflare/reverb/src/index.ts`, `cloudflare/reverb/package.json`
  - `cloudflare/scripts/sanitize-staging-db.sql` — สคริปต์ล้าง token/config และงานค้างครบทั้ง 6 ตารางบน Neon Branch `cf-staging` (มี guard ห้ามรันบน production!)

---

## Phase 0: Pre-Flight Audit & Owner Gate (ก่อนเขียนโค้ด)

### Task 0: ตรวจสภาพแวดล้อมจริงและรับการอนุมัติจากเจ้านาย

**Owner:** PM - Dev + Dev - DevOps (ร่วมกับเจ้านาย)

- [ ] **Step 1: รับการยืนยันจากเจ้านาย 5 ข้อ** (ตาม Spec §8): ยืนยันแนวทาง A (Containers + Workers), สิทธิ์ Workers Paid plan ($5/ด.), ตัด Redis ใช้ Neon, ระบุบอททดสอบสำหรับ staging, ช่วงเวลา cutover 04:30–05:30 น.
- [ ] **Step 2: DevOps ตรวจค่าปัจจุบันแบบ Read-Only (ไม่พิมพ์ secret):**
  - ตรวจว่าบน Railway ตั้ง `FILESYSTEM_DISK=r2` อยู่แล้วหรือไม่ (ถ้ายังมีไฟล์ใน local disk ให้วางแผน sync ขึ้น R2)
  - บันทึก DNS records เดิมทั้งหมดของ `botjao.com` (`www`, `api`, `ws`, `cdn`, และ TTL) ลงไฟล์บันทึกใน repo/runbook เพื่อใช้ rollback
  - ตรวจว่า `mhha_acc_db` หรือ EasySlip มี IP allowlist ที่ผูกกับ Railway หรือไม่
  - ตรวจว่าบัญชี Cloudflare เปิด Workers Paid + Containers แล้ว และสร้าง API token เฉพาะงาน deploy (เก็บในไฟล์สิทธิ์ `0600`)
- [ ] **Step 3: เตรียม Neon Staging Branch:**
  - สร้าง Neon Branch ชื่อ `cf-staging` จาก `main` ของ `bot-fb` DB (และไม่ใส่ `MHHA_ACC_DATABASE_URL` จริงใน staging)
  - สร้าง R2 bucket แยกชื่อ `bot-fb-staging` (หรือ prefix แยก) สำหรับทดสอบ

---

## Phase 1: Backend No-Redis Compatibility

### Task 1: ทำให้ `QueueRouter` ข้าม `RedisHealthGate` เมื่อใช้ `database` queue และเพิ่ม Regression Test สำหรับ `RedisFallbackMiddleware`

**Files:**
- Modify: `backend/app/Support/QueueRouter.php`
- Test: `backend/tests/Unit/QueueRouterDatabaseModeTest.php`
- Test: `backend/tests/Feature/RedisFallbackMiddlewareDatabaseModeTest.php` *(regression guard — `RedisFallbackSwitch::apply()` short-circuit ให้อยู่แล้ว ไม่ต้องแก้ `RedisFallbackMiddleware.php`)*

**Interfaces:**
- Consumes: `config('queue.default')`, `config('cache.default')`, `config('session.driver')`
- Produces:
  - `QueueRouter::connection(): ?string` — คืน `null` ทันทีโดยไม่เรียก `RedisHealthGate::isRedisUp()` เฉพาะเมื่อ `config('queue.default') === 'database'` (คงพฤติกรรมเดิมสำหรับ `redis` และ `sync` เพื่อไม่ให้ `QueueRouterConnectionTest` เดิมล้ม)

- [ ] **Step 1: Write the failing unit test for `QueueRouter` in database mode**

Create `backend/tests/Unit/QueueRouterDatabaseModeTest.php`:
```php
public function test_connection_skips_redis_health_gate_when_default_queue_is_database(): void
{
    config(['queue.default' => 'database']);
    $gate = Mockery::mock(RedisHealthGate::class);
    $gate->shouldNotReceive('isRedisUp');
    $this->app->instance(RedisHealthGate::class, $gate);

    $this->assertNull(QueueRouter::connection());
    $this->assertSame('database', QueueRouter::asyncConnection());
}
```

- [ ] **Step 2: Run unit test to verify it fails**

Run: `cd backend && ./vendor/bin/phpunit tests/Unit/QueueRouterDatabaseModeTest.php`  
Expected: FAIL (`isRedisUp` called when it should not be)

- [ ] **Step 3: Implement minimal guard in `QueueRouter::connection()`**

เพิ่ม `if (config('queue.default') === 'database') { return null; }` ก่อนเรียก `RedisHealthGate::isRedisUp()` *(ห้ามใช้ `!== 'redis'` เพราะ `phpunit.xml` ใช้ `'sync'` และ `QueueRouterConnectionTest` ทดสอบตอน default เป็น `'sync'`)*

- [ ] **Step 4: Add regression feature test `backend/tests/Feature/RedisFallbackMiddlewareDatabaseModeTest.php`**

ยืนยันว่าเมื่อ `queue.default`, `cache.default`, `session.driver` เป็น `'database'` ทั้งหมด การเรียก `GET /api/health` ไม่เรียก `RedisHealthGate::isRedisUp()` เลย

- [ ] **Step 5: Run tests to verify pass and no regression**

Run: `cd backend && ./vendor/bin/phpunit tests/Unit/QueueRouterDatabaseModeTest.php tests/Unit/QueueRouterConnectionTest.php tests/Unit/QueueRouterTest.php tests/Feature/RedisFallbackMiddlewareDatabaseModeTest.php`  
Expected: PASS 100%

- [ ] **Step 6: Commit (เมื่อได้รับอนุญาตจากเจ้านายใน branch `feat/cloudflare-migration`)**

---

### Task 2: ตัด Query ซ้ำซ้อนใน `CheckRealtimeHealth::sampleBacklog()` เมื่อใช้ `database` queue

**Files:**
- Modify: `backend/app/Console/Commands/CheckRealtimeHealth.php` (`sampleBacklog()`)
- Test: `backend/tests/Feature/Health/RealtimeHealthDatabaseQueueTest.php`

**Interfaces:**
- Consumes: `config('queue.default')`, `DB::table('jobs')->where('available_at', '<=', now()->timestamp)->count()`
- Produces:
  - `CheckRealtimeHealth::sampleBacklog(): array` — เมื่อ `$connection === 'database'` ข้าม loop `Queue::connection($connection)->size($queue)` (4 query ซ้ำซ้อน) และคืน `['database' => ['ready' => int|null]]` โดยไม่เรียก Redis และไม่นับ delayed/future jobs
  - `GET /api/health/realtime` — คืน `checks.queue.ok = true` และ `checks.queue.depth` เท่ากับจำนวน ready jobs ในตาราง `jobs` (ไม่ double-count ใน `HealthController::sumBacklog()`)

- [ ] **Step 1: Write failing test `backend/tests/Feature/Health/RealtimeHealthDatabaseQueueTest.php`**

Assert:
- ตั้ง `queue.default = 'database'`
- แทรก 2 ready jobs (`available_at <= now()`) และ 1 future delayed job (`available_at > now() + 300`) ลงตาราง `jobs`
- Spy `Queue::connection` ยืนยันว่าไม่เรียก `Queue::connection('database')->size(...)` ซ้ำ 4 รอบ
- รัน `artisan health:check-realtime` แล้วตรวจ snapshot (`queue.backlog` มีเฉพาะ `['database' => ['ready' => 2]]`) และตรวจ `GET /api/health/realtime` คืน `checks.queue.ok === true` และ `checks.queue.depth === 2`

- [ ] **Step 2: Run test to verify failure**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Health/RealtimeHealthDatabaseQueueTest.php`  
Expected: FAIL (เพราะ `sampleBacklog()` ปัจจุบันเรียก `Queue::connection('database')->size(...)` 4 รอบ)

- [ ] **Step 3: Update `CheckRealtimeHealth::sampleBacklog()`**

เมื่อ `$connection === 'database'` ให้ข้าม loop `self::QUEUE_NAMES` และคืน `['database' => $database]` โดยคง query `where('available_at', '<=', now()->timestamp)` ไว้เหมือนเดิม

- [ ] **Step 4: Run full backend test suite + Pint**

Run: `cd backend && ./vendor/bin/phpunit tests/Feature/Health/RealtimeHealthDatabaseQueueTest.php tests/Feature/HealthControllerRealtimeTest.php && ./vendor/bin/phpunit && ./vendor/bin/pint --test`  
Expected: 0 failures, Pint PASS

---

## Phase 2: Cloudflare Infrastructure Code (ใต้โฟลเดอร์ `cloudflare/` แยกขาดจาก Railway)

### Task 3: สร้าง Cloudflare Frontend Worker (Workers Static Assets + `/health`)

**Files:**
- Create: `cloudflare/frontend/package.json`
- Create: `cloudflare/frontend/wrangler.jsonc`
- Create: `cloudflare/frontend/src/index.ts`
- Create: `cloudflare/frontend/src/index.test.ts`

**Interfaces:**
- Consumes: `../../frontend/dist` (ผลจาก `npm --prefix frontend run build`)
- Produces:
  - `GET /health` → `200 {"status":"ok"}` (`Content-Type: application/json`)
  - ทุก path อื่น → static assets หรือ SPA fallback `index.html` (`200 OK`) พร้อม `Cache-Control: no-cache` สำหรับ HTML และ `immutable` สำหรับ `/assets/*`

- [ ] **Step 1: Write failing test for `/health` worker handler**

Test ด้วย Vitest (`cloudflare/frontend/src/index.test.ts`) ยืนยันว่า `GET /health` คืน status 200 และ body `{"status":"ok"}`

- [ ] **Step 2: Create `cloudflare/frontend/wrangler.jsonc` and `src/index.ts`**

ตั้งค่าสำคัญใน `wrangler.jsonc`:
- `"name": "bot-fb-frontend"` (และ env `staging` ชื่อ `bot-fb-frontend-staging`)
- `"main": "src/index.ts"`
- `"assets": { "directory": "../../frontend/dist", "not_found_handling": "single-page-application", "run_worker_first": ["/health"] }`
- เพิ่ม `_headers` หรือจัดการ header cache สำหรับ `/assets/*` และ `/index.html`

- [ ] **Step 3: Verify build & local preview**

Run: `cd frontend && npm run build && cd ../cloudflare/frontend && npm test && npx wrangler dev --local` (เช็ค `curl http://localhost:8787/health` → `{"status":"ok"}` และ `curl -I http://localhost:8787/conversations/123` → `200` เป็น `index.html`)

---

### Task 4: สร้าง Cloudflare Backend Container + Worker Router + Cron Keep-Warm

**Files:**
- Create: `cloudflare/backend/Dockerfile`
- Create: `cloudflare/backend/Dockerfile.dockerignore`
- Create: `cloudflare/backend/php-fpm.conf`
- Create: `cloudflare/backend/opcache.ini`
- Create: `cloudflare/backend/supervisord.conf.tpl`
- Create: `cloudflare/backend/entrypoint.sh`
- Create: `cloudflare/backend/package.json`
- Create: `cloudflare/backend/wrangler.jsonc`
- Create: `cloudflare/backend/src/index.ts`
- Create: `cloudflare/backend/tests/entrypoint.test.sh`

**Interfaces:**
- Consumes: `backend/` (build context ที่ root repo ด้วย `-f cloudflare/backend/Dockerfile`), secrets (`DB_URL`, `MHHA_ACC_DATABASE_URL`, `APP_KEY`, `OPENROUTER_API_KEY`, `R2_*`, `REVERB_*`, ฯลฯ)
- Produces:
  - Worker `bot-fb-backend` (และ `bot-fb-backend-staging`) ผูก Durable Object `BackendContainer` (`instance_type: "basic"`, `max_instances: 1`, `sleepAfter: "10m"`) พร้อม forward secrets/vars ผ่าน `envVars` เข้า container process
  - HTTP routing ทุก path (`/api/*`, `/up`, `/api/broadcasting/auth`) ไปยัง Container port `8080`
  - Cron Trigger `* * * * *` ยิง keep-warm `GET /up` (ไม่เพิ่ม HTTP cron endpoint ใหม่; งานตารางเวลารันผ่าน CLI `[program:scheduler]` ใน supervisord)
  - Queue coverage ใน `supervisord.conf.tpl`: `queue-worker-llm` (`--queue=llm,webhooks,default --timeout=160`) และ `queue-worker-fast` (`--queue=webhooks,default,low --timeout=160`) บน `database` connection ครบทั้ง 4 คิว (`llm`, `webhooks`, `default`, `low`)
  - Safety flags แบบ **fail-closed** ใน `entrypoint.sh`:
    - `ENABLE_SCHEDULER` (default `false`) → ควบคุม `autostart` ของ `[program:scheduler]`
    - `ENABLE_QUEUE_WORKERS` (default `false`) → ควบคุม `autostart` ของ `queue-worker-llm` และ `queue-worker-fast`
    - `RUN_MIGRATIONS_ON_BOOT` (default `false`) → รัน `php artisan migrate --force` เฉพาะเมื่อเป็น `true` เท่านั้น
    - Guard: ถ้า `APP_ENV=production` และ `FILESYSTEM_DISK != r2` ให้ exit non-zero (กันเขียนไฟล์ลง ephemeral disk)

- [ ] **Step 1: Write failing shell test `cloudflare/backend/tests/entrypoint.test.sh`**

ทดสอบ 5 เคสของ `entrypoint.sh` (dry-run mode):
1. ไม่ตั้ง env flag ใดๆ → `scheduler`, `queue-worker-llm`, `queue-worker-fast` มี `autostart=false` และไม่รัน `migrate`
2. ตั้ง `ENABLE_SCHEDULER=true` + `ENABLE_QUEUE_WORKERS=true` → `autostart=true` ครบทุกตัว และ config ที่สร้างขึ้นครอบคลุมคิว `llm`, `webhooks`, `default`, `low` ครบทั้ง 4 คิว (`--timeout=160`)
3. ตั้ง `APP_ENV=production` + `FILESYSTEM_DISK=local` → exit non-zero (ปฏิเสธ ephemeral disk)
4. ตั้ง `APP_ENV=production` + `FILESYSTEM_DISK=r2` → ผ่าน
5. `cloudflare/backend/Dockerfile.dockerignore` มี pattern ยกเว้น `**/.env`, `**/.env.*`, `.git`, `frontend/`, `backend/vendor`, `.worktrees/`

- [ ] **Step 2: Create `Dockerfile`, `Dockerfile.dockerignore`, `php-fpm.conf` (`pm.max_children=8`), `opcache.ini` (`64M`), `supervisord.conf.tpl`, `entrypoint.sh`**

ใช้ base image `php:8.4.27-fpm-alpine`, คง PHP extensions เดิมทั้งหมด (`pdo`, `pdo_pgsql`, `pgsql`, `mbstring`, `exif`, `pcntl`, `bcmath`, `gd`, `zip`, `opcache`), ปิด nginx fastcgi buffering เมื่อมี `X-Accel-Buffering: no` เพื่อรองรับ SSE streaming

- [ ] **Step 3: Create `cloudflare/backend/wrangler.jsonc` and `src/index.ts`**

- ตั้ง Durable Object `BackendContainer extends Container` (`defaultPort = 8080`, `sleepAfter = '10m'`, `enableInternet = true`) และส่งต่อ secrets/vars ผ่าน `envVars` เข้า container ชัดเจน
- ส่งต่อ headers (`X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host`, `Host`) ให้ Laravel `TrustProxies` และ Sanctum ทำงานถูกต้อง
- เขียน `scheduled()` handler เรียก `BackendContainer` singleton ID (`"primary"`) ยิง `GET /up` เพื่อ keep-warm/ปลุก Container ทุก 1 นาที (log error ถ้าไม่ 200)

- [ ] **Step 4: Run entrypoint test, Docker build & secret-leak verification**

Run:
1. `bash cloudflare/backend/tests/entrypoint.test.sh`
2. `docker build -f cloudflare/backend/Dockerfile -t bot-fb-cf-backend:test .`
3. ตรวจว่า **ไม่มี `.env` หลุดเข้า image**: `docker run --rm --entrypoint sh bot-fb-cf-backend:test -c 'test ! -f /var/www/html/.env && echo CLEAN'` → ต้องพิมพ์ `CLEAN`
4. ทดสอบ boot container แบบ local ด้วย env จำลอง + ตรวจ RAM usage ผ่าน `docker stats --no-stream`, แล้วลบ image ชั่วคราวหลังทดสอบ  
Expected: ทุก test ผ่าน, ไม่มี `.env` ใน image, RAM idle < 450 MiB (เหลือ headroom >55% ใน 1 GiB)

---

### Task 5: สร้าง Cloudflare Reverb WebSocket Container + Worker Proxy

**Files:**
- Create: `cloudflare/reverb/Dockerfile`
- Create: `cloudflare/reverb/Dockerfile.dockerignore`
- Create: `cloudflare/reverb/package.json`
- Create: `cloudflare/reverb/wrangler.jsonc`
- Create: `cloudflare/reverb/src/index.ts`

**Interfaces:**
- Consumes: `backend/`, secrets (`APP_KEY`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`), vars (`REVERB_HOST`, `REVERB_ALLOWED_ORIGINS`)
- Produces:
  - Worker `bot-fb-reverb` (และ `bot-fb-reverb-staging`) ผูก Durable Object `ReverbContainer` (`instance_type: "lite"`, `max_instances: 1`, `sleepAfter: "10m"`) พร้อม forward secrets/vars ผ่าน `envVars` เข้า container
  - รองรับทั้ง `wss://` upgrade (`laravel-echo`) และ `https://` REST API (`GET /apps/{id}/channels`, `POST /apps/{id}/events`)

- [ ] **Step 1: Create `cloudflare/reverb/Dockerfile`, `Dockerfile.dockerignore`, `wrangler.jsonc`, and `src/index.ts`**

ใช้ base image `php:8.4.27-cli-alpine`, port `8080`, `enableInternet = true`, forward ทั้ง HTTP และ WebSocket upgrade เข้า `ReverbContainer` singleton `"primary"`, ยกเว้น `**/.env` ใน `Dockerfile.dockerignore`

- [ ] **Step 2: Verify Docker build, no-`.env` check & local boot**

Run: `docker build -f cloudflare/reverb/Dockerfile -t bot-fb-cf-reverb:test .` และ `docker run --rm --entrypoint sh bot-fb-cf-reverb:test -c 'test ! -f /var/www/html/.env && echo CLEAN'` (เช็ค RAM usage < 120 MiB ใน 256 MiB แล้วลบ image ชั่วคราวหลังทดสอบ)

---

### Task 6: สร้างสคริปต์ป้องกันและคู่มือ Runbook สำหรับ Staging & Cutover

**Files:**
- Create: `cloudflare/scripts/sanitize-staging-db.sql`
- Create: `cloudflare/README.md`

**Interfaces:**
- Produces:
  - `sanitize-staging-db.sql` — มี guard ตรวจสอบก่อนรัน (ห้ามรันถ้าไม่ตรงเงื่อนไข staging) เพื่อล้างข้อมูล/งานค้างที่อาจส่งข้อความจริงครบทั้ง 6 ตารางบน Neon Branch `cf-staging`:
    1. `bots`: ล้าง `channel_access_token = NULL`, `channel_secret = NULL`, `auto_delivery_enabled = false`
    2. `flow_plugins`: ตั้ง `enabled = false` และลบ `access_token`, `chat_id` ใน JSON `config` ของปลั๊กอิน `type = 'telegram'` ทั้งหมด (กันแจ้งเตือนเข้ากลุ่ม Telegram จริง)
    3. `bot_settings`: ตั้ง `follow_up_enabled = false`, `outage_recovery_enabled = false`
    4. `user_settings`: ล้าง `line_channel_access_token = NULL`, `line_channel_secret = NULL`, `easyslip_api_token = NULL`
    5. `jobs`: `TRUNCATE TABLE jobs` (ล้าง production jobs ที่ถูกโคลนมาพร้อม Neon branch)
    6. `account_deliveries` และ `follow_up_approvals`: ปิดแถว pending ที่ถูกโคลนมาเป็น cancelled/expired เพื่อไม่ให้ `delivery:remind` หรือ `ReconcileCustomerFollowUps` ทำงานซ้ำ
  - `cloudflare/README.md` — รายการ secrets ที่ต้องตั้ง, คำสั่ง deploy staging/prod, การ rollout/restart container หลังเปลี่ยน env, checklist สลับ DNS, และขั้นตอน rollback

- [ ] **Step 1: Write `sanitize-staging-db.sql` and `cloudflare/README.md`**
- [ ] **Step 2: Dry-run SQL syntax check ใน transaction (`BEGIN; ... ROLLBACK;`) บน local/test Postgres เท่านั้น (ห้ามรันบน production)**

---

## Phase 3: Parallel Staging Deploy & End-to-End Verification (ต้องได้รับอนุมัติจากเจ้านายก่อน deploy)

### Task 7: Deploy 3 Workers ขึ้น Staging (`cf-app` / `cf-api` / `cf-ws` `.botjao.com`) บน Neon Branch `cf-staging`

**Owner:** Dev - DevOps + Dev - QA

- [ ] **Step 1: รัน `sanitize-staging-db.sql` บน Neon Branch `cf-staging` และตรวจด้วย `SELECT` ยืนยันว่าไม่มี token ของบอทจริง, `flow_plugins` (Telegram), `user_settings`, หรือแถวค้างใน `jobs` เหลืออยู่**
- [ ] **Step 2: ตั้ง secrets ของ staging workers ผ่าน `wrangler secret put` (ชี้ `DB_URL` ไป `cf-staging`, `FILESYSTEM_DISK=r2` ชี้ `bot-fb-staging`, ไม่มี `MHHA_ACC_DATABASE_URL` จริง, `ENABLE_SCHEDULER=true`, `ENABLE_QUEUE_WORKERS=true`)**
- [ ] **Step 3: Deploy `bot-fb-reverb-staging`, `bot-fb-backend-staging`, `bot-fb-frontend-staging` และผูก custom domain `cf-ws` / `cf-api` / `cf-app` `.botjao.com`**
- [ ] **Step 4: รันชุดทดสอบ E2E บน Staging (QA ตรวจและบันทึกหลักฐาน):**
  1. `GET https://cf-api.botjao.com/api/health` → `200 healthy`
  2. `GET https://cf-api.botjao.com/api/health/realtime` → `200 healthy`, `broadcasting.live: true`, `queue.ok: true`
  3. `GET https://cf-app.botjao.com/health` → `200 {"status":"ok"}`
  4. **Webhook latency test (10 ครั้งติดต่อกัน + เว้นช่วง 5 นาที):** ทดสอบยิง webhook จากบอททดสอบ → เวลาตอบกลับ < 1.5 วิ (ยืนยัน Cron keep-warm ทำให้ไม่มี cold start)
  5. **Long LLM job + SSE streaming test:** (a) ส่งคำถามผ่านบอททดสอบที่เรียก OpenRouter + RAG → ยืนยัน `queue-worker-llm` ประมวลผลจบและตอบกลับได้ (b) ทดสอบ Chat Emulator SSE (`POST /api/bots/{botId}/flows/{flowId}/stream`) ยืนยันว่า chunks ไหลทีละส่วนไม่ถูก nginx/Worker buffer
  6. **Realtime WebSocket test:** เปิดหน้าแชทบน `cf-app.botjao.com` → ข้อความใหม่เด้งทันทีผ่าน `cf-ws.botjao.com` และ reconnect ได้หลัง container restart
  7. **Chat Media Upload + KB Embedding + RAM/Neon check:** (a) อัปโหลดรูปผ่าน `POST /api/bots/{bot}/conversations/{conversation}/upload` และส่งรูปขาเข้าผ่าน LINE บอททดสอบ → ไฟล์ขึ้น R2 และเปิดดูได้ (b) สร้างเอกสาร KB ข้อความขนาดใหญ่ (`ProcessDocument` embedding job) → ตรวจ peak RAM container ไม่เกิน 80% ของ 1 GiB (ถ้าเกิน ให้เปิดแผนสำรองแยก `queue-worker-llm` เป็น container `basic` ที่ 2) และเช็ค Neon CU / connections / ขนาดตาราง `cache` จากการ polling ของ 2 workers
  8. **Scheduler test:** ตรวจ log ว่า CLI `scheduler` รันครบทุกนาที และงาน 5/15 นาทีทำงานจริงโดยไม่ติด timeout
  9. **Zero-Impact Check บน Railway:** ยืนยันว่า Railway production ยังรันปกติ ไม่มี error และไม่มีข้อความหรือการ์ด Telegram ใดส่งถึงลูกค้า/กลุ่มจริง

---

## Phase 4: Pre-Cutover Smoke Test กับ Production DB (Read-Only / Flags OFF)

### Task 8: Deploy Production Workers ในโหมด Safe Standby (ยังไม่สลับ DNS)

**Owner:** Dev - DevOps + Dev - QA (ต้องได้รับอนุมัติจากเจ้านาย)

- [ ] **Step 1: ตั้ง secrets/vars ของ production workers (`bot-fb-backend`, `bot-fb-reverb`, `bot-fb-frontend`) สำหรับโดเมนเตรียมสลับ `pre-*` โดยตั้ง safety flags เป็น OFF ทั้งหมด:**
  - `ENABLE_SCHEDULER=false`
  - `ENABLE_QUEUE_WORKERS=false`
  - `RUN_MIGRATIONS_ON_BOOT=false`
  - `CACHE_PREFIX=botfb_cf_`
  - `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`, `FILESYSTEM_DISK=r2`
  - ตั้ง `APP_URL=https://pre-api.botjao.com`, `CORS_ALLOWED_ORIGINS=https://pre-app.botjao.com`, `SANCTUM_STATEFUL_DOMAINS=pre-app.botjao.com`, `REVERB_HOST=pre-ws.botjao.com`, `REVERB_ALLOWED_ORIGINS=pre-app.botjao.com`
- [ ] **Step 2: Deploy ไปยังโดเมนเตรียมสลับ (`pre-api.botjao.com`, `pre-ws.botjao.com`, `pre-app.botjao.com`) โดยยังไม่แตะ `api` / `www` `.botjao.com`**
- [ ] **Step 3: Smoke test แบบ read-only:**
  - `GET https://pre-api.botjao.com/api/health` → `200` (ยืนยันต่อ Neon Production จริงได้)
  - `GET https://pre-api.botjao.com/up` → `200`
  - Login admin บน `pre-app.botjao.com` → เปิดดูห้องแชทจริงและรูปจาก R2 ได้ครบ (ห้ามกดส่งข้อความหาลูกค้า!)
  - ตรวจ WebSocket `pre-ws.botjao.com` โดยตรง: ยืนยันเบราว์เซอร์เชื่อมต่อ `wss://pre-ws.botjao.com` ผ่าน `/api/broadcasting/auth` ได้สำเร็จ *(หมายเหตุ: `GET /api/health/realtime` จะรายงาน `status: degraded` / `broadcasting.live: null` เป็นพฤติกรรมปกติขณะ `ENABLE_SCHEDULER=false` เพราะยังไม่มี snapshot)*
  - ยืนยันใน log ว่าไม่มี scheduler หรือ queue worker สตาร์ทขึ้นเลยแม้แต่ตัวเดียว

---

## Phase 5: Production Cutover & Post-Cutover Verification (ต้องได้รับอนุมัติจากเจ้านาย)

### Task 9: สลับ DNS/Webhook จริงช่วง 04:30–05:30 น. เวลาไทย

**Owner:** Dev - DevOps (PM - Dev + Dev - QA ร่วมเฝ้าดู)

- [ ] **Step 1: เตรียมก่อนหยุดระบบ (Zero-Downtime Prep):**
  - บันทึกสำเนา DNS record เดิมทุกตัว (`api.botjao.com` → `CNAME k4c57o94.up.railway.app` proxied **true**, `www.botjao.com` → `CNAME 8z84b99q.up.railway.app` proxied **false**, `ws.botjao.com` **ไม่มีอยู่จริงในโซน**) — ค่าครบอยู่ใน `/var/lib/openbot/OpenBot/Shared/dev-team/2026-12-09-botjao-dns-before-cloudflare.md` (บันทึกแล้ว 9 ธ.ค. 2026)
  - Build และ deploy `bot-fb-frontend` ด้วย production env (`VITE_API_URL=https://api.botjao.com/api`, `VITE_REVERB_HOST=ws.botjao.com`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https`) ให้เสร็จ **ก่อน** หยุด Railway เพื่อลด downtime ให้สั้นที่สุด
  - ตรวจ Railway `/api/health/realtime` จน `queue.depth === 0`
- [ ] **Step 2: หยุดงานพื้นหลังฝั่ง Railway:**
  - หยุด/Pause Railway `backend` service (ป้องกัน scheduler และ worker ซ้อนกันบน Neon Production)
- [ ] **Step 3: อัปเดต Production Env & เปิดงานพื้นหลังฝั่ง Cloudflare (พร้อม Restart Container):**
  - อัปเดต vars ของ `bot-fb-backend` และ `bot-fb-reverb` เป็น production domains ครบทุกตัว:
    - `APP_URL=https://api.botjao.com`
    - `CORS_ALLOWED_ORIGINS=https://www.botjao.com`
    - `SANCTUM_STATEFUL_DOMAINS=www.botjao.com`
    - `REVERB_HOST=ws.botjao.com`
    - `REVERB_ALLOWED_ORIGINS=www.botjao.com` *(hostname ล้วน ไม่มี `https://`)*
    - `ENABLE_SCHEDULER=true`, `ENABLE_QUEUE_WORKERS=true` (คง `RUN_MIGRATIONS_ON_BOOT=false`)
  - Deploy และ **rollout/restart `BackendContainer` และ `ReverbContainer`** เพื่อให้ `config:cache` และ `supervisord` โหลด env ใหม่จริง (ตรวจ log ว่า `scheduler`, `queue-worker-llm`, `queue-worker-fast` เข้าสถานะ `RUNNING`)
- [ ] **Step 4: สลับ DNS บน Cloudflare (ลบ CNAME เดิมก่อนผูก Custom Domain):**
  - ลบ CNAME เดิม 2 ตัว: `api.botjao.com` (ชี้ `k4c57o94.up.railway.app`) และ `www.botjao.com` (ชี้ `8z84b99q.up.railway.app`) — ห้ามแตะ TXT `_railway-verify.api` และ record ของโปรเจกต์อื่น — แล้วผูก Cloudflare Workers Custom Domains:
    - `api.botjao.com` → `bot-fb-backend` (Webhook LINE/FB/TG ทั้งหมดจะเข้า Cloudflare อัตโนมัติ)
    - `www.botjao.com` → `bot-fb-frontend`
    - `ws.botjao.com` → `bot-fb-reverb`
- [ ] **Step 5: ตรวจหลังสลับทันที (ภายใน 5 นาที):**
  - `curl -sS https://api.botjao.com/api/health` → `200 healthy`
  - `curl -sS https://api.botjao.com/up` → `200`
  - หลังผ่านรอบ `health:check-realtime` แรก (1 นาที): `curl -sS https://api.botjao.com/api/health/realtime` → `200 healthy`, `broadcasting.live: true`, `queue.ok: true`
  - `curl -sS https://www.botjao.com/health` → `200 {"status":"ok"}`
  - ตรวจ log scheduler รอบ 1 นาที และรอบ 5 นาที (`stock:sync-pool`, `customer-follow-up-reconcile`, `outage:send-recovery-notices`) ว่าผ่าน 0 errors
  - ทดสอบเปิดหน้าแชท `https://www.botjao.com` → Login/CORS ผ่าน, WebSocket `wss://ws.botjao.com` connected
- [ ] **Step 6: เฝ้าดูช่วงเช้า (08:00–10:00 น.):**
  - ยืนยันบอท #26 ตอบลูกค้า LINE จริงปกติ, follow-up รอบ 08:15/09:00 ทำงานปกติ, แอดมินเห็นข้อความ realtime ปกติ, และตรวจ Neon CU/connections + ค่าใช้จ่าย Cloudflare วันแรก
- [ ] **Step 7: หากพบปัญหาร้ายแรง (เกณฑ์ Rollback < 3 นาที):**
  - หาก API 5xx ต่อเนื่อง > 3 นาที, LINE webhook ล้ม, CORS พัง, หรือ DB connection ล้น → ทำตาม Rollback Plan ใน Spec §7 ทันที:
    1. ตั้ง `ENABLE_SCHEDULER=false` & `ENABLE_QUEUE_WORKERS=false` บน `bot-fb-backend` และ **บังคับ restart `BackendContainer`** จนยืนยันใน log ว่าหยุด scheduler/workers แล้ว
    2. ถอด Workers Custom Domains (`api`/`www`/`ws` `.botjao.com`) แล้วคืน DNS ตามค่าจริงในไฟล์สำรอง: `api.botjao.com` → `k4c57o94.up.railway.app` (proxied **true**), `www.botjao.com` → `8z84b99q.up.railway.app` (proxied **false**), ส่วน `ws.botjao.com` **ไม่เคยมีในโซนเดิม ให้ลบทิ้ง** ไม่ต้องสร้าง record คืน — ห้ามแตะ TXT `_railway-verify.api` และ record ของโปรเจกต์อื่น
    3. เช็คว่า Railway `reverb` (`reverb-production-7ec8.up.railway.app`) ยังรันอยู่ก่อน (frontend bundle ของ Railway ชี้ WS ที่นี่) แล้วจึงสตาร์ท Railway `backend` และยืนยัน `/api/health` + `/api/health/realtime` + `www.botjao.com/health` กลับมา `HTTP 200`

---

## Phase 6: Standby & Railway Decommission (หลังเสถียร 7–14 วัน + อนุมัติเจ้านาย)

### Task 10: ปิดฉาก Railway และเก็บกวาดไฟล์ชั่วคราว

**Owner:** Dev - DevOps + Dev - Backend

- [ ] **Step 1:** หลังรันบน Cloudflare เสถียรครบ 7–14 วัน และตรวจบิลจริงเดือนแรกบน Cloudflare แล้ว ขอเจ้านายอนุมัติปิด Railway
- [ ] **Step 2:** ลบ Neon Branch `cf-staging`, ลบ R2 bucket `bot-fb-staging`, ลบ staging/pre-cutover Workers & DNS records
- [ ] **Step 3:** ลบโปรเจกต์ `bot-facebook` บน Railway (และยกเลิก subscription ถ้าไม่มีโปรเจกต์อื่น)
- [ ] **Step 4:** เปิด PR เก็บกวาดไฟล์ Railway เดิม (`frontend/railway.json`, `frontend/nixpacks.toml`, `frontend/Procfile`, `frontend/server.js`, อัปเดต `.github/workflows/ci.yml` ให้ deploy Cloudflare แทน)
