#!/bin/sh
# Cloudflare Container entrypoint for the bot-fb backend (api.botjao.com).
#
# Safety flags — FAIL-CLOSED: anything other than the literal string "true"
# counts as false, so a missing or mistyped flag never starts background work:
#   ENABLE_SCHEDULER       -> autostart of [program:scheduler]
#   ENABLE_QUEUE_WORKERS   -> autostart of [program:queue-worker-llm] and
#                             [program:queue-worker-fast]
#   RUN_MIGRATIONS_ON_BOOT -> runs `php artisan migrate --force` before boot
#
# Boot guard: APP_ENV=production (case-insensitive) refuses to boot unless
# FILESYSTEM_DISK=r2. The container disk is ephemeral — uploads written to
# local disk would be lost on every restart/sleep.
#
# Background-work guard (fail-closed, QA N1): every APP_ENV that is not
# "production" (case-insensitive — local, staging, empty, unset, typos) may
# enable the scheduler/queue workers ONLY when the connected database proves
# it is the sanitized cf-staging branch by containing the sentinel table
# `cloudflare_staging_guard` with the row value 'cf-staging'. Without it the
# flags are FORCED OFF, so a non-production container accidentally pointed
# at production can never start its scheduler or queue workers.
# production itself needs no sentinel and behaves exactly as before.
#
# DRY_RUN=1 renders the supervisord config into $DRY_RUN_OUT and exits 0
# without touching artisan or starting anything (used by tests/entrypoint.test.sh;
# DRY_RUN_SENTINEL_PRESENT=1 injects a present sentinel).
#
# Env forwarding: the Worker passes secrets/vars into the container via the
# Durable Object Container API start({ env }) — see src/index.ts. This script
# only reads flags; it never prints their values.

set -eu

SUPERVISORD_TEMPLATE="${SUPERVISORD_TEMPLATE:-/etc/supervisor/laravel.conf.tpl}"
SUPERVISORD_CONF="/etc/supervisor/conf.d/laravel.conf"
DRY_RUN_OUT="${DRY_RUN_OUT:-/tmp/entrypoint-dry-run}"

flag_is_true() {
    case "$1" in
        true | True | TRUE) return 0 ;;
        *) return 1 ;;
    esac
}

# APP_ENV is matched case-insensitively ("Production", "STAGING", ... count).
APP_ENV_LC="$(printf '%s' "${APP_ENV:-}" | tr '[:upper:]' '[:lower:]')"

# The connected DB proves it is the sanitized staging branch. Any failure
# (artisan error, DB unreachable, table missing, row missing) counts as absent.
staging_sentinel_present() {
    if [ "${DRY_RUN:-}" = "1" ]; then
        [ "${DRY_RUN_SENTINEL_PRESENT:-}" = "1" ]
        return
    fi
    php artisan tinker --execute="echo (Schema::hasTable('cloudflare_staging_guard') && DB::table('cloudflare_staging_guard')->where('marker', 'cf-staging')->exists()) ? 'cf-staging-guard-present' : 'cf-staging-guard-missing';" 2>/dev/null \
        | grep -q "cf-staging-guard-present"
}

SCHEDULER_AUTOSTART=false
QUEUE_WORKERS_AUTOSTART=false
RUN_MIGRATIONS=false

if flag_is_true "${ENABLE_SCHEDULER:-}"; then SCHEDULER_AUTOSTART=true; fi
if flag_is_true "${ENABLE_QUEUE_WORKERS:-}"; then QUEUE_WORKERS_AUTOSTART=true; fi
if flag_is_true "${RUN_MIGRATIONS_ON_BOOT:-}"; then RUN_MIGRATIONS=true; fi

# Fail-closed guard: never write uploads to the ephemeral container disk.
if [ "$APP_ENV_LC" = "production" ] && [ "${FILESYSTEM_DISK:-}" != "r2" ]; then
    echo "FATAL: APP_ENV=production requires FILESYSTEM_DISK=r2 (got '${FILESYSTEM_DISK:-unset}')." >&2
    echo "The container disk is ephemeral; uploads would be lost on restart. Refusing to boot." >&2
    exit 1
