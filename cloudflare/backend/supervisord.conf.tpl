; Cloudflare backend container — supervisord template rendered by entrypoint.sh.
; Differs from the Railway image (backend/Dockerfile) in three ways:
;   1. autostart of background work is controlled by safety flags
;      (@SCHEDULER_AUTOSTART@ / @QUEUE_WORKERS_AUTOSTART@, default false)
;   2. queue-worker-db is dropped: QUEUE_CONNECTION=database makes the two
;      workers below consume the database queue directly
;   3. nginx/php-fpm stay identical so Railway behaviour is preserved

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
command=sh -c "while true; do php /var/www/html/artisan schedule:run --verbose --no-interaction; sleep 60; done"
autostart=@SCHEDULER_AUTOSTART@
autorestart=true
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0

[program:queue-worker-llm]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/html/artisan queue:work --queue=llm,webhooks,default --sleep=3 --tries=3 --backoff=5 --max-jobs=1000 --max-time=3600 --timeout=160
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
autostart=@QUEUE_WORKERS_AUTOSTART@
autorestart=true
stopasgroup=true
killasgroup=true
numprocs=1
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0
