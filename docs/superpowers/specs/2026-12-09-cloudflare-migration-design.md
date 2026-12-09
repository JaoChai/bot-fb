# สถาปัตยกรรมการย้ายระบบ bot-fb จาก Railway ไป Cloudflare

**วันที่:** 2026-12-09  
**ผู้จัดทำ:** Dev - Tech Lead  
**สถานะ:** Draft Design Spec (รออนุมัติจากเจ้านายก่อนลงมือสร้าง/deploy)  
**ขอบเขตเอกสาร:** ออกแบบสถาปัตยกรรม, เปรียบเทียบทางเลือก, ประมาณการค่าใช้จ่าย, กลยุทธ์แยกทดสอบคู่ขนาน, และแนวทางสลับระบบ/ย้อนกลับ (ยังไม่มีการแก้ระบบจริงหรือสร้างทรัพยากรบน Cloudflare)

---

## 1. เจตนา เป้าหมาย และขอบเขต

### 1.1 เจตนาของเจ้านาย (Intent & Why)
เจ้านายต้องการเลิกใช้งาน Railway ทั้งหมดสำหรับโปรเจกต์ `bot-fb` แล้วย้ายระบบทั้งหมดไปรันบน Cloudflare แทน โดยคงฐานข้อมูล Neon Postgres ไว้ที่เดิม และต้องสร้างระบบใหม่แยกออกมาแบบขนานเพื่อไม่ให้กระทบระบบที่ลูกค้าใช้งานอยู่บน Railway จนกว่าจะทดสอบผ่านและได้รับอนุมัติให้สลับจริง (สอดคล้องกับประวัติใน Honcho ที่ต้องการย้ายไป Cloudflare และปัญหา `redis.railway.internal` ขัดข้องในอดีต)

### 1.2 เป้าหมาย (Goals)
- **เลิกใช้ Railway 100%** หลังสลับระบบและผ่านช่วงเฝ้าดู (ตัดทั้ง `backend`, `reverb`, `frontend`, และ `Redis 8.2`)
- **คงฐานข้อมูล Neon เดิมทั้ง 2 ก้อน** โดยไม่ต้องย้ายข้อมูล:
  1. ฐานข้อมูลหลัก `bot-fb` (`pgsql`, 134 migrations, `pgvector`)
  2. ฐานข้อมูลสต็อกบัญชีโฆษณา `mhha_acc_db` (`mhha_acc`, ใช้กับ Auto Account Delivery)
- **Zero-disruption parallel build:** ระบบเดิมบน Railway รันต่อได้ตามปกติ 100% ระหว่างสร้างและทดสอบระบบใหม่บน Cloudflare
- **Zero-leak testing:** ช่วงทดสอบคู่ขนานต้องมีกลไกป้องกันระดับโครงสร้างไม่ให้ระบบใหม่ส่งข้อความหาลูกค้าจริง, ไม่แย่งคิว/scheduler, ไม่แก้ schema และไม่แตะสต็อกจริง
- **Rollback ได้ภายใน 2–3 นาที** หากพบปัญหาระหว่างหรือหลังสลับ DNS

### 1.3 สิ่งที่ไม่อยู่ในขอบเขต (Non-Goals)
- ไม่ย้ายฐานข้อมูลออกจาก Neon Postgres (ไม่ย้ายไป Cloudflare D1 หรือ Hyperdrive+D1)
- ไม่เปลี่ยน business logic ของบอท, RAG, Follow-up, หรือ UI ของ Admin Dashboard
- ไม่เขียน backend Laravel ใหม่ทั้งระบบเป็น TypeScript ในรอบการย้ายนี้ (ดูเหตุผลในหัวข้อ 3)

### 1.4 สิ่งที่ถือว่าล้มเหลว (Anti-Goals)
- ระบบทดสอบบน Cloudflare เผลอส่งข้อความ LINE/Facebook/Telegram หาลูกค้าจริง หรือยิงการ์ดแจ้งเตือนซ้ำเข้ากลุ่มจริง
- Scheduler หรือ Queue Worker ของ Cloudflare และ Railway รันซ้อนกันบน Neon Production เดียวกันจนแย่งงานหรือทำงานซ้ำ
- LINE Webhook ตอบช้ากว่า ~1.8 วินาทีเพราะ Container cold start จนข้อความลูกค้าหลุด
- การแก้ไฟล์ใน repo ทำให้ Railway auto-deploy พังระหว่างช่วงเตรียมงาน

---

## 2. สภาพระบบปัจจุบัน (ตรวจจากโค้ดจริง commit `169e5f7` / `main` `a225fe5`)

