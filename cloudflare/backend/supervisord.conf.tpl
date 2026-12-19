; Cloudflare backend container — supervisord template rendered by entrypoint.sh.
; Differs from the Railway image (backend/Dockerfile) in four ways:
;   1. autostart of background work is controlled by safety flags
;      (@SCHEDULER_AUTOSTART@ / @QUEUE_WORKERS_AUTOSTART@, default false)
;   2. queue-worker-db is dropped: QUEUE_CONNECTION=database makes the two
;      workers below consume the database queue directly
;   3. nginx/php-fpm stay identical so Railway behaviour is preserved
;   4. the 3 background programs below run as www-data (QA 2026-12-09): they
;      only write to storage/ + bootstrap/cache, which the image owns
;      www-data:www-data 775 — a root writer would create root-owned cache
;      files php-fpm (www-data) can no longer overwrite (Permission denied)

[supervisord]
nodaemon=true
logfile=/dev/null
logfile_maxbytes=0

[program:php-fpm]
command=php-fpm -F
autostart=true
autorestart=true
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0

[program:nginx]
command=nginx -g "daemon off;"
autostart=true
autorestart=true
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0

[program:scheduler]
command=php /var/www/html/artisan schedule:work --no-interaction
; QA 2026-12-09: cache files must be www-data-owned like php-fpm's writes
user=www-data
; QA 2026-12-12: supervisord passes its own HOME=/root (0700) through to
; setuid'ed children; libpq then probes /root/.postgresql/postgresql.crt on
; every SSL connection and dies with Permission denied (crash-loop).
; /tmp is world-readable (1777) and holds no client certs, so libpq silently
; skips the default cert file. environment= only adds HOME — nothing else is
; overridden. php-fpm/nginx don't need this (the fpm pool clears the env).
environment=HOME="/tmp"
autostart=@SCHEDULER_AUTOSTART@
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=60
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0

[program:queue-worker-llm]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/html/artisan queue:work --queue=llm,webhooks,default --sleep=3 --tries=3 --backoff=5 --max-jobs=1000 --max-time=3600 --timeout=160
; QA 2026-12-09: cache files must be www-data-owned like php-fpm's writes
user=www-data
; QA 2026-12-12: see the scheduler block — HOME=/root breaks libpq SSL certs
environment=HOME="/tmp"
autostart=@QUEUE_WORKERS_AUTOSTART@
autorestart=true
stopasgroup=true
killasgroup=true
numprocs=1
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0

; queue-worker-fast: kept at --timeout=160 during rollout (must exceed
; ProcessAggregatedMessages::$timeout=150); `low` drains last so it never
; steals capacity from customer-facing work.
[program:queue-worker-fast]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/html/artisan queue:work --queue=webhooks,default,low --sleep=3 --tries=3 --backoff=5 --max-jobs=1000 --max-time=3600 --timeout=160
; QA 2026-12-09: cache files must be www-data-owned like php-fpm's writes
user=www-data
; QA 2026-12-12: see the scheduler block — HOME=/root breaks libpq SSL certs
environment=HOME="/tmp"
autostart=@QUEUE_WORKERS_AUTOSTART@
autorestart=true
stopasgroup=true
killasgroup=true
numprocs=1
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0

[program:reverb]
command=php /var/www/html/artisan reverb:start --host=0.0.0.0 --port=8081 --no-interaction
; StartServer reads file cache every 5s — run as www-data so cache files stay writable by php-fpm
user=www-data
; Inherit non-/root HOME like scheduler/queue-workers so libpq SSL never probes /root
environment=HOME="/tmp"
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=15
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0
