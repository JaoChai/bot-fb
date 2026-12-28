# Debugging Guide

คู่มือการแก้ไขปัญหาและ debug สำหรับโปรเจกต์ BotFacebook

## Debug Workflow

```
1. Reproduce ปัญหา
2. Check Logs (Sentry, Cloudflare Observability `cf o11y`, Browser)
3. Search Memory (/mem-search)
4. Isolate the Issue
5. Fix & Test
6. Verify in Production
```

---

## Monitoring Services

### Sentry (Error Tracking)
**URL:** [https://sentry.io/...]

**ใช้เมื่อ:**
- Production errors
- Exception stack traces
- Performance issues

**วิธีดู:**
```bash
# CLI (if configured)
sentry-cli issues list

# Or via web dashboard
```

**Key Metrics:**
- Error count
- Affected users
- Error rate trend
- Performance transactions

---

### Cloudflare Workers & Containers (Deployment & Logs)
**Runbook:** [cloudflare/README.md](../cloudflare/README.md)

**ใช้เมื่อ:**
- Deployment / rollout failures (`bot-fb-backend`, `bot-fb-frontend`)
- Application, queue worker, scheduler, and Reverb logs
- Container health and region checks (`ENAM`, `tiers: [1, 2]`)

**วิธีดู (รันจาก root ของ repo):**
```bash
# Check running container instance & query Cloudflare Observability logs (short time windows)
(
  cd cloudflare/backend && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live && \
  npx cf o11y telemetry query --help
)

# Live health endpoints
curl -sS https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime
```

---

### Neon (Database)
**URL:** [https://neon.tech/...]

**ใช้เมื่อ:**
- Slow queries
- Connection issues
- Database errors

**Key Metrics:**
- Query duration
- Connection count
- Storage usage
- CPU usage

---

## Laravel Backend Debugging

### Enable Debug Mode (Local Only!)
```env
# .env
APP_DEBUG=true  # ⚠️ LOCAL ONLY!
APP_ENV=local
```

### Laravel Log
```bash
# Watch logs
tail -f storage/logs/laravel.log

# Search logs
grep "error" storage/logs/laravel.log
```

### Debug SQL Queries
```php
// Enable query log
DB::enableQueryLog();

// Your code here
$bots = Bot::with('conversations')->get();

// Get queries
$queries = DB::getQueryLog();
foreach ($queries as $query) {
    dump($query);
}

// Or log to file
Log::info('Queries', ['queries' => DB::getQueryLog()]);
```

### Laravel Debugbar (Local)
```bash
# Install
composer require barryvdh/laravel-debugbar --dev

# Auto-enabled in local
```

**Features:**
- SQL queries
- Timeline
- Memory usage
- Route info

---

## React Frontend Debugging

### React DevTools
```bash
# Install extension
# Chrome: React Developer Tools
# Firefox: React Developer Tools
```

**Features:**
- Component tree
- Props & state inspection
- Profiler

### Console Debugging
```typescript
// Debug renders
useEffect(() => {
  console.log('Component rendered', { props, state });
}, [props, state]);

// Debug API calls
axios.interceptors.request.use(request => {
  console.log('API Request:', request);
  return request;
});

axios.interceptors.response.use(response => {
  console.log('API Response:', response);
  return response;
});
```

### React Query Devtools
```typescript
// Add to main.tsx
import { ReactQueryDevtools } from '@tanstack/react-query-devtools';

function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <YourApp />
      <ReactQueryDevtools initialIsOpen={false} />
    </QueryClientProvider>
  );
}
```

**Features:**
- Query cache inspection
- Mutation status
- Invalidation tracking

---

## API Debugging

### Test with curl
```bash
# GET request
curl -X GET https://api.botjao.com/api/v1/bots \
  -H "Authorization: Bearer $TOKEN"

# POST request
curl -X POST https://api.botjao.com/api/v1/bots \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"name":"Test Bot","channel_type":"line"}'

# Debug headers
curl -v https://api.botjao.com/api/v1/bots
```

### Test with Postman/Insomnia
1. Import API collection
2. Set environment variables
3. Test endpoints
4. Check response

---

## Database Debugging

### Slow Queries
```sql
-- Find slow queries (Neon Dashboard)
-- Or enable slow query log

-- Laravel
DB::listen(function ($query) {
    if ($query->time > 100) { // 100ms
        Log::warning('Slow query', [
            'sql' => $query->sql,
            'bindings' => $query->bindings,
            'time' => $query->time,
        ]);
    }
});
```

### Query Profiling
```sql
-- PostgreSQL
EXPLAIN ANALYZE
SELECT * FROM bots WHERE user_id = 1;

-- Check indexes
SELECT * FROM pg_indexes WHERE tablename = 'bots';
```

### Connection Issues
```bash
# Test connection
php artisan tinker
>>> DB::connection()->getPdo();

# Or
psql "postgresql://user:pass@host/db?sslmode=require"
```

---

## WebSocket Debugging

### Check Connection
```typescript
// Browser console
Echo.connector.pusher.connection.bind('state_change', (states) => {
  console.log('Connection state changed:', states);
});

Echo.connector.pusher.connection.bind('error', (err) => {
  console.error('Connection error:', err);
});
```

### Debug Broadcast
```php
// Laravel
Log::info('Broadcasting event', [
    'event' => MessageSent::class,
    'channel' => 'conversation.' . $conversationId,
    'data' => $message,
]);

// Check if event was dispatched
broadcast(new MessageSent($message));
```

### Reverb Logs
```bash
# Reverb listens on 0.0.0.0:8081 inside bot-fb-backend (Worker forwards ws.botjao.com to :8081; in-container app broadcasts to 127.0.0.1:8081) — check realtime health & cf o11y logs (from repo root; runnable query in .claude/skills/deployment/rules/cf-003-log-analysis.md)
curl -sS https://api.botjao.com/api/health/realtime
(cd cloudflare/backend && npx cf o11y telemetry query --help)
```

---

## Common Issues & Solutions

### 1. API Returns 500 Error

**Check:**
```bash
# 1. Laravel logs
tail -f storage/logs/laravel.log

# 2. Sentry
# Go to Sentry dashboard

# 3. Cloudflare Observability logs (`cf o11y`, from repo root — full query syntax in .claude/skills/deployment/rules/cf-003-log-analysis.md)
(cd cloudflare/backend && npx cf o11y telemetry query --help)
```

**Common Causes:**
- Database connection failed
- Missing environment variable
- PHP syntax error
- Unhandled exception

---

### 2. Page Not Loading / White Screen

**Check:**
```bash
# 1. Browser console
# F12 → Console tab

# 2. Network tab
# Check failed requests

# 3. Build logs
npm run build
```

**Common Causes:**
- JavaScript error
- Missing route
- Failed API call
- CORS issue

---

### 3. WebSocket Not Connecting

**Check:**
```typescript
// 1. Connection status
console.log(Echo.connector.pusher.connection.state);

// 2. Test connection
Echo.connector.pusher.connection.connect();

// 3. Check config
console.log(import.meta.env.VITE_REVERB_APP_KEY);
```

**Common Causes:**
- Wrong Reverb credentials
- CORS misconfigured
- Network firewall
- Reverb service down

---

### 4. Database Query Slow

**Check:**
```php
// Enable query log
DB::enableQueryLog();

// Your slow code
$bots = Bot::all();
foreach ($bots as $bot) {
    echo $bot->user->name; // N+1!
}

// Check queries
dd(DB::getQueryLog());
```

**Common Causes:**
- N+1 query problem
- Missing index
- Large dataset
- Complex join

---

## Performance Debugging

### Backend Profiling
```php
// Measure execution time
$start = microtime(true);

// Your code
$result = $this->heavyOperation();

$duration = microtime(true) - $start;
Log::info('Operation took ' . $duration . 's');
```

### Frontend Profiling
```typescript
// React Profiler
import { Profiler } from 'react';

function onRenderCallback(
  id, phase, actualDuration, baseDuration, startTime, commitTime
) {
  console.log(`${id} took ${actualDuration}ms`);
}

<Profiler id="Dashboard" onRender={onRenderCallback}>
  <Dashboard />
</Profiler>
```

### API Latency
```bash
# Measure API response time
time curl https://api.botjao.com/api/v1/bots
```

---

## Memory Leaks

### Backend
```php
// Check memory usage
Log::info('Memory usage', [
    'current' => memory_get_usage(true) / 1024 / 1024 . 'MB',
    'peak' => memory_get_peak_usage(true) / 1024 / 1024 . 'MB',
]);

// Or in code
if (memory_get_usage(true) > 100 * 1024 * 1024) { // 100MB
    Log::warning('High memory usage!');
}
```

### Frontend
```typescript
// Chrome DevTools → Memory → Take Heap Snapshot

// Or use Performance tab
// Start recording → Interact → Stop → Analyze
```

---

## Agent Sets for Debugging

| Problem | Set | Command |
|---------|-----|---------|
| Production error | deployment | "debug production error" |
| Slow API | performance | "API endpoint ช้า" |
| WebSocket issue | webhook-debug | "WebSocket ไม่ทำงาน" |
| Database slow | database | "query ช้า" |
| Search ไม่เจอ | rag-debug | "semantic search ไม่เจอ" |

---

## กฎ 3 รอบ (Stop & Reassess Rule)

> **ถ้าแก้ไม่สำเร็จภายใน 3 รอบ → หยุด ถอยกลับ วิเคราะห์ใหม่**

| รอบ | สถานะ | Action |
|-----|-------|--------|
| 1 | ไม่สำเร็จ | ปกติ ลองต่อ |
| 2 | ไม่สำเร็จ | ทบทวน approach |
| 3 | ไม่สำเร็จ | **หยุด!** root cause อาจผิด |

### เมื่อถึงรอบที่ 3:
1. หยุดแก้ทันที
2. ถอยกลับมาวิเคราะห์ใหม่ตั้งแต่ต้น
3. ตั้งคำถาม: "สมมติฐานของเราถูกต้องไหม?"
4. ดู [Common False Assumptions](gotchas.md#common-false-assumptions-debugging-traps)
5. หา root cause ใหม่แล้วค่อยแก้

---

## Debugging Checklist

### ก่อนเริ่มแก้ Bug (Verify First!):

- [ ] **ตรวจว่า code ถูกใช้งานจริงหรือไม่** (`grep -r "ComponentName" src/`)
- [ ] ดู production bundle/logs ว่า code อยู่จริง
- [ ] ตรวจ import statements ว่าถูก import
- [ ] Reproduce ปัญหาได้ไหม?

### ระหว่างแก้ Bug:

- [ ] Check error logs (Sentry, Cloudflare `cf o11y`)
- [ ] Search memory (`/mem-search "bug description"`)
- [ ] Isolate the issue (minimal reproduction)
- [ ] Check recent changes (git log)
- [ ] **นับรอบการแก้ - ถ้าถึง 3 รอบให้หยุด!**

### หลังแก้ Bug:

- [ ] Test in different environment
- [ ] Fix & verify
- [ ] Add test to prevent regression

---

## Tools Reference

### Laravel
```bash
php artisan tinker          # REPL
php artisan route:list      # List routes
php artisan queue:work      # Process queue jobs
php artisan cache:clear     # Clear cache
php artisan config:clear    # Clear config cache
```

### Database
```bash
php artisan db:show         # Show database info
php artisan db:table users  # Show table structure
php artisan migrate:status  # Migration status
```

### Git
```bash
git log --oneline -10       # Recent commits
git diff HEAD~1             # Last change
git blame file.php          # Who changed what
```

---

## Remote Debugging

### Inspecting Production on Cloudflare Containers
Cloudflare Containers support SSH (`cf containers ssh <id>`). `cloudflare/backend/cloudflare.config.ts` does not set `ssh.enabled`; Cloudflare's [SSH guide](https://developers.cloudflare.com/containers/guides/ssh/) documents `ssh.enabled: true` as the default, while actual access depends on account permissions, SSH keys, and scheduling policy (the live container's SSH status is not verified here). Using SSH against production or changing SSH settings requires explicit owner approval. Diagnose production with read-only tools:
```bash
# Health & queue snapshot
curl -sS https://api.botjao.com/api/health
curl -sS https://api.botjao.com/api/health/realtime

# Worker deployments & container status (from repo root)
(
  cd cloudflare/backend && \
  npx cf workers deployments list -m live --worker bot-fb-backend && \
  npx cf containers applications instances list --application-id <BACKEND_APP_ID> -m live
)
```
For database inspection, use read-only SQL on Neon (never run migrations or writes without explicit owner approval).

---

## Best Practices

### 1. Always Check Logs First
```
Sentry → Cloudflare (`cf o11y`) → Browser Console
```

### 2. Reproduce Locally
```
Can't fix what you can't reproduce
```

### 3. Isolate the Issue
```
Binary search: disable half → test → repeat
```

### 4. Search Memory
```
/mem-search "similar bug description"
```

### 5. Use Appropriate Agent Set
```
Don't debug manually when agent can help
```

---

## Resources

- [Laravel Debugging Docs](https://laravel.com/docs/logging)
- [React DevTools Guide](https://react.dev/learn/react-developer-tools)
- [Chrome DevTools](https://developer.chrome.com/docs/devtools/)