| องค์ประกอบ | สภาพปัจจุบัน | รายละเอียดที่ตรวจจากโค้ด |
|---|---|---|
| **Backend API + Workers + Scheduler** | Railway service `backend` (`api.botjao.com`) | Laravel 13.44.1 / PHP 8.4.27 (`backend/Dockerfile`), ขนาดโค้ด **312 ไฟล์ PHP (~53,989 บรรทัด)**, **254 ไฟล์เทสต์ (3,371 tests)**, **134 migrations**, **19 Jobs** (LLM timeout 150–160 วิ), **16 scheduled tasks** (`routes/console.php`), รัน 6 โปรเซสใน supervisord (`nginx`, `php-fpm`, `scheduler`, `queue-worker-llm`, `queue-worker-fast`, `queue-worker-db`), `TrustProxies` ตั้ง `$proxies = '*'` อยู่แล้ว |
| **WebSocket (Realtime)** | Railway service `reverb` | Laravel Reverb (`backend/Dockerfile.reverb`), 4 Broadcast Events (`BotSettingsUpdated`, `DocumentStatusUpdated`, `ConversationUpdated`, `MessageSent`), client ใช้ `laravel-echo` + `pusher-js` (`frontend/src/lib/echo.ts`), มี `RealtimeHealthProbe` ยิง `GET /channels` ทุก 1 นาที, `REVERB_SCALING_ENABLED=false` |
| **Frontend** | Railway service `frontend` (`www.botjao.com`) | React 19 + Vite 8 SPA ล้วน (`frontend/server.js` แค่ serve static + SPA fallback + `GET /health` คืน `{"status":"ok"}`) |
| **Redis** | Railway `redis:8.2.10` (`redis.railway.internal`) | ใช้สำหรับ queue/cache/rate-limit โดยมี fallback ลง `database` (Neon) และ `Schedule::useCache('database')` อยู่ในโค้ดแล้ว |
| **File Storage** | `config/filesystems.php` | รองรับ disk `r2` (Cloudflare R2 ผ่าน `league/flysystem-aws-s3-v3`) อยู่แล้ว มีอ้างอิง `cdn.botjao.com` ใน `LINEService.php` *(ยังไม่ได้ตรวจ env จริงบน Railway ว่าตอนนี้ตั้งเป็น `r2` หรือ `local`)* |
| **Database** | Neon Postgres (2 ก้อน) | `DB_URL` (หลัก + `pgvector`) และ `MHHA_ACC_DATABASE_URL` (stock DB) |
| **DNS** | **Cloudflare DNS** | ตรวจ `dig NS botjao.com` ยืนยันแล้วว่าใช้ `tegan.ns.cloudflare.com` และ `charles.ns.cloudflare.com` อยู่แล้ว; `api.botjao.com` เป็น CNAME ชี้ `k4c57o94.up.railway.app` (proxied `true`), `www.botjao.com` ชี้ `8z84b99q.up.railway.app` (proxied `false`), `ws.botjao.com` ไม่มีในโซน (ค่าจริง 9 ธ.ค. 2026 ตามไฟล์สำรอง DNS ของทีม DevOps) |
| **Webhooks ขาเข้า** | LINE / Facebook / Telegram / Telegram Alert | ทุกเส้นทางชี้มาที่ `https://api.botjao.com/api/webhook/...` (`routes/api.php`) |
| **บอทที่ใช้งานจริง** | 2 บอท (#26, #28) | #26 (LINE Adsvance, AI ตอบ + follow-up อัตโนมัติ), #28 (LINE Support, `auto_handover=true` คนตอบเอง) |

---

## 3. ทางเลือกสถาปัตยกรรมบน Cloudflare (เทียบรายชิ้น + อ้างเอกสาร Cloudflare ฉบับปัจจุบัน)

### 3.1 ภาพรวม 3 แนวทางหลักที่พิจารณา

1. **แนวทาง A (แนะนำ) — Hybrid Cloudflare-Native + Cloudflare Containers (GA):**
   - Frontend → **Cloudflare Workers with Static Assets**
   - Backend (PHP 8.4 / Laravel + Queue Workers + Scheduler) → **Cloudflare Containers** (`basic`: 1/4 vCPU, 1 GiB RAM, 4 GB Disk, Always-Warm ด้วย Cron Trigger ทุก 1 นาที)
   - WebSocket (Reverb) → **Cloudflare Containers** (`lite`: 1/16 vCPU, 256 MiB RAM, 2 GB Disk) ผ่าน Durable Object WebSocket proxy
   - Queue / Cache / Session / Scheduler Mutex → **ตัด Redis ทิ้ง ใช้ Neon Postgres (`database` driver)** ที่โค้ดรองรับอยู่แล้ว
   - Storage → **Cloudflare R2**
   - **ข้อดี:** ย้ายได้จริงใน 2–3 สัปดาห์, ใช้โค้ด 54K LOC + เทสต์ 3,371 ข้อเดิมได้ครบ 100%, ตัดจุดพัง Redis, เลิก Railway 100%, ค่าใช้จ่ายใกล้เคียงหรือถูกกว่า Railway
   - **ข้อแลกเปลี่ยน:** ต้องดูแล Docker image PHP ต่อไป และจ่ายค่า Container RAM แบบ 24/7 (รวมทั้งหมดบน Cloudflare ประมาณ **~$15–$19/เดือน** รวมค่า Workers Paid $5) เพื่อกัน cold start ของ LINE webhook

2. **แนวทาง B (ไม่เลือกในรอบนี้) — เขียน Backend ใหม่ทั้งหมดเป็น TypeScript บน Cloudflare Workers Native (Hono + Hyperdrive + Queues + Workflows + Durable Objects WS):**
   - **ข้อดี:** ค่า infra ต่ำสุด (~$5–$8/เดือน), cold start <5ms, ไม่มี Docker container ให้ดูแล
   - **เหตุผลที่ไม่เลือก:** ต้องเขียนโค้ด 312 ไฟล์ (~53,989 บรรทัด) และเทสต์ 3,371 ข้อใหม่หมด (รวม 19 Jobs, `smalot/pdfparser`, RAG/pgvector, Auto Account Delivery, Follow-up, LINE/FB/Telegram) ใช้เวลา 2–4+ เดือน เสี่ยง regression สูงมากกับลูกค้าจริง และ Hyperdrive transaction pooling ไม่รองรับ `prepare: false`, `LISTEN/NOTIFY`, advisory locks; นอกจากนี้ถ้าต้องการค่อยๆ ย้ายบาง endpoint เป็น Workers Native ก็ทำแบบ Strangler Fig หลังย้ายออกจาก Railway เสร็จแล้วได้

3. **แนวทาง C (ไม่เลือก) — Cloudflare Containers + Upstash Redis ภายนอก:**
   - **ข้อดี:** ไม่ต้องปรับโค้ดส่วนตรวจคิว Redis เลย
   - **เหตุผลที่ไม่เลือก:** เพิ่มผู้ให้บริการอีก 1 เจ้า + เพิ่มค่าใช้จ่ายอีก ~$10/เดือน (Fixed plan; PAYG ไม่เหมาะกับ `queue:work` polling ทุก 3 วิเพราะกิน ~864K+ commands/เดือนต่อ worker เกินฟรี 500K) ทั้งที่โค้ด `bot-fb` รองรับ `database` queue/cache/session อยู่แล้ว และปัจจุบันมีแค่ 2 บอทใช้งานจริง — แต่เก็บ Upstash Redis ไว้เป็นตัวเลือกสำรองได้หากอนาคตปริมาณคิวโตจน Neon รับไม่ไหว

### 3.2 ตารางเปรียบเทียบรายชิ้นและข้อจำกัดจริงจากเอกสาร Cloudflare

*(แหล่งอ้างอิง: `developers.cloudflare.com/containers/`, `developers.cloudflare.com/workers/`, `developers.cloudflare.com/workers/static-assets/`, `developers.cloudflare.com/queues/platform/limits/`, `developers.cloudflare.com/hyperdrive/`, `developers.cloudflare.com/r2/pricing/` — ตรวจ ณ ธ.ค. 2026)*

| ชิ้นระบบ | ทางเลือก A: Containers + Workers (แนะนำ) | ทางเลือก B: Workers Native (TS Rewrite) | ข้อจำกัดจริงจากเอกสาร Cloudflare |
|---|---|---|---|
| **Frontend** (`www.botjao.com`) | **Workers with Static Assets** (`not_found_handling: "single-page-application"`) + Worker handler สำหรับ `/health` | เหมือนทางเลือก A | Static asset + SPA fallback **ฟรี ไม่จำกัด bandwidth**; จำกัด 25 MiB/ไฟล์, 100,000 ไฟล์ (Paid); เฉพาะ path ใน `run_worker_first` (`/health`) ที่นับเป็น Worker request |
| **Backend PHP/Laravel** (`api.botjao.com`) | **Cloudflare Containers (GA)** รัน PHP 8.4 + nginx + php-fpm ใน `basic` (1/4 vCPU, 1 GiB RAM, 4 GB Disk) + Worker/DO proxy | เขียนใหม่เป็น TS/Hono บน Workers + **Hyperdrive** ต่อ Neon | **Containers:** Cold start ~1–3 วิ (+ PHP-FPM boot) ซึ่งช้ากว่า LINE webhook cut-off (~1.8 วิ) → **ต้องเปิด Always-Warm**; Outbound TCP ต่อ Neon 5432 ได้ตรง (full Linux container) แต่ต้องมี retry + Neon pooler; Disk เป็น ephemeral. **Workers + Hyperdrive:** CPU สูงสุด 5 นาที (Paid), RAM 128 MB/isolate; Hyperdrive ฟรีใน Workers Paid (100 configs, 1,500 conn/config) แต่ transaction pooling ไม่รองรับ `prepare: false`, `LISTEN/NOTIFY`, advisory locks |
| **Queue Workers** (`llm` 160s, `fast`) | รันใน Container (supervisord 2 workers บน `database` queue; แยก Container `basic` เพิ่มได้เมื่อโหลดโต) | **Cloudflare Queues** + **Workflows** | **Containers:** รัน PHP job ยาว 150–160 วิ ได้ไม่ติดเพดาน CPU isolate; เมื่อ Cloudflare recycle/deploy จะส่ง `SIGTERM` ให้ graceful shutdown. **Queues:** msg ≤128 KB, consumer wall-clock ≤15 นาที, CPU ≤5 นาที, retention 14 วัน; แต่รัน PHP job เดิมไม่ได้ต้องเขียนใหม่ |
| **Scheduler** (16 งานใน `console.php`) | คง CLI `scheduler` ใน `supervisord` ของ Container (ควบคุมด้วย flag `ENABLE_SCHEDULER`, default `false`) + **Cloudflare Cron Trigger** (`* * * * *`) ยิง `GET /up` เพื่อ keep-warm/ปลุก Container | Cloudflare Cron Triggers ยิง Worker/Workflows โดยตรง | Container จะ sleep หาก DO idle (`sleepAfter`/`setInactivityTimeout`); การใช้ Cron ทุก 1 นาที ping `GET /up` ช่วยรักษา Container ให้ตื่นเสมอ ขณะที่ CLI `scheduler` รันงานยาว (เช่น `delivery:reconcile` สูงสุด ~90 วิ) ได้โดยไม่ติด PHP-FPM 30s timeout และไม่เพิ่ม HTTP attack surface (mutex lock ยังใช้ `Schedule::useCache('database')` ใน Neon เดิม) |
| **WebSocket (Reverb)** (`ws.botjao.com`) | **Cloudflare Container `lite`** (`1/16 vCPU`, `256 MiB RAM`, `2 GB Disk`) ผ่าน DO WebSocket + HTTP proxy | **Durable Objects WebSocket Hibernation** | **Containers:** รองรับ WebSocket upgrade proxy ผ่าน DO เต็มรูปแบบ ใช้ร่วมกับ `laravel-echo` + `pusher-js` + `RealtimeHealthProbe` เดิมได้ทันทีโดยไม่แก้โปรโตคอล; ถ้า Container restart ชั่วคราว `frontend/src/lib/echo.ts` มี auto-reconnect + refetch (`echo:reconnected`) อยู่แล้ว |
| **Redis** (คิว, cache, throttle) | **ตัดออก ใช้ Neon Postgres (`database` driver)** (`QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`) *(สำรอง: Upstash Redis)* | Queues + KV + Durable Objects | Cloudflare ไม่มี managed Redis; Workers KV เป็น eventual consistency จึงไม่เหมาะเป็น queue/lock; โค้ด `bot-fb` รองรับ `database` queue/cache/session อยู่แล้ว แก้จุดย่อย 2 จุด (`QueueRouter` + `CheckRealtimeHealth`) เพื่อตัดการ probe Redis เปล่าๆ และตัด 4 query ซ้ำซ้อนเมื่อใช้ `database` queue |
| **File Storage** (KB docs, media, avatars) | **Cloudflare R2** (`FILESYSTEM_DISK=r2`, custom domain `cdn.botjao.com`) | Cloudflare R2 (native binding) | Egress จาก R2 ไป internet **$0**; แต่ Container disk เป็น ephemeral จึง**ห้าม**ใช้ `FILESYSTEM_DISK=local`; Egress จาก Container ไป R2 นับในโควต้า egress ของ Container (APAC/Everywhere Else รวมฟรี 500 GB/เดือน) |

---

## 4. สถาปัตยกรรมที่แนะนำ (แนวทาง A)

```mermaid
flowchart TB
    subgraph Clients["ผู้ใช้และ Webhook ภายนอก"]
        Browser["Admin Web Browser<br/>www.botjao.com"]
        Webhooks["LINE / Facebook / Telegram<br/>Webhooks -> api.botjao.com"]
    end

    subgraph CF["Cloudflare (Workers Paid Plan)"]
        DNS["Cloudflare DNS (ใช้งานอยู่แล้ว)<br/>www / api / ws / cdn .botjao.com"]

        FE["Worker: bot-fb-frontend<br/>Static Assets (React SPA) + /health"]

        BEW["Worker: bot-fb-backend<br/>HTTP Router + Cron Trigger (* * * * *)"]
        BEDO["Durable Object: BackendContainer<br/>Instance: basic (0.25 vCPU / 1 GiB RAM)<br/>nginx + php-fpm + scheduler + queue-worker (llm, fast)"]

        WSW["Worker: bot-fb-reverb<br/>WS & HTTP Proxy"]
        WSDO["Durable Object: ReverbContainer<br/>Instance: lite (0.0625 vCPU / 256 MiB RAM)<br/>php artisan reverb:start"]

        R2["Cloudflare R2<br/>Media / KB Docs (cdn.botjao.com)"]
    end

    subgraph External["บริการภายนอก (คงเดิม)"]
        NeonMain["Neon Postgres (หลัก)<br/>Data + pgvector + jobs + cache + sessions"]
        NeonStock["Neon Postgres (mhha_acc_db)<br/>Stock บัญชีโฆษณา"]
        AI["OpenRouter / LINE / Meta / Telegram APIs"]
    end

    Browser --> DNS
    Webhooks --> DNS
    DNS --> FE
    DNS --> BEW
    DNS --> WSW
    DNS --> R2

    BEW --> BEDO
    WSW --> WSDO
    BEDO -->|Broadcast HTTP| WSW
    BEDO -->|Outbound TCP TLS| NeonMain
    BEDO -->|Outbound TCP TLS| NeonStock
    BEDO -->|S3 API| R2
    BEDO -->|HTTPS| AI
```

### 4.1 การปรับแต่งทางเทคนิคที่จำเป็นในแนวทาง A
1. **จูน Memory ของ `BackendContainer` ให้ปลอดภัยใน 1 GiB RAM (`basic`):**
   - `cloudflare/backend/php-fpm.conf`: ลด `pm.max_children` จาก `15` → `8`, `pm.start_servers` จาก `4` → `2`, `pm.min_spare_servers` → `1`, `pm.max_spare_servers` → `3`
   - `cloudflare/backend/opcache.ini`: ลด `opcache.memory_consumption` จาก `128` → `64`
   - `cloudflare/backend/supervisord.conf.tpl`: เหลือ 5 โปรเซส (`nginx`, `php-fpm`, `scheduler`, `queue-worker-llm` คิว `llm,webhooks,default`, `queue-worker-fast` คิว `webhooks,default,low` โดยทั้ง 2 worker อ่าน `database` queue และตัด `queue-worker-db` ตัวที่ 3 ที่ซ้ำซ้อนออก) — โดย `scheduler` และ 2 queue workers คุมการเปิด/ปิดผ่าน `autostart` จาก env (`ENABLE_SCHEDULER`, `ENABLE_QUEUE_WORKERS`, default `false`)
   - *แผนรองรับถ้าทดสอบโหลด/embedding แล้ว RAM แตะ >80%:* แยก `queue-worker-llm` ออกเป็น Container `basic` ตัวที่ 2 (+~$7.5/เดือน ยังถูกกว่าขยับไป `standard-1` 4 GiB ที่ ~$27.5/เดือน) **หมายเหตุ:** `RealtimeHealthSnapshotStore` เก็บไฟล์ `storage/framework/health/realtime-snapshot.json` บนดิสก์ภายใน container ดังนั้น `scheduler` (หรืออย่างน้อย `health:check-realtime`) ต้องอยู่บน HTTP API container เดียวกัน (หรือย้าย snapshot ไปเก็บใน DB/cache หากอนาคตขยาย API มากกว่า 1 instance)
2. **Always-Warm & Keep-Alive Cron Trigger (ไม่เพิ่ม HTTP endpoint ใหม่):**
   - Worker `bot-fb-backend` ตั้ง `triggers.crons = ["* * * * *"]`
   - ทุก 1 นาที `scheduled()` เรียก Durable Object `BackendContainer` ยิง `GET /up` เพื่อรีเซ็ต inactivity timer ของ Container (`sleepAfter = "10m"`) และปลุก Container กลับอัตโนมัติหากเกิด host recycle
   - งานตารางเวลาทั้ง 16 งานรันผ่าน CLI `[program:scheduler]` ใน supervisord เหมือนเดิม ทำให้ไม่ติด PHP-FPM 30s timeout (สำคัญสำหรับ `delivery:reconcile` ที่อาจใช้ถึง ~90 วิ) และไม่เพิ่ม internal HTTP attack surface
   - Durable Object `BackendContainer` และ `ReverbContainer` ต้องส่งต่อ secrets/vars จาก Worker (`this.env`) เข้า container ผ่าน `envVars` อย่างชัดเจน และเมื่อเปลี่ยนค่า flag/env ต้อง rollout/restart container ให้ supervisord และ `config:cache` โหลดค่าใหม่
3. **การตัด Redis แบบ Backward-Compatible 100% กับ Railway:**
   - ใน `backend/app/Support/QueueRouter.php`: เมื่อ `config('queue.default') === 'database'` ให้คืน `null` ทันทีโดยไม่เรียก `RedisHealthGate::isRedisUp()` *(ห้ามใช้ `!== 'redis'` เพื่อไม่ให้กระทบ unit tests ที่ใช้ `sync`)*
   - ใน `backend/app/Services/RedisFallbackSwitch.php` / `RedisFallbackMiddleware.php`: โค้ดเดิม short-circuit ข้ามการเช็ค Redis ให้อยู่แล้วเมื่อทั้ง `cache.default` และ `session.driver` ไม่ใช่ `redis`/`failover` — เพิ่ม regression test ยืนยันเท่านั้น ไม่ต้องแก้โค้ดส่วนนี้
   - ใน `backend/app/Console/Commands/CheckRealtimeHealth.php`: เมื่อ `$connection === 'database'` ให้ข้าม loop `Queue::connection($connection)->size($queue)` ที่ซ้ำซ้อน 4 รอบ แล้วคืนเฉพาะ `['database' => $database]` (คงเงื่อนไข `available_at <= now()->timestamp` เพื่อไม่นับ delayed jobs และไม่ให้ `HealthController::sumBacklog()` นับซ้ำ)
   - ไม่กระทบ Railway เลยเพราะ Railway ยังตั้ง `QUEUE_CONNECTION=redis` และ `CACHE_STORE=failover` ตามเดิม
4. **Frontend `/health` และ SSE Streaming:**
   - CI (`.github/workflows/ci.yml:108`) และ Smoke Test ยิง `GET https://www.botjao.com/health` คาดหวัง `HTTP 200 {"status":"ok"}` → Worker `bot-fb-frontend` ตั้ง `"assets": { "directory": "../../frontend/dist", "not_found_handling": "single-page-application", "run_worker_first": ["/health"] }` แล้วให้ `src/index.ts` ตอบ `/health` เป็น JSON `{"status":"ok"}`
   - Nginx ใน `cloudflare/backend` ต้องคงการปิด buffering สำหรับ SSE (`X-Accel-Buffering: no`) และทดสอบ Chat Emulator stream (`POST /api/bots/{botId}/flows/{flowId}/stream`) ผ่าน Worker → Container ว่าไม่ถูก buffer
5. **ความปลอดภัย Docker Build Context (`.dockerignore`):**
   - เนื่องจากในเครื่องพัฒนา/repo มีไฟล์ `backend/.env` อยู่จริงบนดิสก์และยังไม่มี `.dockerignore` → ต้องสร้าง `cloudflare/backend/Dockerfile.dockerignore` และ `cloudflare/reverb/Dockerfile.dockerignore` เพื่อกัน `**/.env`, `**/.env.*`, `.git`, `node_modules`, `backend/vendor`, `.worktrees` ไม่ให้หลุดเข้า image layer ที่อัปโหลดขึ้น Cloudflare Container Registry เด็ดขาด

---

## 5. ประมาณการค่าใช้จ่ายรายเดือน (USD)

*(แหล่งที่มาของราคา: Cloudflare Docs `developers.cloudflare.com/workers/platform/pricing/`, `developers.cloudflare.com/containers/pricing/`, `developers.cloudflare.com/r2/pricing/`; Railway Public Pricing `railway.com/pricing`; Upstash `upstash.com/pricing` — อ้างอิง ณ ธ.ค. 2026)*

### 5.1 ตารางประมาณการ Cloudflare (แนวทาง A: 24/7 Always-On = 730 ชม./เดือน)

| รายการ | สเปก / ปริมาณประมาณการ | วิธีคำนวณ (หลังหักโควต้าฟรีใน Workers Paid) | ประมาณการ/เดือน |
|---|---|---|---|
| **Workers Paid Plan (Base)** | รวม 10M req, 30M CPU ms, 400K DO GB-s, 375 vCPU-min, 25 GiB-hr RAM, 200 GB-hr Disk | ค่าสมาชิกรายเดือนคงที่ | **$5.00** |
| **Frontend (Workers Static Assets)** | React SPA + `/health` (~43K req/ด.) | Static + SPA fallback ฟรีไม่จำกัด; `/health` อยู่ในฟรี 10M req | **$0.00** |
| **Backend Container (`basic`)** | 1/4 vCPU, 1 GiB RAM, 4 GB Disk (730 ชม.) | RAM: `(730-25)×3600×$0.0000025 = $6.35`<br>Disk: `(2920-200)×3600×$0.00000007 = $0.69`<br>Active CPU (~5–10% avg): `$0.20–$0.90`<br>Egress (<500 GB APAC free): `$0.00` | **$7.25 – $7.95** |
| **Reverb Container (`lite`)** | 1/16 vCPU, 256 MiB RAM, 2 GB Disk (730 ชม.) | RAM: `0.25×730×3600×$0.0000025 = $1.64`<br>Disk: `2×730×3600×$0.00000007 = $0.37`<br>Active CPU: `$0.05–$0.20` | **$2.05 – $2.20** |
| **Durable Object Duration** | 2 singleton DOs (กรณี active ตลอด vs hibernate บ้าง) | 0.125 GB × 2 DO × 2.63M s = 657K GB-s → เกินฟรี 257K × $12.50/M = สูงสุด ~$3.21 | **$0.50 – $3.25** |
| **Cloudflare R2** | ~10–20 GB, ฟรี egress ไปอินเทอร์เน็ต | Standard $0.0185/GB-mo (ปรับราคาปี 2027) + ops เล็กน้อย | **$0.00 – $0.50** |
| **Neon Postgres (2 ก้อน)** | คงที่เดิม | ไม่รวมในบิล Cloudflare (เหมือนเดิม) | *(คงเดิม)* |
| **รวมประมาณการ Cloudflare (แนวทาง A)** | **1 Backend `basic` + 1 Reverb `lite`** | — | **~$15 – $19 / เดือน** |

**เทียบกับตัวเลือกอื่นและ Railway:**
- **ถ้าแยก Queue Worker Container (`basic`) เพิ่ม 1 ตัว (กรณี RAM ไม่พอ):** +~$7.50/เดือน → รวม **~$23 – $27 / เดือน**
- **ถ้าเพิ่ม Upstash Redis Fixed 250MB (แนวทาง C):** +$10/เดือน → รวม **~$25 – $29 / เดือน**
- **ถ้าเขียนใหม่เป็น Workers Native 100% (แนวทาง B):** **~$5 – $8 / เดือน** (แต่แลกด้วยเวลาพัฒนา 2–4+ เดือน + ความเสี่ยง rewrite)
- **เทียบ Railway ปัจจุบัน:** **ไม่ทราบยอดบิลจริงของ Railway ในโปรเจกต์นี้** (ไม่ได้เปิดดูบัญชี Railway ตามข้อห้าม) แต่จากเรตสาธารณะของ Railway (`railway.com/pricing`: Hobby $5 / Pro $20 + $20/vCPU-mo + $10/GB RAM-mo + $0.05/GB egress) สำหรับ 4 เซอร์วิสที่เปิด 24/7 (`backend`, `reverb`, `frontend`, `Redis`) มักอยู่ที่ราว **$15 – $40+/เดือน** ดังนั้นแนวทาง A มีค่าใช้จ่ายอยู่ในช่วงใกล้เคียงหรือประหยัดกว่า Railway พร้อมตัดปัญหา Redis และรวมทุกอย่างไว้บน Cloudflare ที่เดียว
- **หมายเหตุเรื่องโหลด Neon Postgres:** การย้าย 2 queue workers (`--sleep=3`) + `cache` + `sessions` จาก Redis มาใช้ Neon จะเพิ่ม query/WAL บน Neon มากขึ้นเมื่อเทียบกับ `queue-worker-db` เดิม (`--sleep=60`) จึงต้องเฝ้าดู Neon Compute Units, จำนวน connection และขนาดตาราง `cache` ช่วงทดสอบ staging และสัปดาห์แรกหลัง cutover

---

## 6. กลยุทธ์การ "แยกออกมา" และการทดสอบคู่ขนานโดยไม่ชนระบบเดิม

### 6.1 โครงสร้างโค้ดที่แยกขาดจาก Railway
ใช้ repo เดิม `JaoChai/bot-fb` แต่แยกไฟล์ infra ทั้งหมดของ Cloudflare ไว้ในโฟลเดอร์ใหม่ **`cloudflare/`** บน branch แยก (`feat/cloudflare-migration`):

- **ไม่แตะ** `backend/Dockerfile`, `backend/Dockerfile.reverb`, `frontend/railway.json`, `frontend/nixpacks.toml`, `frontend/Procfile`, `frontend/server.js` ของ Railway
- `frontend/railway.json` ตั้ง `watchPatterns: ["/frontend/**"]` และจาก deploy log ของ Railway `backend` ตั้ง `watchPatterns: ["/backend/**"]` (ใน Railway UI — ไม่มีไฟล์ `backend/railway.json` ใน repo) → การเพิ่ม/แก้ไฟล์ใน `cloudflare/` **ไม่กระตุ้น auto-deploy บน Railway** *(หมายเหตุ: เมื่อ merge Phase 1 ที่แก้ 2 ไฟล์ใน `backend/` เข้า `main` จะกระตุ้น Railway `backend` redeploy ซึ่งปลอดภัยเพราะ backward-compatible 100%)*
- เหตุผลที่**ไม่แยกเป็น repo ใหม่**: ป้องกันปัญหาโค้ด 2 repo แตกแถวระหว่างที่ยังมีการแก้บัก/ฟีเจอร์บน `main` ในช่วง parallel run

```text
bot-fb/
├── backend/                  # โค้ดเดิม (แก้เฉพาะ 2 จุด no-Redis compatibility แบบ backward-compatible)
├── frontend/                 # โค้ดเดิม (ไม่แตะ railway.json / server.js)
└── cloudflare/               # โครงสร้างใหม่ทั้งหมดของ Cloudflare (แยกขาดจาก Railway)
    ├── README.md
    ├── scripts/
    │   └── sanitize-staging-db.sql
    ├── frontend/
    │   ├── wrangler.jsonc    # Workers Static Assets + /health
    │   └── src/index.ts
    ├── backend/
    │   ├── Dockerfile        # Build จาก root repo (จูน php-fpm 1 GiB + safety flags)
    │   ├── Dockerfile.dockerignore  # กัน **/.env, .git, vendor, node_modules หลุดเข้า image
    │   ├── php-fpm.conf
    │   ├── opcache.ini
    │   ├── supervisord.conf.tpl
    │   ├── entrypoint.sh     # คุม ENABLE_SCHEDULER / ENABLE_QUEUE_WORKERS / RUN_MIGRATIONS_ON_BOOT
    │   ├── wrangler.jsonc    # Worker + BackendContainer (basic) + Cron (* * * * * keep-warm)
    │   └── src/index.ts
    └── reverb/
        ├── Dockerfile        # Build จาก root repo (reverb)
        ├── Dockerfile.dockerignore
        ├── wrangler.jsonc    # Worker + ReverbContainer (lite)
        └── src/index.ts
```

### 6.2 มาตรการป้องกัน 3 ชั้น (ไม่ให้ชน Railway บน DB เดียวกัน / ไม่ส่งข้อความถึงลูกค้าจริง)

| ระยะ | ฐานข้อมูลที่ใช้ | บอท / โดเมน | มาตรการป้องกัน (Defense-in-Depth) |
|---|---|---|---|
| **ระยะที่ 1: Parallel Staging (ทดสอบเต็มรูปแบบ)** | **Neon Branch** (`cf-staging`) แยกจาก production (copy-on-write) + ไม่ใส่ `MHHA_ACC_DATABASE_URL` จริง | โดเมนทดสอบ `cf-app` / `cf-api` / `cf-ws` `.botjao.com` + **บอททดสอบเท่านั้น** | 1) รัน `sanitize-staging-db.sql` บน branch `cf-staging` ทันทีเพื่อล้าง token/config และงานค้างครบทั้ง 6 ตาราง: `bots` (`channel_access_token`, `channel_secret`, `auto_delivery_enabled=false`), `flow_plugins` (`enabled=false` + ล้าง `access_token`/`chat_id` ใน `config` ของ `type='telegram'`), `bot_settings` (`follow_up_enabled=false`, `outage_recovery_enabled=false`), `user_settings` (`line_channel_access_token`, `line_channel_secret`, `easyslip_api_token`), `TRUNCATE jobs`, และปิดแถว pending ใน `account_deliveries` / `follow_up_approvals`<br>2) ใช้ R2 bucket/prefix แยก (`bot-fb-staging`)<br>3) ทดสอบครบทุกอย่าง (webhook, LLM 160s, SSE stream, scheduler, follow-up, Reverb, chat media upload → R2, KB embedding) ด้วย **โอกาส 0% ที่จะโดนลูกค้าจริงหรือกลุ่ม Telegram จริง** |
| **ระยะที่ 2: Pre-Cutover Smoke Test (ต่อ Production DB)** | Neon Production จริง (`DB_URL` + `MHHA_ACC_DATABASE_URL`) | โดเมนทดสอบ `pre-app` / `pre-api` / `pre-ws` `.botjao.com` (ยังไม่ชี้ webhook จริง) | **บังคับ Safety Flags 4 ตัวใน `cloudflare/backend/entrypoint.sh` (fail-closed default `false`):**<br>• `ENABLE_SCHEDULER=false` (ห้ามรัน scheduler)<br>• `ENABLE_QUEUE_WORKERS=false` (ห้ามดึงงานจากตาราง `jobs`)<br>• `RUN_MIGRATIONS_ON_BOOT=false` (ห้ามรัน migrate)<br>• `CACHE_PREFIX=botfb_cf_` (กันชน key ในตาราง `cache`)<br>ตรวจเฉพาะ read-only: `/api/health`, `/up`, admin login, เปิดดูห้องแชทจริง, ต่อ WebSocket `pre-ws` จริง *(หมายเหตุ: `/api/health/realtime` จะรายงาน `broadcasting.live: null` เป็นปกติเพราะปิด scheduler)* |
| **ระยะที่ 3: Cutover (สลับจริง)** | Neon Production จริง | สลับ DNS `www` / `api` / `ws` `.botjao.com` | ทำในช่วง traffic ต่ำสุด (**04:30–05:30 น. เวลาไทย** นอกช่วง follow-up 08:00–22:00 และพ้น cron ตี 2–4):<br>1) Build & deploy `bot-fb-frontend` (ชี้ `api.botjao.com`/`ws.botjao.com`) ไว้รอให้เสร็จก่อน + เช็คคิว Railway ว่าง (`depth=0`)<br>2) หยุด Railway `backend` ก่อน (ตัด scheduler/worker เดิมออกทันที)<br>3) อัปเดต production env (`APP_URL`, `CORS_ALLOWED_ORIGINS`, `SANCTUM_STATEFUL_DOMAINS`, `REVERB_HOST`, `REVERB_ALLOWED_ORIGINS=www.botjao.com`) + เปิด `ENABLE_SCHEDULER=true` & `ENABLE_QUEUE_WORKERS=true` และ **rollout/restart `BackendContainer` + `ReverbContainer`**<br>4) ลบ CNAME เดิมของ Railway แล้วผูก Cloudflare Custom Domains (`api` / `www` / `ws` `.botjao.com`) → webhook LINE/FB/TG วิ่งเข้า Cloudflare อัตโนมัติ |