fi

# Fail-closed background-work guard (QA N1): everything that is NOT
# production needs the sentinel; production keeps working without it.
BACKGROUND_GUARD="n/a"
if [ "$APP_ENV_LC" != "production" ] \
    && { [ "$SCHEDULER_AUTOSTART" = "true" ] || [ "$QUEUE_WORKERS_AUTOSTART" = "true" ]; }; then
    if staging_sentinel_present; then
        BACKGROUND_GUARD="ok"
    else
        BACKGROUND_GUARD="missing"
        SCHEDULER_AUTOSTART=false
        QUEUE_WORKERS_AUTOSTART=false
        echo "GUARD: APP_ENV='${APP_ENV:-}' is not production, but sentinel table cloudflare_staging_guard with marker 'cf-staging' NOT found in the connected DB." >&2
        echo "GUARD: forcing ENABLE_SCHEDULER/ENABLE_QUEUE_WORKERS off (fail-closed)." >&2
    fi
fi

render_conf() {
    sed \
        -e "s|@SCHEDULER_AUTOSTART@|$SCHEDULER_AUTOSTART|g" \
        -e "s|@QUEUE_WORKERS_AUTOSTART@|$QUEUE_WORKERS_AUTOSTART|g" \
        "$SUPERVISORD_TEMPLATE"
}

if [ "${DRY_RUN:-}" = "1" ]; then
    if [ ! -f "$SUPERVISORD_TEMPLATE" ]; then
        echo "FATAL: supervisord template not found: $SUPERVISORD_TEMPLATE" >&2
        exit 1
    fi
    mkdir -p "$DRY_RUN_OUT"
    render_conf > "$DRY_RUN_OUT/supervisord.conf"
    echo "entrypoint dry-run: scheduler_autostart=$SCHEDULER_AUTOSTART queue_workers_autostart=$QUEUE_WORKERS_AUTOSTART run_migrations=$RUN_MIGRATIONS filesystem_guard=ok background_guard=$BACKGROUND_GUARD"
    echo "entrypoint dry-run: wrote $DRY_RUN_OUT/supervisord.conf"
    exit 0
fi

if [ ! -f "$SUPERVISORD_TEMPLATE" ]; then
    echo "FATAL: supervisord template not found: $SUPERVISORD_TEMPLATE" >&2
    exit 1
fi

# Cache config/routes/events before serving (mirrors the Railway boot step).
# `php artisan optimize` is NOT used: it also runs view:cache, which fails
# because this API has no resources/views directory.
php artisan config:cache
# Round-4 boot log (plain-text flags only, never secrets): proves the env
# the Worker forwarded actually reached THIS boot — a `--var` alone does
# not restart an already-running container, so a fresh line here is the
# only visible proof of a real restart with the new values.
echo "boot: app_env=${APP_ENV:-unset} registration_open=${REGISTRATION_OPEN:-unset} db_persistent=${DB_PERSISTENT:-unset} health_emulated=${HEALTH_EMULATED_CONSTANTS:-unset} health_timing=${HEALTH_TIMING:-unset}"
php artisan event:cache
php artisan route:cache

if [ "$RUN_MIGRATIONS" = "true" ]; then
    php artisan migrate --force
fi

# The realtime health snapshot store writes here on every scheduler tick.
mkdir -p /var/www/html/storage/framework/health

# B2: Cloudflare mounts /run as a FRESH tmpfs on every boot, so the build-time
# `mkdir -p /run/nginx` (Dockerfile) is gone by the time supervisord starts
# nginx — whose compiled-in pid path is /run/nginx/nginx.pid — and nginx
# crash-loops until the directory exists. Recreate it at runtime.
# Checked: php-fpm listens on TCP 127.0.0.1:9000 (no /run socket), supervisord
# writes no pidfile under /run, and nothing else in the stack needs /run or
# /tmp state at boot — /run/nginx is the only directory to recreate here.
mkdir -p /run/nginx

mkdir -p /etc/supervisor/conf.d
render_conf > "$SUPERVISORD_CONF"

exec supervisord -c "$SUPERVISORD_CONF"
