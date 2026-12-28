---
id: queue-003-worker-config
title: Queue Worker Configuration Issues
impact: HIGH
impactDescription: "Jobs not processed or processed incorrectly"
category: queue
tags: [queue, worker, configuration, supervisor]
relatedRules: [queue-001-failed-jobs, queue-002-job-timeout]
---

## Symptom

- Jobs stuck in queue not being processed
- Only some queues being processed
- Worker crashes repeatedly
- Jobs processed multiple times

## Root Cause

1. Worker not running
2. Wrong queue name specified
3. Memory limit too low
4. Worker not restarting after deploy
5. Multiple workers causing race conditions

## Diagnosis

### Quick Check

```bash
# Check if worker is running
ps aux | grep queue:work

# Check queue sizes
php artisan queue:monitor default,webhooks,broadcasts

# Check database queue status via live health endpoint (QUEUE_CONNECTION=database, not Redis)
curl -sS https://api.botjao.com/api/health/realtime
```

### Detailed Analysis

```bash
# Check Supervisor status
supervisorctl status

# View Supervisor logs
tail -f /var/log/supervisor/queue-worker.log

# Check Cloudflare container worker logs via `cf o11y telemetry query` (runnable syntax in ../../deployment/rules/cf-003-log-analysis.md)
```

## Solution

### Fix Steps

1. **Configure Supervisor**
```ini
; /etc/supervisor/conf.d/laravel-worker.conf
[program:laravel-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/html/artisan queue:work --sleep=3 --tries=3 --max-jobs=1000 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=2
redirect_stderr=true
stdout_logfile=/var/log/supervisor/queue-worker.log
stopwaitsecs=3600
```

2. **Production Supervisord (`cloudflare/backend/supervisord.conf.tpl`)**
```ini
[program:queue-worker-llm]
command=php /var/www/html/artisan queue:work --queue=llm,webhooks,default --sleep=3 --tries=3 --backoff=5 --max-jobs=1000 --max-time=3600 --timeout=160
user=www-data
environment=HOME="/tmp"
numprocs=1

[program:queue-worker-fast]
command=php /var/www/html/artisan queue:work --queue=webhooks,default,low --sleep=3 --tries=3 --backoff=5 --max-jobs=1000 --max-time=3600 --timeout=160
user=www-data
environment=HOME="/tmp"
numprocs=1
```

3. **Restart Workers After Deploy**
```bash
# Queue restart signal
php artisan queue:restart

# Or in deploy script
php artisan config:cache
php artisan queue:restart
```

### Code Example

```php
// Good: Queue configuration
// config/queue.php

return [
    'default' => env('QUEUE_CONNECTION', 'database'),

    'connections' => [
        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 360),
            'after_commit' => false,
        ],
    ],

    // Separate failed jobs table
    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'pgsql'),
        'table' => 'failed_jobs',
    ],
];

// Job with queue specification
class ProcessLINEWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public array $event)
    {
        // Specify queue
        $this->onQueue('webhooks');
    }
}

// Dispatch to specific queue
dispatch(new ProcessLINEWebhook($event))->onQueue('webhooks');
```

```bash
# Worker script with multiple queues (priority order)
#!/bin/bash
# worker.sh

# Live workers in cloudflare/backend/supervisord.conf.tpl (QUEUE_CONNECTION=database):
# queue-worker-llm:  php /var/www/html/artisan queue:work --queue=llm,webhooks,default --sleep=3 --tries=3 --backoff=5 --max-jobs=1000 --max-time=3600 --timeout=160
# queue-worker-fast: php /var/www/html/artisan queue:work --queue=webhooks,default,low --sleep=3 --tries=3 --backoff=5 --max-jobs=1000 --max-time=3600 --timeout=160
php artisan queue:work database \
    --queue=webhooks,default,low \
    --sleep=3 \
    --tries=3 \
    --max-jobs=1000 \
    --max-time=3600 \
    --memory=512
```

## Prevention

- Use Supervisor or systemd for worker management
- Monitor worker process health
- Set up alerts for queue depth
- Restart workers after deploys
- Use appropriate number of workers

## Debug Commands

```bash
# Check queue connection
php artisan tinker
>>> Queue::connection()->getConnectionName()

# Process single job
php artisan queue:work --once -v

# Check pending jobs (read-only SQL on database queue)
# SELECT queue, count(*) FROM jobs GROUP BY queue;

# Clear jobs from local/staging queue only (never run on prod without approval)
php artisan queue:clear database --queue=default

# Monitor multiple queues
php artisan queue:monitor default,webhooks,broadcasts --max=100
```

## Project-Specific Notes

**BotFacebook Context:**
- Live queues: `llm`, `webhooks`, `default`, `low` on `QUEUE_CONNECTION=database` (`DB_QUEUE_RETRY_AFTER=360`)
- Live workers run inside the singleton Cloudflare Container (`cloudflare/backend/supervisord.conf.tpl`): `queue-worker-llm` (`llm,webhooks,default`) and `queue-worker-fast` (`webhooks,default,low`), `numprocs=1` each
- Config in `backend/config/queue.php`