---

## 7. ขั้นตอนการย้ายและแผนย้อนกลับ (ระดับสูง — รายละเอียดระดับ Task อยู่ใน Plan)

1. **Phase 0 — ตรวจความพร้อม & การตัดสินใจของเจ้านาย:** ยืนยันแผน Cloudflare Workers Paid, เช็ค env ปัจจุบัน (โดยเฉพาะ `FILESYSTEM_DISK=r2` และ stock DB IP allowlist), สร้าง Neon branch `cf-staging`
2. **Phase 1 — ปรับความเข้ากันได้โหมด no-Redis ใน `backend/`:** แก้แบบ backward-compatible (ไม่กระทบ Railway) + เพิ่ม unit/feature tests ผ่านครบ
3. **Phase 2 — สร้างโค้ดใน `cloudflare/` (Frontend + Backend + Reverb):** Dockerfile จูน RAM 1 GiB + safety flags + Wrangler configs + Cron keep-warm
4. **Phase 3 — Deploy & ทดสอบเต็มระบบบน Parallel Staging (Neon Branch):** ทดสอบ webhook latency (<1.8 วิ), LLM job ยาว, PDF upload, Reverb WS, scheduler 16 งาน, memory footprint, และ container restart recovery
5. **Phase 4 — Pre-Cutover Smoke Test กับ Production DB (Read-Only / Flags OFF):** ยืนยันการเชื่อมต่อ Neon จริง + R2 จริง + Auth + WS
6. **Phase 5 — Cutover สลับ DNS/Webhook จริง:** ดำเนินการช่วง 04:30–05:30 น. เวลาไทย พร้อมตรวจสอบครบ 5 จุด + เฝ้าดูรอบ follow-up แรกตอน 08:00–09:00 น.
7. **Phase 6 — Standby & Decommission Railway:** เก็บ Railway แบบ stopped ไว้ 7–14 วันเพื่อเป็นตาข่ายย้อนกลับ เมื่อนิ่งครบกำหนดและเจ้านายอนุมัติจึงลบโปรเจกต์ Railway และไฟล์ config ของ Railway

