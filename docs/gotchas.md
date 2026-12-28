# Gotchas & Known Issues

รวมปัญหาที่พบบ่อยและวิธีแก้ไข

## Laravel Backend

### config() Returns null Despite Default Value

**Problem:**
```php
config('app.name', 'Default')  // Returns null แทน 'Default'
```

**Solution:**
```php
config('app.name') ?? 'Default'  // ✅ Works
```

**Why:** Laravel's `config()` ไม่ใช่ null coalescing ถ้า key ไม่มีใน config file จะ return null ทันที ไม่สน default parameter

**Reference:** [Issue #...](#)

---

### API Response Wrapped in {data:X}

**Problem:**
```typescript
// Frontend expects:
{ id: 1, name: 'Bot' }

// But gets:
{ data: { id: 1, name: 'Bot' } }
```

**Solution:**
```typescript
// Always access response.data
const bot = response.data.data;  // Note: double .data

// Or use axios interceptor
axios.interceptors.response.use(
  response => response.data,  // Unwrap first layer
  error => Promise.reject(error)
);
```

**Why:** Laravel API Resource wrapper + Axios response wrapper = double nesting

---

### Frontend Static Assets & `_headers` Sync on Cloudflare

**Problem:**
```bash
# Deploying cloudflare/frontend without building frontend/dist or syncing _headers
```

**Solution (รันจาก root ของ repo):**
```bash
(cd frontend && npm run build)
# deploy:live runs npm run sync:headers && cf deploy -m live
(cd cloudflare/frontend && npm run deploy:live)
```

**Why:** `bot-fb-frontend` serves static SPA assets from `frontend/dist` (with `runWorkerFirst: ["/health"]` and synced `_headers`).

---

## Database

### N+1 Query Problem

**Problem:**
```php
$bots = Bot::all();
foreach ($bots as $bot) {
    echo $bot->user->name; // N queries!
}
```

**Solution:**
```php
$bots = Bot::with('user')->get();
foreach ($bots as $bot) {
    echo $bot->user->name; // Only 2 queries total
}
```

**Detection:**
- Use Laravel Debugbar (dev)
- Check Neon query logs
- Use `DB::enableQueryLog()`

---

### Migration Rollback Fails on SQLite

**Problem:**
```bash
php artisan migrate:rollback
# Error: no such table: ...
```

**Solution:**
```php
// In migration down()
public function down()
{
    // Check if SQLite
    if (DB::connection()->getDriverName() === 'sqlite') {
        // Handle SQLite-specific rollback
    }

    // Regular rollback
}
```

**Why:** SQLite ไม่ support ALTER TABLE บาง operations

**Reference:** backend/database/migrations/2025_12_31_130000_migrate_timestamps_utc_to_bangkok.php:XXX

---

### Race Condition in Customer Profile Creation

**Problem:**
- สร้าง customer profile ซ้ำเมื่อมี concurrent requests
- UniqueConstraintViolationException

**Solution:**
```php
DB::transaction(function () use ($userId) {
    // Use SELECT FOR UPDATE
    $profile = CustomerProfile::lockForUpdate()
        ->where('user_id', $userId)
        ->first();

    if (!$profile) {
        CustomerProfile::create(['user_id' => $userId]);
    }
});

// Or use firstOrCreate with DB lock
$profile = DB::transaction(function () use ($userId) {
    return CustomerProfile::firstOrCreate(['user_id' => $userId]);
});
```

**Reference:** PR #94

---

## React Frontend

### React Query Cache Not Updating

**Problem:**
```typescript
// Mutation success แต่ UI ไม่ update
mutate(data);
```

**Solution:**
```typescript
const mutation = useMutation({
  mutationFn: updateBot,
  onSuccess: () => {
    // Invalidate query
    queryClient.invalidateQueries({ queryKey: ['bots'] });

    // Or update cache directly
    queryClient.setQueryData(['bot', id], newData);
  },
});
```

**Why:** React Query ไม่รู้ว่า mutation เปลี่ยน data - ต้องบอกให้ invalidate

**Reference:** [react-query-expert skill](../CLAUDE.md#required-skills)

---

### Toggle Switch Not Working

**Problem:**
```typescript
<Toggle checked={isActive} onChange={handleToggle} />
// Clicking ไม่ทำงาน
```

**Solution:**
```typescript
// ต้อง update state ด้วย
const [isActive, setIsActive] = useState(false);

<Toggle
  checked={isActive}
  onChange={(checked) => {
    setIsActive(checked);
    // Call API
    updateBot({ is_active: checked });
  }}
/>
```

**Why:** Controlled component ต้องมี state management

---

## WebSocket / Real-time

### Message ไม่ Update Real-time

**Problem:**
```typescript
// ส่งข้อความแล้ว แต่ไม่เห็น update
```

**Solution:**
```typescript
// 1. ตรวจสอบ Echo connection
Echo.connector.pusher.connection.bind('connected', () => {
  console.log('Connected to Reverb');
});

// 2. ตรวจสอบ channel subscription
Echo.private(`conversation.${conversationId}`)
  .listen('MessageSent', (e) => {
    console.log('New message:', e.message);
    // Update UI
  });

// 3. ตรวจสอบ Laravel broadcast config
// config/broadcasting.php
```

**Debug:**
- ดู `/api/health/realtime` และ Cloudflare logs (`cf o11y`) สำหรับ Reverb (รันใน `bot-fb-backend` บน `:8081`)
- ตรวจสอบ WebSocket connection status
- ใช้ `/webhook-debug` skill

**Reference:** [/webhook-debug skill](skills.md)

---

## LINE Integration

### Webhook Not Receiving Messages

**Problem:**
- LINE webhook ไม่ส่ง messages มา
- 200 OK แต่ไม่มี data

**Solution:**
```php
// 1. Verify webhook signature
public function handleWebhook(Request $request)
{
    $signature = $request->header('X-Line-Signature');

    if (!$this->verifySignature($signature, $request->getContent())) {
        return response()->json(['error' => 'Invalid signature'], 401);
    }

    // Process webhook
}

// 2. Check webhook URL
// Must be HTTPS
// Must return 200 within 3 seconds

// 3. Test webhook locally with ngrok
ngrok http 8000
```

**Debug:**
- ใช้ LINE Messaging API Console
- ดู Cloudflare logs (`cf o11y`)
- ใช้ `/webhook-debug` skill

---

## Authentication

### JWT Token Expired Silently

**Problem:**
```typescript
// API calls fail with 401 แต่ไม่มี error message
```

**Solution:**
```typescript
// Add axios interceptor to handle token refresh
axios.interceptors.response.use(
  response => response,
  async error => {
    if (error.response?.status === 401) {
      // Try refresh token
      try {
        const { data } = await axios.post('/api/auth/refresh');
        localStorage.setItem('access_token', data.access_token);

        // Retry original request
        error.config.headers.Authorization = `Bearer ${data.access_token}`;
        return axios.request(error.config);
      } catch {
        // Refresh failed - redirect to login
        window.location.href = '/login';
      }
    }

    return Promise.reject(error);
  }
);
```

---

## Semantic Search

### Thai Search Not Finding Results

**Problem:**
```sql
-- Search "ขอบคุณ" แต่ไม่เจอ
```

**Solution:**
```php
// 1. Check tokenization
$tokens = $this->tokenizer->tokenize('ขอบคุณ');
// Should be: ['ขอบคุณ'] not ['ขอ', 'บ', 'คุณ']

// 2. Adjust similarity threshold
// Use 0.7 for Thai instead of 0.8
$results = DB::table('embeddings')
    ->where('similarity', '>=', 0.7)
    ->get();

// 3. Use hybrid search (semantic + keyword)
```

**Debug:**
- ใช้ `thai-nlp` skill
- ตรวจสอบ embedding quality
- ปรับ threshold

**Reference:** [skills guide](skills.md)

---

## Deployment

### Cloudflare Container Region & `CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL`

**Problem:**
- OpenRouter returns `403` (container placed in `APAC`) or Neon drops with `SQLSTATE[08006]` (container placed in `OC`/`WNAM`)
- Follow-up scan exits silently with `admin_url_missing`

**Solution:**
- Pin `constraints: { regions: ["ENAM"] }` in `cloudflare/backend/cloudflare.config.ts` and preserve `tiers: [1, 2]` on live
- Keep `CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL=https://www.botjao.com` declared in `cloudflare/backend/cloudflare.config.ts` (never delete it)

---

### Environment Variables Not Working on Cloudflare Container

**Problem:**
```bash
# แก้ var/secret แล้ว container ที่รันอยู่ยังได้ค่าเก่า หรือ var หายหลัง deploy
```

**Solution:**
```bash
# 1. Non-secret vars: declare every plain_text var in cloudflare/backend/cloudflare.config.ts
#    (cf sends keepVars: false, so omitted plain_text vars are removed on deploy)
# 2. Secrets: upload via stdin only from repository root (after owner approval):
#    (cd cloudflare/backend && printf '%s' "$VALUE" | npx cf workers secrets update <NAME> -m live --worker bot-fb-backend --type secret_text)
# 3. Rollout/restart container from repository root: (cd cloudflare/backend && npm run deploy:live) so entrypoint.sh runs php artisan config:cache
# 4. For Vite (frontend), use VITE_ prefix and rebuild frontend/dist before deploying
```

**Debug:**
- ดู Cloudflare logs (`cf o11y telemetry query` — ดูคำสั่งเต็มใน [cf-003-log-analysis.md](../.claude/skills/deployment/rules/cf-003-log-analysis.md)) และ [cloudflare/README.md](../cloudflare/README.md)
- ใช้ `/deployment` skill

---

## Testing

### Tests Fail on CI but Pass Locally

**Problem:**
```bash
# Local: ✅ Tests pass
# CI: ❌ Tests fail
```

**Solution:**
```yaml
# .github/workflows/ci.yml
env:
  DB_CONNECTION: sqlite
  DB_DATABASE: ':memory:'
  CACHE_DRIVER: array
  QUEUE_CONNECTION: sync
  SESSION_DRIVER: array
```

**Why:** CI environment ต่างจาก local (database, cache, etc.)

---

## Performance

## Common False Assumptions (Debugging Traps)

ข้อสมมติฐานที่มักผิดเมื่อ debug - ตรวจสอบให้แน่ใจก่อนแก้!

| คิดว่า... | จริงๆ คือ... | วิธีตรวจสอบ |
|----------|-------------|-------------|
| Cache ไม่ update | Code ไม่ได้ถูกใช้งาน | `grep -r "ComponentName" src/` |
| Deploy สำเร็จแล้ว | ใช้ cached build เก่า | ตรวจ commitHash ใน deployment |
| Component มีแล้ว | ไม่ได้ import/ใช้งาน | grep หา import statement |
| Type error เล็กน้อย | มี duplicate types 2 ชุด | ตรวจสอบ import paths ทั้งหมด |
| UI ไม่ render | Component ไม่ได้ถูกเรียกใช้ | ตรวจสอบ parent component |
| Bundle มี code | Code อยู่แต่ไม่ถูก execute | ตรวจสอบ conditional rendering |

### ตัวอย่างที่พบบ่อย

**Case: Component exists but not rendered**
```typescript
// ❌ มี StickerReplySection.tsx แต่ไม่ได้ใช้
// BotSettingsPage.tsx ใช้ inline code แทน

// ✅ วิธีตรวจสอบ
grep -r "StickerReplySection" frontend/src/
// ถ้าไม่เจอ import → component ไม่ได้ถูกใช้งาน
```

**Case: Deploy success but old code**
```bash
# ❌ Deploy Worker สำเร็จแต่ container ยังเป็นรุ่นเดิม หรือไม่ได้ build frontend/dist ใหม่

# ✅ วิธีตรวจสอบ (รันจาก root ของ repo)
(
  cd cloudflare/backend && \
  npx cf workers deployments list -m live --worker bot-fb-backend && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live
)
# ยืนยัน started_at ใหม่กว่าเวลา deploy และเช็ก boot log ใน cf o11y
```

---

## Quick Fixes Reference

| Problem | Quick Fix |
|---------|-----------|
| config() null | Use `??` operator |
| API double wrap | Access `response.data.data` |
| N+1 queries | Use `with()` eager loading |
| Thai search ไม่เจอ | Lower threshold to 0.7 |
| WebSocket ขาด | Check Reverb connection |
| Deploy ล้ม | Check devDependencies → dependencies |
| Tests fail CI | Set proper env vars |
| AI ช้า | Use model tiers + caching |
| Component not rendering | Check if imported/used | `grep -r "ComponentName"` |

---

## ไม่เจอปัญหา?

1. Search memory first: `/mem-search "คำอธิบายปัญหา"`
2. Check skills: [skills.md](skills.md)
3. Use debugging guide: [debugging.md](debugging.md)
4. Ask in project chat