### แผนย้อนกลับ (Rollback Plan — เป้าหมาย < 3 นาที)
เงื่อนไขความสำเร็จ: **ไม่ลบ Railway และไม่แก้ schema แบบ breaking ระหว่างช่วง 7–14 วันหลังสลับ**
1. ตั้ง `ENABLE_SCHEDULER=false` และ `ENABLE_QUEUE_WORKERS=false` บน Cloudflare `bot-fb-backend` และ **บังคับ restart/rollout `BackendContainer`** จนยืนยันจาก log ว่า supervisord หยุด scheduler และ queue workers แล้วจริง (กันซ้อนกับ Railway)
2. ถอด Cloudflare Workers Custom Domains (`api.botjao.com`, `www.botjao.com`, `ws.botjao.com`) แล้วคืน DNS ตามค่าจริงที่บันทึกไว้ก่อน cutover (`api.botjao.com` → Railway CNAME `k4c57o94.up.railway.app` proxied **true**, `www.botjao.com` → Railway CNAME `8z84b99q.up.railway.app` proxied **false**) — `ws.botjao.com` ไม่เคยมี record ในโซนเดิม จึงต้องลบทิ้ง ไม่ใช่คืนค่า — และเช็คว่า Railway `reverb` (`reverb-production-7ec8.up.railway.app`) ยังรันอยู่ก่อนสตาร์ท Railway `backend` (frontend bundle ของ Railway ชี้ WS ตรงที่นี่)
3. สตาร์ท Railway `backend` (และเช็ค `reverb`, `frontend`, `Redis`)
4. ตรวจ `GET https://api.botjao.com/api/health`, `/api/health/realtime`, `https://www.botjao.com/health` ให้กลับมา `HTTP 200` ครบ
5. ข้อมูลทั้งหมดยังอยู่ใน Neon Postgres เดียวกัน จึงไม่สูญหาย (อาจต้องตรวจ job ค้างในตาราง `jobs` ซึ่ง `queue-worker-db` บน Railway จะช่วยเก็บงานให้ต่ออัตโนมัติ)

---

## 8. สิ่งที่ต้องให้เจ้านายตัดสินหรือให้สิทธิ์ (ผ่าน PM)

1. **ยืนยันความหมายของ "เปลี่ยน stack":** ค่าตั้งต้นที่ออกแบบไว้คือ **คงโค้ด Laravel + React เดิม แล้วย้ายทั้งหมดไปรันบน Cloudflare (Containers + Workers Static Assets + R2)** เพื่อเลิกใช้ Railway ได้เร็วใน 2–3 สัปดาห์ (ถ้าเจ้านายหมายถึงอยากเขียน backend ใหม่เป็น TypeScript ทั้งหมดแทน PHP จะเป็นโปรเจกต์ขนาดใหญ่ 2–4+ เดือน — แนะนำให้ทำเป็นเฟสแยกทีหลัง)
2. **สิทธิ์และแพ็กเกจ Cloudflare:** ยืนยันว่าบัญชี Cloudflare ที่ถือโดเมน `botjao.com` เปิด **Workers Paid plan ($5/เดือน)** แล้วหรือยัง (จำเป็นสำหรับ Cloudflare Containers) และอนุมัติงบประมาณประมาณ **$15–$19/เดือน**
3. **การตัด Redis:** ยืนยันการเลิกใช้ Redis แล้วย้าย queue/cache/session ไปใช้ Neon Postgres (`database` driver) ที่มีอยู่ในโค้ดแล้ว (ประหยัด ~$10/เดือน และตัดปัญหา Redis ล่ม)
4. **บอททดสอบสำหรับ Staging:** ยืนยันว่าจะใช้ LINE OA / Telegram Bot ทดสอบตัวไหนสำหรับทดสอบคู่ขนานบน Neon Branch
5. **ช่วงเวลาสลับระบบ (Cutover Window):** อนุมัติช่วง **04:30–05:30 น. เวลาไทย** (downtime สั้น ~1–2 นาที) เมื่อถึงวันสลับจริง

---

## 9. สิ่งที่ยังตรวจไม่ได้ในขั้นออกแบบนี้ (ต้องเช็คก่อน Phase 3–5)

- **บิลจริงและปริมาณการใช้ทรัพยากรปัจจุบันบน Railway** (CPU/RAM peak จริงของ `backend` และ `reverb`) — ไม่ได้เข้าดูบัญชี Railway ตามข้อห้าม
- **ค่า `FILESYSTEM_DISK` จริงบน Railway** ว่าตอนนี้ใช้ `r2` แล้ว 100% หรือยังมีไฟล์เก่าเก็บบน local disk ของ container (ถ้ายังมี ต้องย้ายขึ้น R2 ก่อนสลับ)
- **ค่า `REVERB_HOST` จริงบน Railway** และ DNS record ปัจจุบันทั้งหมดในโซน `botjao.com` (เช่น `cdn.botjao.com`, `ws.botjao.com` มีอยู่แล้วหรือยัง)
- **แพ็กเกจ Neon Postgres ปัจจุบัน** (รองรับการสร้าง Branch กี่สาขา, มี IP allowlist บน `mhha_acc_db` หรือบริการอื่นเช่น EasySlip ที่ล็อก IP Railway ไว้หรือไม่)
- **Cloudflare Account ID / โควต้า Containers** ในบัญชีจริงของเจ้านาย
