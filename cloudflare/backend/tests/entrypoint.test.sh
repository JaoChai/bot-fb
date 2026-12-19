#!/usr/bin/env bash
# Tests for cloudflare/backend/entrypoint.sh (dry-run mode, no Docker needed).
#
# Case 1: no flags -> scheduler + both queue workers autostart=false, no migrate (fail-closed)
# Case 2: APP_ENV=production + flags true -> autostart=true everywhere (no sentinel needed),
#         config covers all 4 queues with --timeout=160
# Case 3: APP_ENV=production + FILESYSTEM_DISK=local -> refused (exit non-zero)
# Case 4: APP_ENV=production + FILESYSTEM_DISK=r2 -> allowed
# Case 5: Dockerfile.dockerignore keeps .env / .git / frontend / vendor / .worktrees out of the image
# Case 6: production guard matches APP_ENV case-insensitively (e.g. "Production")
# Case 7: APP_ENV=staging + flags true WITHOUT sentinel -> forced off (fail-closed)
# Case 8: APP_ENV=staging + flags true WITH sentinel -> flags stay on
# Case 9: APP_ENV=local + flags true WITHOUT sentinel -> forced off (QA N1: non-production
#         envs must never start background work without the sentinel)
# Case 10: APP_ENV unset/empty + flags true WITHOUT sentinel -> forced off (QA N1)
# Case 11: APP_ENV typo ("stagging") + flags true WITHOUT sentinel -> forced off (QA N1)
# Case 12: entrypoint recreates /run/nginx before exec supervisord (B2: Cloudflare
#          mounts /run as a fresh tmpfs on every boot, so the build-time
#          mkdir -p /run/nginx is gone and nginx crash-loops on its pid path)
# Case 13: scheduler + both queue workers run as www-data (QA 2026-12-09:
#          root-owned cache files would make php-fpm fail with Permission
#          denied); php-fpm/nginx blocks keep no supervisor user= override
# Case 14: REAL IMAGE (needs Docker): 14a the image renders user=www-data for
#          the 3 background programs; 14b www-data writes/overwrites cache keys
#          and can replace a root-written key, storage/framework/health stays
#          www-data-owned
# Case 15: rendered conf gives the 3 www-data background programs a HOME that
#          is not /root (HOME bug 2026-12-12: supervisord passes its own
#          HOME=/root (0700) through to setuid'ed children, so libpq probes
#          /root/.postgresql/postgresql.crt on every SSL connection and dies
#          with Permission denied -> scheduler/worker crash-loop)
# Case 16: REAL IMAGE (needs Docker): a www-data process of each of the 3
#          programs has HOME set and not /root (read from /proc/<pid>/environ)
# Case 17: REAL IMAGE + LOCAL postgres with SSL forced (no Neon): an unreadable
#          default client cert must break HOME=/root connections (staging
#          symptom replayed), and the HOME the rendered conf gives the
#          scheduler must connect cleanly
# Case 18a: cloudflare.config.ts keeps staging REGISTRATION_OPEN="false"
#          permanently (round 4: a CLI --var override does not survive
#          the next deploy that re-reads the config)
# Cases 18b-21 (REAL IMAGE, round 4): the DB_PERSISTENT experiment against a
#          LOCAL postgres with SSL forced — 18b staging boot log + CLI keeps
#          PDO::ATTR_PERSISTENT off + register 403 + /up stays DB-free;
#          19 reuse OFF (>=10 connections) vs ON (exactly 1, same
#          pid+backend_start in pg_stat_activity/pg_stat_ssl); 20 two mock
#          users share the one connection without data leaking and a request
#          dying mid-transaction leaves no open transaction / uncommitted
#          rows — 20b uncaught exception or abrupt exit after an ABORTED
#          transaction (SELECT 1/0), 20d an abrupt exit with a HEALTHY
#          still-open transaction holding an uncommitted row; 21
#          pg_terminate_backend is recovered transparently and the new
#          connection is reused. 18c (round 4b guard): the Railway-like
#          negative — staging + pgsql + PHP-FPM + DB_PERSISTENT=true WITHOUT
#          the CLOUDFLARE_CONTAINER marker keeps the persistent option AND
#          the cleanup hooks OFF (>=10 new connections, hooks probe 0),
#          while the same setup with the marker (18b) enables them (hooks
#          probe 1 in the real FPM child).
# Case 22: merged Reverb inside bot-fb-backend container (dry-run + Dockerfile
#          EXPOSE 8080 8081 + REAL IMAGE with APP_ENV=staging and dummy values:
#          8080/up=200, 8081/up=200, reverb PID as www-data with HOME=/tmp,
#          RealtimeHealthProbe check() returns "live":true).
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENTRYPOINT="$HERE/entrypoint.sh"
TPL="$HERE/supervisord.conf.tpl"
DOCKERIGNORE="$HERE/Dockerfile.dockerignore"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

FAILURES=0
ok()   { echo "PASS: $1"; }
fail() { echo "FAIL: $1"; FAILURES=$((FAILURES + 1)); }

run_dry() {
  local out="$1"; shift
  DRY_RUN=1 SUPERVISORD_TEMPLATE="$TPL" DRY_RUN_OUT="$out" env "$@" bash "$ENTRYPOINT"
}

# autostart value inside a given [program:...] block
autostart_of() {
  awk -v prog="$1" '
    /^\[program:/ { in_prog = ($0 == prog) }
    in_prog && /^autostart=/ { print $0; exit }
  ' "$2"
}

# ---- Case 1: no flags -> fail-closed ---------------------------------------
OUT1="$WORK/case1"
SUMMARY1="$(run_dry "$OUT1" env -u ENABLE_SCHEDULER -u ENABLE_QUEUE_WORKERS -u RUN_MIGRATIONS_ON_BOOT bash "$ENTRYPOINT")"

if grep -q "scheduler_autostart=false" <<<"$SUMMARY1" \
  && grep -q "queue_workers_autostart=false" <<<"$SUMMARY1" \
  && grep -q "run_migrations=false" <<<"$SUMMARY1"; then
  ok "case1 summary reports all flags false"
else
  fail "case1 summary should report all flags false, got: $SUMMARY1"
fi

CONF1="$OUT1/supervisord.conf"
if [ -f "$CONF1" ] \
  && [ "$(autostart_of '[program:scheduler]' "$CONF1")" = "autostart=false" ] \
  && [ "$(autostart_of '[program:queue-worker-llm]' "$CONF1")" = "autostart=false" ] \
  && [ "$(autostart_of '[program:queue-worker-fast]' "$CONF1")" = "autostart=false" ]; then
  ok "case1 generated conf has autostart=false for scheduler and both workers"
else
  fail "case1 generated conf must set autostart=false for scheduler/queue-worker-llm/queue-worker-fast"
fi

# ---- Case 2: production + explicit true -> autostart everywhere (no sentinel), 4 queues, timeout 160 ---
OUT2="$WORK/case2"
SUMMARY2="$(run_dry "$OUT2" APP_ENV=production FILESYSTEM_DISK=r2 ENABLE_SCHEDULER=true ENABLE_QUEUE_WORKERS=true bash "$ENTRYPOINT")"
CONF2="$OUT2/supervisord.conf"

if grep -q "background_guard=n/a" <<<"$SUMMARY2" \
  && grep -q "scheduler_autostart=true" <<<"$SUMMARY2" \
  && grep -q "queue_workers_autostart=true" <<<"$SUMMARY2"; then
  ok "case2 summary reports production flags on without a sentinel check"
else
  fail "case2 summary must keep production flags on without a sentinel, got: $SUMMARY2"
fi

if [ "$(autostart_of '[program:scheduler]' "$CONF2")" = "autostart=true" ] \
  && [ "$(autostart_of '[program:queue-worker-llm]' "$CONF2")" = "autostart=true" ] \
  && [ "$(autostart_of '[program:queue-worker-fast]' "$CONF2")" = "autostart=true" ]; then
  ok "case2 generated conf has autostart=true for scheduler and both workers"
else
  fail "case2 generated conf must set autostart=true for all three background programs"
fi

for q in llm webhooks default low; do
  if grep -q -- "--queue=.*\b$q\b" "$CONF2"; then :; else fail "case2 conf must cover queue '$q'"; FAILURES=$((FAILURES + 1)); fi
done
if grep -q -- '--timeout=160' "$CONF2"; then
  ok "case2 conf covers queues llm/webhooks/default/low with --timeout=160"
else
  fail "case2 conf must contain --timeout=160"
fi

# ---- Case 3: production + local disk -> refused ------------------------------
OUT3="$WORK/case3"
if run_dry "$OUT3" APP_ENV=production FILESYSTEM_DISK=local bash "$ENTRYPOINT" >/dev/null 2>&1; then
  fail "case3 production + FILESYSTEM_DISK=local must exit non-zero"
else
  ok "case3 production + FILESYSTEM_DISK=local is refused (non-zero exit)"
fi
if [ ! -f "$OUT3/supervisord.conf" ]; then
  ok "case3 refuses before writing any config"
else
  fail "case3 must not generate config after the guard"
fi

# ---- Case 4: production + r2 -> allowed --------------------------------------
OUT4="$WORK/case4"
if run_dry "$OUT4" APP_ENV=production FILESYSTEM_DISK=r2 bash "$ENTRYPOINT" >/dev/null 2>&1 \
  && [ -f "$OUT4/supervisord.conf" ]; then
  ok "case4 production + FILESYSTEM_DISK=r2 boots (dry-run wrote config)"
else
  fail "case4 production + FILESYSTEM_DISK=r2 must pass"
fi

# ---- Case 5: dockerignore keeps secrets and junk out of the image ------------
for pattern in '**/.env' '**/.env.*' '.git' 'frontend/' 'backend/vendor' '.worktrees/'; do
  if grep -qF -- "$pattern" "$DOCKERIGNORE"; then :; else fail "case5 dockerignore must contain '$pattern'"; FAILURES=$((FAILURES + 1)); fi
done
ok "case5 dockerignore patterns verified"

# ---- Case 6: production guard is case-insensitive -----------------------------
OUT6="$WORK/case6"
if run_dry "$OUT6" APP_ENV=Production FILESYSTEM_DISK=local bash "$ENTRYPOINT" >/dev/null 2>&1; then
  fail "case6 APP_ENV=Production + FILESYSTEM_DISK=local must exit non-zero"
else
  ok "case6 production guard matches APP_ENV case-insensitively"
fi

# ---- Case 7: staging + flags true WITHOUT sentinel -> forced off --------------
OUT7="$WORK/case7"
SUMMARY7="$(run_dry "$OUT7" APP_ENV=Staging ENABLE_SCHEDULER=true ENABLE_QUEUE_WORKERS=true bash "$ENTRYPOINT")"
CONF7="$OUT7/supervisord.conf"
if grep -q "background_guard=missing" <<<"$SUMMARY7" \
  && grep -q "scheduler_autostart=false" <<<"$SUMMARY7" \
  && grep -q "queue_workers_autostart=false" <<<"$SUMMARY7"; then
  ok "case7 staging without sentinel reports forced-off flags"
else
  fail "case7 staging without sentinel must force flags off, got: $SUMMARY7"
fi
if [ -f "$CONF7" ] \
  && [ "$(autostart_of '[program:scheduler]' "$CONF7")" = "autostart=false" ] \
  && [ "$(autostart_of '[program:queue-worker-llm]' "$CONF7")" = "autostart=false" ]; then
  ok "case7 generated conf has autostart=false when staging sentinel is missing"
else
  fail "case7 generated conf must set autostart=false when staging sentinel is missing"
fi

# ---- Case 8: staging + flags true WITH sentinel -> stays on -------------------
OUT8="$WORK/case8"
SUMMARY8="$(run_dry "$OUT8" APP_ENV=staging ENABLE_SCHEDULER=true ENABLE_QUEUE_WORKERS=true DRY_RUN_SENTINEL_PRESENT=1 bash "$ENTRYPOINT")"
CONF8="$OUT8/supervisord.conf"
if grep -q "background_guard=ok" <<<"$SUMMARY8" \
  && grep -q "scheduler_autostart=true" <<<"$SUMMARY8" \
  && grep -q "queue_workers_autostart=true" <<<"$SUMMARY8"; then
  ok "case8 staging with sentinel keeps flags on"
else
  fail "case8 staging with sentinel must keep flags on, got: $SUMMARY8"
fi
if [ "$(autostart_of '[program:scheduler]' "$CONF8")" = "autostart=true" ] \
  && [ "$(autostart_of '[program:queue-worker-llm]' "$CONF8")" = "autostart=true" ]; then
  ok "case8 generated conf keeps autostart=true when staging sentinel is present"
else
  fail "case8 generated conf must keep autostart=true when staging sentinel is present"
fi

# ---- Case 9: APP_ENV=local + flags true WITHOUT sentinel -> forced off (QA N1) -
OUT9="$WORK/case9"
SUMMARY9="$(run_dry "$OUT9" APP_ENV=local ENABLE_SCHEDULER=true ENABLE_QUEUE_WORKERS=true bash "$ENTRYPOINT")"
CONF9="$OUT9/supervisord.conf"
if grep -q "background_guard=missing" <<<"$SUMMARY9" \
  && grep -q "scheduler_autostart=false" <<<"$SUMMARY9" \
  && grep -q "queue_workers_autostart=false" <<<"$SUMMARY9"; then
  ok "case9 APP_ENV=local without sentinel reports forced-off flags"
else
  fail "case9 APP_ENV=local without sentinel must force flags off, got: $SUMMARY9"
fi
if [ -f "$CONF9" ] \
  && [ "$(autostart_of '[program:scheduler]' "$CONF9")" = "autostart=false" ] \
  && [ "$(autostart_of '[program:queue-worker-llm]' "$CONF9")" = "autostart=false" ]; then
  ok "case9 generated conf has autostart=false for APP_ENV=local without sentinel"
else
  fail "case9 generated conf must set autostart=false for APP_ENV=local without sentinel"
fi

# ---- Case 10: APP_ENV unset + flags true WITHOUT sentinel -> forced off (QA N1) -
OUT10="$WORK/case10"
SUMMARY10="$(run_dry "$OUT10" env -u APP_ENV ENABLE_SCHEDULER=true ENABLE_QUEUE_WORKERS=true bash "$ENTRYPOINT")"
CONF10="$OUT10/supervisord.conf"
if grep -q "background_guard=missing" <<<"$SUMMARY10" \
  && grep -q "scheduler_autostart=false" <<<"$SUMMARY10" \
  && grep -q "queue_workers_autostart=false" <<<"$SUMMARY10"; then
  ok "case10 APP_ENV unset without sentinel reports forced-off flags"
else
  fail "case10 APP_ENV unset without sentinel must force flags off, got: $SUMMARY10"
fi
if [ -f "$CONF10" ] \
  && [ "$(autostart_of '[program:scheduler]' "$CONF10")" = "autostart=false" ] \
  && [ "$(autostart_of '[program:queue-worker-fast]' "$CONF10")" = "autostart=false" ]; then
  ok "case10 generated conf has autostart=false for APP_ENV unset without sentinel"
else
  fail "case10 generated conf must set autostart=false for APP_ENV unset without sentinel"
fi

# ---- Case 11: APP_ENV typo ("stagging") + flags true WITHOUT sentinel -> forced off (QA N1) -
OUT11="$WORK/case11"
SUMMARY11="$(run_dry "$OUT11" APP_ENV=stagging ENABLE_SCHEDULER=true ENABLE_QUEUE_WORKERS=true bash "$ENTRYPOINT")"
CONF11="$OUT11/supervisord.conf"
if grep -q "background_guard=missing" <<<"$SUMMARY11" \
  && grep -q "scheduler_autostart=false" <<<"$SUMMARY11" \
  && grep -q "queue_workers_autostart=false" <<<"$SUMMARY11"; then
  ok "case11 APP_ENV typo (stagging) without sentinel reports forced-off flags"
else
  fail "case11 APP_ENV typo (stagging) without sentinel must force flags off, got: $SUMMARY11"
fi
if [ -f "$CONF11" ] \
  && [ "$(autostart_of '[program:scheduler]' "$CONF11")" = "autostart=false" ] \
  && [ "$(autostart_of '[program:queue-worker-llm]' "$CONF11")" = "autostart=false" ]; then
  ok "case11 generated conf has autostart=false for APP_ENV typo without sentinel"
else
  fail "case11 generated conf must set autostart=false for APP_ENV typo without sentinel"
fi

# ---- Case 12: /run dirs recreated at boot (B2: tmpfs /run on Cloudflare) -----
# nginx's compiled-in pid path is /run/nginx/nginx.pid; on Cloudflare /run is a
# fresh tmpfs at boot, so only a runtime mkdir in the entrypoint can save it.
# The mkdir must also happen on the non-dry-run path BEFORE exec supervisord.
RUN_MKDIR_LINE="$(grep -n 'mkdir -p /run/nginx' "$ENTRYPOINT" | cut -d: -f1 | head -1)"
EXEC_LINE="$(grep -n '^exec supervisord' "$ENTRYPOINT" | cut -d: -f1 | head -1)"
if [ -n "$RUN_MKDIR_LINE" ] && [ -n "$EXEC_LINE" ] && [ "$RUN_MKDIR_LINE" -lt "$EXEC_LINE" ]; then
  ok "case12 entrypoint recreates /run/nginx before exec supervisord (B2 tmpfs /run)"
else
  fail "case12 entrypoint must recreate /run/nginx BEFORE exec supervisord (mkdir at line '${RUN_MKDIR_LINE:-none}', exec at '${EXEC_LINE:-none}')"
fi

# ---- Case 13: background programs drop root and run as www-data (QA 2026-12-09) ----
# storage/ + bootstrap/cache are www-data:www-data 775 in the image; a root
# scheduler/queue-worker would create root-owned cache files that php-fpm
# (www-data) can no longer overwrite -> Permission denied on live requests.
# nginx/php-fpm blocks keep NO user= override: they manage their own privilege
# drop (www.conf pool user, nginx worker user) as in the Railway image.
user_of() {
  awk -v prog="$1" '
    /^\[program:/ { in_prog = ($0 == prog) }
    in_prog && /^user=/ { print $0; exit }
  ' "$2"
}
OUT13="$WORK/case13"
run_dry "$OUT13" bash "$ENTRYPOINT" >/dev/null 2>&1
CONF13="$OUT13/supervisord.conf"
if [ -f "$CONF13" ] \
  && [ "$(user_of '[program:scheduler]' "$CONF13")" = "user=www-data" ] \
  && [ "$(user_of '[program:queue-worker-llm]' "$CONF13")" = "user=www-data" ] \
  && [ "$(user_of '[program:queue-worker-fast]' "$CONF13")" = "user=www-data" ]; then
  ok "case13 conf runs scheduler and both queue workers as www-data"
else
  fail "case13 conf must set user=www-data for scheduler/queue-worker-llm/queue-worker-fast"
fi
if [ -z "$(user_of '[program:php-fpm]' "$CONF13")" ] && [ -z "$(user_of '[program:nginx]' "$CONF13")" ]; then
  ok "case13 php-fpm/nginx blocks keep no supervisor user= override"
else
  fail "case13 must not add user= to php-fpm/nginx (Railway behaviour preserved)"
fi

# ---- Case 18a: staging closes registration permanently in cloudflare.config.ts (round 4) ----
# A CLI `--var REGISTRATION_OPEN:false` override only lasts until the next
# deploy reads the config again. The staging block must carry
# REGISTRATION_OPEN: bindings.text("false") (exactly one occurrence).
CF_CFG="$HERE/cloudflare.config.ts"
STAGING_REG_VALUE="$(awk '
  /case ["\047]staging["\047]:/ { in_staging = 1; next }
  in_staging && /^[[:space:]]*(break;|default:)/ { exit }
  in_staging && /^[[:space:]]*REGISTRATION_OPEN[[:space:]]*:/ {
    val = $0
    sub(/^.*REGISTRATION_OPEN[[:space:]]*:[[:space:]]*/, "", val)
    sub(/,[[:space:]]*(\/\/.*)?$/, "", val)
    if (val ~ /^bindings\.text\(["\047][^"\047]*["\047]\)$/) {
      sub(/^bindings\.text\(["\047]/, "", val)
      sub(/["\047]\)$/, "", val)
    }
    print val
    exit
  }
' "$CF_CFG")"
STAGING_REG_COUNT="$(awk '
  /case ["\047]staging["\047]:/ { in_staging = 1; next }
  in_staging && /^[[:space:]]*(break;|default:)/ { exit }
  in_staging && /^[[:space:]]*REGISTRATION_OPEN[[:space:]]*:/ { count++ }
  END { print count + 0 }
' "$CF_CFG")"
if [ "$STAGING_REG_COUNT" = "1" ] && [ "$STAGING_REG_VALUE" = "false" ]; then
  ok "case18a cloudflare.config.ts: staging REGISTRATION_OPEN=\"false\", single occurrence"
else
  fail "case18a staging REGISTRATION_OPEN must be \"false\" in cloudflare.config.ts staging mode (value '${STAGING_REG_VALUE:-<none>}', occurrences '$STAGING_REG_COUNT')"
fi

# ---- Case 22 (dry-run): [program:reverb] + Dockerfile EXPOSE 8080 8081 ------
OUT22="$WORK/case22"
run_dry "$OUT22" APP_ENV=staging ENABLE_SCHEDULER=false ENABLE_QUEUE_WORKERS=false bash "$ENTRYPOINT" >/dev/null 2>&1
CONF22="$OUT22/supervisord.conf"
prop_of22() {
  awk -v prog="$1" -v key="$2" '
    /^\[program:/ { in_prog = ($0 == prog) }
    in_prog && index($0, key "=") == 1 { print substr($0, length(key) + 2); exit }
  ' "$3"
}
REVERB_AUTO="$(prop_of22 '[program:reverb]' autostart "$CONF22")"
REVERB_USER="$(prop_of22 '[program:reverb]' user "$CONF22")"
REVERB_ENV="$(prop_of22 '[program:reverb]' environment "$CONF22")"
REVERB_CMD="$(prop_of22 '[program:reverb]' command "$CONF22")"
REVERB_AR="$(prop_of22 '[program:reverb]' autorestart "$CONF22")"
REVERB_SG="$(prop_of22 '[program:reverb]' stopasgroup "$CONF22")"
REVERB_KG="$(prop_of22 '[program:reverb]' killasgroup "$CONF22")"
REVERB_SW="$(prop_of22 '[program:reverb]' stopwaitsecs "$CONF22")"
REVERB_OUT="$(prop_of22 '[program:reverb]' stdout_logfile "$CONF22")"
REVERB_ERR="$(prop_of22 '[program:reverb]' stderr_logfile "$CONF22")"
if [ -f "$CONF22" ] \
  && [ "$REVERB_AUTO" = "true" ] \
  && [ "$REVERB_USER" = "www-data" ] \
  && [ "$REVERB_ENV" = 'HOME="/tmp"' ] \
  && [[ "$REVERB_CMD" == *"reverb:start --host=0.0.0.0 --port=8081"* ]] \
  && [ "$REVERB_AR" = "true" ] \
  && [ "$REVERB_SG" = "true" ] \
  && [ "$REVERB_KG" = "true" ] \
  && [ "$REVERB_SW" = "15" ] \
  && [ "$REVERB_OUT" = "/dev/stdout" ] \
  && [ "$REVERB_ERR" = "/dev/stderr" ]; then
  ok "case22a rendered conf has [program:reverb] autostart=true, user=www-data, HOME=/tmp, port 8081, stopwaitsecs=15, stdout/stderr"
else
  fail "case22a [program:reverb] mismatch (auto='$REVERB_AUTO', user='$REVERB_USER', env='$REVERB_ENV', cmd='$REVERB_CMD', ar='$REVERB_AR', sg='$REVERB_SG', kg='$REVERB_KG', sw='$REVERB_SW', out='$REVERB_OUT', err='$REVERB_ERR')"
fi
if grep -Eq '^EXPOSE[[:space:]]+8080[[:space:]]+8081$' "$HERE/Dockerfile"; then
  ok "case22b Dockerfile exposes both 8080 and 8081"
else
  fail "case22b Dockerfile must declare EXPOSE 8080 8081"
fi

# ---- Case 14: real image — rendered conf + cache-key write permissions -------
IMAGE="${ENTRYPOINT_TEST_IMAGE:-bot-fb-cf-backend:test}"
IMAGE_BUILT_BY_TEST=0
if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
  echo "case14: image $IMAGE not found, building (linux/amd64) from the repo root..."
  REPO_ROOT="$HERE/../.."
  if docker build --platform linux/amd64 -f "$HERE/Dockerfile" -t "$IMAGE" "$REPO_ROOT" >/dev/null; then
    IMAGE_BUILT_BY_TEST=1
  else
    fail "case14 docker build of $IMAGE failed (see stderr above)"
  fi
fi

if docker image inspect "$IMAGE" >/dev/null 2>&1; then
  CID="$(docker run -d --entrypoint sh "$IMAGE" -c 'sleep 120')"
  APP16_CID=""; PG16_CID=""; NET16="cf-tdd-net-$$"
  trap 'rm -rf "$WORK"; docker rm -f "$CID" "$APP16_CID" "$PG16_CID" >/dev/null 2>&1; docker network rm "$NET16" >/dev/null 2>&1; [ "$IMAGE_BUILT_BY_TEST" = "1" ] && docker rmi "$IMAGE" >/dev/null 2>&1; exit "$FINAL"' EXIT

  # 14a: the image itself must render user=www-data for the 3 background
  # programs (proves the built image ships the fixed template, not just the
  # worktree copy). Dry-run exits before artisan — no DB needed.
  if docker exec "$CID" sh -c 'DRY_RUN=1 sh /usr/local/bin/entrypoint.sh >/dev/null 2>&1 && [ "$(grep -c "^user=www-data$" /tmp/entrypoint-dry-run/supervisord.conf)" -ge 3 ]'; then
    ok "case14a real image renders user=www-data for scheduler + both queue workers"
  else
    fail "case14a real image must render user=www-data for the 3 background programs"
  fi

  # 14b: the exact permission shape QA hit — www-data (workers + php-fpm after
  # the fix) writes cache keys, overwrites its own key in place, and can still
  # replace a root-written key via the www-data-owned parent dir. The image's
  # storage tree and storage/framework/health must stay www-data-owned.
  if docker exec "$CID" sh -c 'echo boot > /var/www/html/storage/framework/cache/root-key && chown root:root /var/www/html/storage/framework/cache/root-key && chmod 644 /var/www/html/storage/framework/cache/root-key' \
    && docker exec -u www-data "$CID" sh -c 'mkdir -p /var/www/html/storage/framework/cache/data && echo v1 > /var/www/html/storage/framework/cache/data/www-key && echo v2 > /var/www/html/storage/framework/cache/data/www-key && [ "$(cat /var/www/html/storage/framework/cache/data/www-key)" = "v2" ]' \
    && docker exec -u www-data "$CID" sh -c 'rm /var/www/html/storage/framework/cache/root-key && echo www > /var/www/html/storage/framework/cache/root-key' \
    && docker exec "$CID" sh -c '[ "$(stat -c %U /var/www/html/storage/framework/health)" = "www-data" ] && [ "$(stat -c %U /var/www/html/storage/framework/cache)" = "www-data" ]'; then
    ok "case14b real image: www-data writes/overwrites cache keys, replaces root key, storage dirs stay www-data"
  else
    fail "case14b real image: www-data cache writes must succeed without Permission denied"
  fi
fi

# ---- Case 15: rendered conf gives the 3 www-data programs a readable HOME (HOME bug 2026-12-12) ----
# supervisord runs as root and passes its own HOME=/root through to children
# whose user= is www-data; nothing else in the stack fixes it (php-fpm is
# unaffected only because its pool wipes the env). The rendered conf must
# therefore set HOME itself, to an absolute path outside /root, in exactly
# these 3 program blocks — without overriding any other variable.
env_line_of() {
  awk -v prog="$1" '
    /^\[program:/ { in_prog = ($0 == prog) }
    in_prog && /^environment=/ { print $0; exit }
  ' "$2"
}
OUT15="$WORK/case15"
run_dry "$OUT15" bash "$ENTRYPOINT" >/dev/null 2>&1
CONF15="$OUT15/supervisord.conf"
for p in scheduler queue-worker-llm queue-worker-fast; do
  line15="$(env_line_of "[program:$p]" "$CONF15")"
  val15="$(sed -n 's/^environment=HOME="\([^"]*\)"$/\1/p' <<<"$line15")"
  if [ -n "$val15" ] && [ "${val15#/}" != "$val15" ] && [ "${val15#/root}" = "$val15" ]; then
    ok "case15 [program:$p] sets environment=HOME=\"$val15\" (absolute, outside /root)"
  else
    fail "case15 [program:$p] must set environment=HOME=\"<absolute path outside /root>\"; got: ${line15:-<none>}"
  fi
done
if [ -z "$(env_line_of '[program:php-fpm]' "$CONF15")" ] && [ -z "$(env_line_of '[program:nginx]' "$CONF15")" ]; then
  ok "case15 php-fpm/nginx blocks keep no environment= override (clear_env handles them)"
else
  fail "case15 must not add environment= to php-fpm/nginx blocks"
fi

# ---- Case 15b: scheduler uses schedule:work + process-group clean stop ------
prop_of() {
  awk -v prog="$1" -v key="$2" '
    /^\[program:/ { in_prog = ($0 == prog) }
    in_prog && index($0, key "=") == 1 { print substr($0, length(key) + 2); exit }
  ' "$3"
}
SCHED_CMD="$(prop_of '[program:scheduler]' command "$CONF15")"
SCHED_SG="$(prop_of '[program:scheduler]' stopasgroup "$CONF15")"
SCHED_KG="$(prop_of '[program:scheduler]' killasgroup "$CONF15")"
SCHED_SW="$(prop_of '[program:scheduler]' stopwaitsecs "$CONF15")"
if [ "$SCHED_CMD" = "php /var/www/html/artisan schedule:work --no-interaction" ] \
  && [ "$SCHED_SG" = "true" ] \
  && [ "$SCHED_KG" = "true" ] \
  && [ "$SCHED_SW" = "60" ]; then
  ok "case15b [program:scheduler] uses schedule:work --no-interaction with stopasgroup/killasgroup/stopwaitsecs=60"
else
  fail "case15b [program:scheduler] config mismatch (cmd='$SCHED_CMD', stopasgroup='$SCHED_SG', killasgroup='$SCHED_KG', stopwaitsecs='$SCHED_SW')"
fi

# ---- Cases 16-17: real image + local SSL postgres (HOME bug 2026-12-12) ----
# 16: boot the container with the flags on against a LOCAL database (full
#     migrations so the queue workers stay alive); every www-data process of
#     the 3 programs must carry a non-/root HOME in its environment — read
#     from /proc/<pid>/environ, which only same-uid readers may open inside a
#     container (no CAP_SYS_PTRACE).
# 17: replay the staging EACCES without touching Neon: a local postgres with
#     ssl=on; the client container holds an unreadable root-owned default
#     client cert (/root is 0700 in the image). HOME=/root must then fail
#     exactly like staging did ("could not open certificate file ..."), and
#     the HOME value the rendered conf gives the scheduler must connect.
#
# MSYS_NO_PATHCONV: Git Bash mangles arguments like HOME=/root or
# ssl_cert_file=/ssl/... into Windows paths; the variable is unknown on Linux
# and ignored there.
if docker image inspect "$IMAGE" >/dev/null 2>&1; then
  MSYS_NO_PATHCONV=1
  export MSYS_NO_PATHCONV
  docker network create "$NET16" >/dev/null
  # local postgres with SSL forced (pgvector/pgvector:pg16: the backend
  # migrations need the `vector` extension, and the image ships openssl, so it
  # can generate its self-signed server cert in place — no volume, no uid
  # guessing; all cert paths live inside the quoted sh -c, safe from Git Bash)
  PG16_CID="$(docker run -d --name "cf-tdd-pg-$$" --network "$NET16" \
    -e POSTGRES_HOST_AUTH_METHOD=trust \
    pgvector/pgvector:pg16 sh -c 'openssl req -new -x509 -days 1 -nodes -subj "/CN=tdd" -out /tmp/server.crt -keyout /tmp/server.key && cp /tmp/server.crt /var/lib/postgresql/server.crt && cp /tmp/server.key /var/lib/postgresql/server.key && chown postgres:postgres /var/lib/postgresql/server.crt /var/lib/postgresql/server.key && chmod 600 /var/lib/postgresql/server.key && chmod 644 /var/lib/postgresql/server.crt && exec docker-entrypoint.sh postgres -c ssl=on -c ssl_cert_file=/var/lib/postgresql/server.crt -c ssl_key_file=/var/lib/postgresql/server.key')"
  pg_ready16=0
  for i in $(seq 1 60); do
    if docker exec "$PG16_CID" pg_isready -h localhost -U postgres >/dev/null 2>&1; then
      sleep 2
      if docker exec "$PG16_CID" pg_isready -h localhost -U postgres >/dev/null 2>&1; then pg_ready16=1; break; fi
    fi
    sleep 1
  done

  if [ "$pg_ready16" = "1" ]; then
    APP16_CID="$(docker run -d --name "cf-tdd-app-$$" --network "$NET16" \
      -e APP_ENV=production -e FILESYSTEM_DISK=r2 \
      -e ENABLE_SCHEDULER=true -e ENABLE_QUEUE_WORKERS=true \
      -e RUN_MIGRATIONS_ON_BOOT=true \
      -e DB_URL="postgresql://postgres@cf-tdd-pg-$$:5432/postgres" \
      "$IMAGE")"

    # ---- Case 16: /proc/<pid>/environ of the 3 programs (as www-data) ----
    for pat in 'schedule:work' 'queue=llm,webhooks,default' 'queue=webhooks,default,low'; do
      case16_done=""
      home16=""
      for i in $(seq 1 30); do
        pid16="$(docker exec "$APP16_CID" sh -c "pgrep -u www-data -f '$pat' 2>/dev/null | head -1")"
        if [ -n "$pid16" ]; then
          home16="$(docker exec -u www-data "$APP16_CID" sh -c "tr '\\0' '\\n' < '/proc/$pid16/environ' 2>/dev/null | grep '^HOME=' | head -1")"
          case "$home16" in
            HOME=/root | HOME=/root/* | "" ) ;;   # still the bug (or process died) — retry
            HOME=/*)
              ok "case16 www-data process of '$pat' has $home16 in /proc/$pid16/environ"
              case16_done=1
              ;;
          esac
        fi
        [ -n "$case16_done" ] && break
        sleep 1
      done
      if [ -z "$case16_done" ]; then
        fail "case16 no www-data process for '$pat' with a non-/root HOME (last HOME: '${home16:-<none>}')"
      fi
    done

    # ---- Case 17: libpq EACCES replay against local SSL-forced postgres ----
    # fake default client cert, root-owned 0600 under /root — unreadable for
    # www-data, exactly the shape staging crashed on.
    docker exec "$APP16_CID" sh -c \
      'mkdir -p /root/.postgresql && printf -- "-----BEGIN CERTIFICATE-----\nTDDFAKE\n-----END CERTIFICATE-----\n" > /root/.postgresql/postgresql.crt && chown root:root /root/.postgresql/postgresql.crt && chmod 600 /root/.postgresql/postgresql.crt' >/dev/null
    try_pdo() {
      docker exec -u www-data -e PGCONN="$1" -e HOME="$2" "$APP16_CID" php -r \
        'try { new PDO(getenv("PGCONN"), "postgres", ""); echo "CONNECTED"; } catch (Throwable $e) { echo "ERR: " . $e->getMessage(); }'
    }
    DSN17="pgsql:host=cf-tdd-pg-$$;port=5432;dbname=postgres;sslmode=require"

    ERR17="$(try_pdo "$DSN17" /root || true)"
    if [ "$ERR17" != "CONNECTED" ] && [[ "$ERR17" == *postgresql.crt* ]] && [[ "$ERR17" == *"Permission denied"* ]]; then
      ok "case17a HOME=/root + unreadable default cert -> libpq EACCES replayed (staging symptom)"
    else
      fail "case17a expected Permission denied on postgresql.crt with HOME=/root; got: ${ERR17:-<empty>}"
    fi

    # the HOME the rendered conf hands the scheduler decides the real outcome
    docker exec "$APP16_CID" sh -c 'DRY_RUN=1 /usr/local/bin/entrypoint.sh >/dev/null 2>&1'
    LINE17="$(docker exec "$APP16_CID" sh -c 'awk "/^\[program:scheduler\]/{f=1;next} f&&/^environment=/{print;exit}" /tmp/entrypoint-dry-run/supervisord.conf')"
    HOME17="$(sed -n 's/^environment=HOME="\([^"]*\)"$/\1/p' <<<"$LINE17")"
    [ -n "$HOME17" ] || HOME17="/root"   # pre-fix: conf sets nothing, /root is inherited
    GOT17="$(try_pdo "$DSN17" "$HOME17" || true)"
    if [ "$GOT17" = "CONNECTED" ]; then
      ok "case17b scheduler HOME from rendered conf (HOME=$HOME17) connects over forced SSL"
    else
      fail "case17b connection with scheduler HOME=$HOME17 must succeed; got: ${GOT17:-<empty>}"
    fi
  else
    fail "case16/17 local SSL postgres did not become ready in time"
  fi
fi

# ---- Cases 18-21 (round 4): DB_PERSISTENT experiment — real image + FPM single child ----
# 18b: APP_ENV=staging boots with REGISTRATION_OPEN=false + DB_PERSISTENT=true
#      (entrypoint boot log), the CLI process never gets PDO::ATTR_PERSISTENT
#      (config check through artisan tinker), POST /api/auth/register returns
#      403 with an empty AND a full payload, and GET /up never opens a DB
#      connection (3 requests, 0 new "connection authorized" lines).
# 19:  reuse OFF vs ON over 10 consecutive GET /api/health (all 200):
#      DB_PERSISTENT=false logs >= 10 "connection authorized" lines on the
#      local SSL postgres, DB_PERSISTENT=true logs exactly 1, and
#      pg_stat_activity joined with pg_stat_ssl shows ONE client backend
#      (ssl=true, state=idle) whose pid AND backend_start are identical
#      after the first and after the tenth request.
# 20:  two mock users (own tokens, own bots) share the single SSL connection
#      without data leaking (A -> B -> A, same pid, +0 new connections), and
#      a request that dies mid-transaction — uncaught exception or abrupt
#      exit(1) past terminating() — leaves NO open transaction and NO
#      uncommitted rows for the next request on the reused connection
#      (temporary fixture in public/, deleted right after the case).
# 21:  dropping the reused connection from the server side
#      (pg_terminate_backend) is recovered transparently: the next
#      /api/health is 200 on a NEW pid (ssl=true) and the request after
#      that reuses that new pid again.
#
# Every HTTP request of these cases goes through nginx -> php-fpm with the
# pool forced to a single static child (pm = static, pm.max_children = 1),
# so all requests provably land on the same FPM process — the unit of
# connection reuse. Postgres runs with ssl=on + log_connections=on +
# log_disconnections=on; connection counts are taken as log-line watermarks
# so boot/migration/psql connections never pollute a measurement.
if docker image inspect "$IMAGE" >/dev/null 2>&1; then
  NET18="cf-tdd-net18-$$"
  docker network create "$NET18" >/dev/null
  PG18_CID="$(docker run -d --name "cf-tdd-pg18-$$" --network "$NET18" \
    -e POSTGRES_HOST_AUTH_METHOD=trust \
    pgvector/pgvector:pg16 sh -c 'openssl req -new -x509 -days 1 -nodes -subj "/CN=tdd18" -out /tmp/server.crt -keyout /tmp/server.key && cp /tmp/server.crt /var/lib/postgresql/server.crt && cp /tmp/server.key /var/lib/postgresql/server.key && chown postgres:postgres /var/lib/postgresql/server.crt /var/lib/postgresql/server.key && chmod 600 /var/lib/postgresql/server.key && chmod 644 /var/lib/postgresql/server.crt && exec docker-entrypoint.sh postgres -c ssl=on -c ssl_cert_file=/var/lib/postgresql/server.crt -c ssl_key_file=/var/lib/postgresql/server.key -c log_connections=on -c log_disconnections=on')"
  APP18A_CID=""; APP18B_CID=""; APP18C_CID=""; APP22_CID=""
  trap 'rm -rf "$WORK"; docker rm -f "$CID" "$APP16_CID" "$PG16_CID" "$PG18_CID" "$APP18A_CID" "$APP18B_CID" "$APP18C_CID" "$APP22_CID" >/dev/null 2>&1; docker network rm "$NET16" "$NET18" >/dev/null 2>&1; [ "$IMAGE_BUILT_BY_TEST" = "1" ] && docker rmi "$IMAGE" >/dev/null 2>&1; exit "$FINAL"' EXIT

  pg18_ready=0
  for i in $(seq 1 60); do
    if docker exec "$PG18_CID" pg_isready -h localhost -U postgres >/dev/null 2>&1; then
      sleep 2
      if docker exec "$PG18_CID" pg_isready -h localhost -U postgres >/dev/null 2>&1; then pg18_ready=1; break; fi
    fi
    sleep 1
  done

  if [ "$pg18_ready" = "1" ]; then
    psql18() { docker exec "$PG18_CID" psql -U postgres -tAc "$1"; }
    pg_auth18() { docker logs "$PG18_CID" 2>&1 | grep -c 'connection authorized' || true; }
    # live client backends over TCP with SSL state; excludes our unix-socket psql probes
    pg_client_rows18() { psql18 "select a.pid||'|'||s.ssl||'|'||a.state||'|'||a.backend_start from pg_stat_activity a join pg_stat_ssl s using (pid) where a.datname='postgres' and a.backend_type='client backend' and a.client_addr is not null"; }
    code_of18() { docker exec "$1" curl -s -o /dev/null -w '%{http_code}' "${@:2}"; }

    APP_KEY18="base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
    FPM_ONE_CHILD='sed -i -e "s/^pm = dynamic/pm = static/" -e "s/^pm.max_children = .*/pm.max_children = 1/" /usr/local/etc/php-fpm.d/www.conf && exec /usr/local/bin/entrypoint.sh'
    common_env=(-e APP_ENV=staging -e FILESYSTEM_DISK=local -e CACHE_STORE=file -e SESSION_DRIVER=cookie \
      -e DB_CONNECTION=pgsql -e QUEUE_CONNECTION=database -e DB_SSLMODE=require \
      -e REGISTRATION_OPEN=false -e ENABLE_SCHEDULER=false -e ENABLE_QUEUE_WORKERS=false \
      -e RUN_MIGRATIONS_ON_BOOT=true -e APP_KEY="$APP_KEY18" \
      -e DB_URL="postgresql://postgres@cf-tdd-pg18-$$:5432/postgres")
    APP18A_CID="$(docker run -d --name "cf-tdd-app18a-$$" --network "$NET18" "${common_env[@]}" -e DB_PERSISTENT=false --entrypoint sh "$IMAGE" -c "$FPM_ONE_CHILD")"

    wait_up18() {
      for i in $(seq 1 120); do
        docker exec "$1" sh -c 'curl -sf http://127.0.0.1:8080/up >/dev/null 2>&1' && return 0
        sleep 1
      done
      return 1
    }
    # Shared hooks probe (one PHP fixture, written into whichever container
    # is passed): the response body is 1 when the cleanup hooks are
    # registered in that real FPM child, 0 when the guard kept them off.
    write_hooks_probe_fixture() {
      docker exec -i "$1" sh -c 'cat > /var/www/html/public/_test_hooks.php' <<'PHP'
<?php
// Temporary round-4 test fixture (entrypoint.test.sh cases 18b-5/18c).
// Deleted by the test right after use; never committed to the repo.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo App\Support\PostgresPersistentConnection::cleanupHooksRegistered() ? '1' : '0';
PHP
    }
    if ! wait_up18 "$APP18A_CID"; then
      fail "case18-21 staging container (persistent=off) did not come up in time"
    fi

    # ---- Case 19 (OFF half): every /api/health opens its own connection ----
    WM19_OFF0="$(pg_auth18)"
    off19_all200=1
    for i in $(seq 1 10); do
      [ "$(code_of18 "$APP18A_CID" http://127.0.0.1:8080/api/health)" = "200" ] || off19_all200=0
    done
    sleep 2
    WM19_OFF1="$(pg_auth18)"
    DELTA19_OFF=$((WM19_OFF1 - WM19_OFF0))
    if [ "$off19_all200" = "1" ] && [ "$DELTA19_OFF" -ge 10 ]; then
      ok "case19a persistent OFF: 10/10 health 200, $DELTA19_OFF new connections authorized (>= 10)"
    else
      fail "case19a persistent OFF must open a fresh connection per request (health all 200: $off19_all200, new connections: $DELTA19_OFF)"
    fi

    # ---- Case 18b + 19 (ON half) + 20 + 21 run on the persistent=true container ----
    # CLOUDFLARE_CONTAINER=true simulates the Worker forwarding its own
    # marker (src/index.ts containerEnv) into the container env — staging
    # behind the Worker looks exactly like this. 18c below runs WITHOUT it.
    APP18B_CID="$(docker run -d --name "cf-tdd-app18b-$$" --network "$NET18" "${common_env[@]}" -e DB_PERSISTENT=true -e CLOUDFLARE_CONTAINER=true --entrypoint sh "$IMAGE" -c "$FPM_ONE_CHILD")"
    if ! wait_up18 "$APP18B_CID"; then
      fail "case18b staging container (persistent=on) did not come up in time"
    fi

    # 18b-1: entrypoint boot log proves the forwarded env reached the container.
    # Capture docker logs first (piping directly to `grep -q` under
    # `set -o pipefail` can fail with SIGPIPE=141 when grep exits early) and
    # poll briefly in case the container log driver flushes behind /up.
    LOGS18B=""
    boot18b_ok=0
    for i in $(seq 1 5); do
      LOGS18B="$(docker logs "$APP18B_CID" 2>&1 || true)"
      if grep -qF 'boot: app_env=staging registration_open=false db_persistent=true' <<<"$LOGS18B"; then
        boot18b_ok=1
        break
      fi
      sleep 1
    done
    if [ "$boot18b_ok" = "1" ]; then
      ok "case18b boot log: app_env=staging registration_open=false db_persistent=true"
    else
      BOOT18B_LINE="$(grep -m1 '^boot:' <<<"$LOGS18B" || true)"
      fail "case18b boot log must report app_env=staging registration_open=false db_persistent=true (got: '${BOOT18B_LINE:-<none>}')"
    fi

    # 18b-2: CLI process keeps ATTR_PERSISTENT off (config:cache ran in CLI;
    # the injection must be runtime-only for HTTP)
    CLI18="$(docker exec "$APP18B_CID" php artisan tinker --execute="echo var_export(config('database.connections.pgsql.persistent'), true).'|'.var_export(config('database.connections.pgsql.options'), true);" 2>/dev/null || true)"
    if [[ "$CLI18" == true\|* ]] && [[ "$CLI18" != *"12 =>"* ]]; then
      ok "case18b CLI (tinker): persistent=true in config but no PDO::ATTR_PERSISTENT (12) in options"
    else
      fail "case18b CLI must see persistent config on WITHOUT PDO::ATTR_PERSISTENT in options; got: $CLI18"
    fi

    # 18b-3: registration closed with an empty AND a full payload
    REG18_EMPTY="$(code_of18 "$APP18B_CID" -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:8080/api/auth/register)"
    REG18_FULL="$(code_of18 "$APP18B_CID" -X POST -H 'Content-Type: application/json' -d '{"name":"Local Test","email":"case18@test.local","password":"local-test-only-123","password_confirmation":"local-test-only-123"}' http://127.0.0.1:8080/api/auth/register)"
    if [ "$REG18_EMPTY" = "403" ] && [ "$REG18_FULL" = "403" ]; then
      ok "case18b POST /api/auth/register -> 403 (empty and full payload)"
    else
      fail "case18b register must be 403 with empty and full payload (got $REG18_EMPTY / $REG18_FULL)"
    fi

    # 18b-4: /up must not open any DB connection (cleanup hooks stay passive)
    WM18_UP0="$(pg_auth18)"
    up18_all200=1
    for i in $(seq 1 3); do
      [ "$(code_of18 "$APP18B_CID" http://127.0.0.1:8080/up)" = "200" ] || up18_all200=0
    done
    sleep 1
    WM18_UP1="$(pg_auth18)"
    DELTA18_UP=$((WM18_UP1 - WM18_UP0))
    if [ "$up18_all200" = "1" ] && [ "$DELTA18_UP" = "0" ]; then
      ok "case18b 3x GET /up -> 200 with 0 new connections authorized"
    else
      fail "case18b /up must stay DB-free (all 200: $up18_all200, new connections: $DELTA18_UP)"
    fi

    # 18b-5: the five-signal guard must REGISTER the cleanup hooks in the
    # real FPM child (all signals true here). Temporary probe fixture,
    # deleted right after the case (same pattern as 20c); 18c reuses the
    # same probe and must report 0 (guard closed without the marker).
    write_hooks_probe_fixture "$APP18B_CID"
    HOOKS18B="$(docker exec "$APP18B_CID" sh -c 'curl -s http://127.0.0.1:8080/_test_hooks.php')"
    if [ "$HOOKS18B" = "1" ]; then
      ok "case18b hooks probe: cleanup hooks REGISTERED in the real FPM child (all 5 signals true)"
    else
      fail "case18b hooks probe must report registered=1 in the real FPM child; got: '$HOOKS18B'"
    fi

    # ---- Case 19 (ON half): ONE persistent connection across 10 requests ----
    WM19_ON0="$(pg_auth18)"
    on19_codes=""
    for i in $(seq 1 10); do on19_codes="$on19_codes $(code_of18 "$APP18B_CID" http://127.0.0.1:8080/api/health)"; done
    sleep 2
    WM19_ON1="$(pg_auth18)"
    DELTA19_ON=$((WM19_ON1 - WM19_ON0))
    # psql probes run AFTER the watermark close so their own TCP connections
    # are never counted inside the measurement window.
    ROWS19_A="$(pg_client_rows18)"
    ROWS19_B="$(pg_client_rows18)"
    NROWS19_A="$(grep -c . <<<"$ROWS19_A" || true)"; NROWS19_B="$(grep -c . <<<"$ROWS19_B" || true)"
    if [ "$on19_codes" = " 200 200 200 200 200 200 200 200 200 200" ] \
      && [ "$DELTA19_ON" = "1" ] \
      && [ "$NROWS19_A" = "1" ] && [[ "$ROWS19_A" == *'|true|idle|'* ]] \
      && [ "$ROWS19_A" = "$ROWS19_B" ]; then
      ok "case19b persistent ON: 10/10 health 200, exactly 1 new connection, single ssl idle backend with same pid+backend_start ($(echo "$ROWS19_A" | cut -d'|' -f1,4))"
    else
      fail "case19b persistent ON must reuse ONE connection (codes:$on19_codes, new connections: $DELTA19_ON, rows before/after: '$ROWS19_A' / '$ROWS19_B')"
    fi

    # ---- Case 20: two mock users on the shared connection + mid-transaction death ----
    # Seeding runs as a plain php script (tinker's stdout formatting proved
    # flaky without a TTY across runs); same bootstrap as the abort fixture.
    docker exec -i "$APP18B_CID" sh -c 'cat > /tmp/seed20.php' <<'PHP'
<?php

// Temporary round-4 test fixture (entrypoint.test.sh case 20 seed).
// Deleted by the test right after the case; never committed to the repo.
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$a = new App\Models\User();
$a->name = 'Isolation User A';
$a->email = 'case20-a@test.local';
$a->password = Hash::make('local-test-only-123');
$a->role = 'owner';   // accessibleBots() must return the user's own bots
$a->save();

$ba = new App\Models\Bot();
$ba->user_id = $a->id;
$ba->name = 'isolation-bot-a';
$ba->status = 'active';
$ba->channel_type = 'demo';
$ba->save();

$b = new App\Models\User();
$b->name = 'Isolation User B';
$b->email = 'case20-b@test.local';
$b->password = Hash::make('local-test-only-123');
$b->role = 'owner';
$b->save();

$bb = new App\Models\Bot();
$bb->user_id = $b->id;
$bb->name = 'isolation-bot-b';
$bb->status = 'active';
$bb->channel_type = 'demo';
$bb->save();

file_put_contents('/tmp/tok_a', $a->createToken('case20-a')->plainTextToken);
file_put_contents('/tmp/tok_b', $b->createToken('case20-b')->plainTextToken);

// Done marker: tinker's stdout formatting is not stable without a TTY,
// so the test asserts on this file instead of the output.
file_put_contents('/tmp/seed20_done', '1');
PHP
    SEED20_ERR="$(docker exec "$APP18B_CID" php /tmp/seed20.php 2>&1 || true)"
    if [ "$(docker exec "$APP18B_CID" sh -c 'cat /tmp/seed20_done 2>/dev/null' || true)" = "1" ]; then
      ok "case20 seed: 2 mock users + bots + tokens created"
    else
      fail "case20 seeding mock users failed; script output: $(echo "$SEED20_ERR" | tail -3)"
    fi

    ROWS20_BEFORE="$(pg_client_rows18)"
    PID20_BEFORE="$(cut -d'|' -f1 <<<"$ROWS20_BEFORE")"
    WM20_0="$(pg_auth18)"

    user_a_hit()   { docker exec "$APP18B_CID" sh -c 'curl -s -o /tmp/ra -w "%{http_code}" -H "Authorization: Bearer $(cat /tmp/tok_a)" http://127.0.0.1:8080/api/auth/user'; }
    user_a_iso()   { docker exec "$APP18B_CID" sh -c 'grep -q isolation-bot-a /tmp/ra && grep -q case20-a /tmp/ra && ! grep -q isolation-bot-b /tmp/ra'; }
    user_b_hit()   { docker exec "$APP18B_CID" sh -c 'curl -s -o /tmp/rb -w "%{http_code}" -H "Authorization: Bearer $(cat /tmp/tok_b)" http://127.0.0.1:8080/api/auth/user'; }
    user_b_iso()   { docker exec "$APP18B_CID" sh -c 'grep -q isolation-bot-b /tmp/rb && grep -q case20-b /tmp/rb && ! grep -q isolation-bot-a /tmp/rb'; }
    bots_a_hit()   { docker exec "$APP18B_CID" sh -c 'curl -s -o /tmp/rba -w "%{http_code}" -H "Authorization: Bearer $(cat /tmp/tok_a)" http://127.0.0.1:8080/api/bots'; }
    bots_a_iso()   { docker exec "$APP18B_CID" sh -c 'grep -q isolation-bot-a /tmp/rba && ! grep -q isolation-bot-b /tmp/rba'; }

    UA1="$(user_a_hit)";   UA1_ISO=$(user_a_iso && echo ok || echo no)
    UB1="$(user_b_hit)";   UB1_ISO=$(user_b_iso && echo ok || echo no)
    UA2="$(user_a_hit)";   UA2_ISO=$(user_a_iso && echo ok || echo no)
    BA1="$(bots_a_hit)";   BA1_ISO=$(bots_a_iso && echo ok || echo no)
    sleep 2
    WM20_1="$(pg_auth18)"
    DELTA20=$((WM20_1 - WM20_0))
    ROWS20_AFTER="$(pg_client_rows18)"
    if [ "$UA1" = "200" ] && [ "$UA1_ISO" = "ok" ] \
      && [ "$UB1" = "200" ] && [ "$UB1_ISO" = "ok" ] \
      && [ "$UA2" = "200" ] && [ "$UA2_ISO" = "ok" ] \
      && [ "$BA1" = "200" ] && [ "$BA1_ISO" = "ok" ] \
      && [ "$DELTA20" = "0" ] && [ "$ROWS20_AFTER" = "$ROWS20_BEFORE" ]; then
      ok "case20a isolation A->B->A on ONE connection: all 200, own data only, +0 connections, same pid+backend_start"
    else
      fail "case20a isolation must hold on the reused connection (A: $UA1/$UA1_ISO, B: $UB1/$UB1_ISO, A2: $UA2/$UA2_ISO, bots A: $BA1/$BA1_ISO, +connections: $DELTA20, rows '$ROWS20_BEFORE' -> '$ROWS20_AFTER')"
    fi

    # 20b: request dies mid-transaction — uncaught exception AND abrupt exit
    docker exec -i "$APP18B_CID" sh -c 'cat > /var/www/html/public/_test_txn_abort.php' <<'PHP'
<?php

// Temporary round-4 test fixture (entrypoint.test.sh case 20b).
// Deleted by the test right after the case; never committed to the repo.
$mode = $_GET['mode'] ?? 'exception';
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

Illuminate\Support\Facades\DB::beginTransaction();
Illuminate\Support\Facades\DB::table('users')->insert([
    'name' => 'txn-abort-dummy',
    'email' => 'txn-abort-dummy@test.local',
    'password' => 'local-test-only',
]);
if ($mode === 'exit_open') {
    // 20d: leave the transaction OPEN and HEALTHY (never aborted by 1/0),
    // one row uncommitted, then exit abruptly — the cleanup must roll it
    // back so the reused connection stays clean for the next request.
    file_put_contents('/tmp/case20_exit_open_marker', '1');
    exit(1);
}
try {
    // Abort the transaction (division by zero -> aborted tx state)
    Illuminate\Support\Facades\DB::statement('SELECT 1/0');
} catch (Throwable $e) {
    if ($mode === 'exit') {
        // marker = direct proof this exit path ran (PHP prints no warning
        // for exit(); the test asserts this file exists right after)
        file_put_contents('/tmp/case20_exit_marker', '1');
        exit(1);   // skips terminating(); only register_shutdown_function() runs
    }
    throw $e;      // uncaught -> fatal 500, shutdown function still runs
}
PHP
    for mode20 in exception exit; do
      ABORT20_CODE="$(docker exec "$APP18B_CID" curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8080/_test_txn_abort.php?mode=$mode20")"
      sleep 2
      # exit(1) proof: the fixture writes a marker file right before exit,
      # so a present marker proves the abrupt-exit path actually ran
      if [ "$mode20" = "exit" ]; then
        ABORT20_PROOF="$(docker exec "$APP18B_CID" sh -c 'cat /tmp/case20_exit_marker 2>/dev/null' || true)"
        [ -z "$ABORT20_PROOF" ] && ABORT20_PROOF=0
      else
        ABORT20_PROOF="$ABORT20_CODE"
      fi
      REC20_HEALTH="$(code_of18 "$APP18B_CID" http://127.0.0.1:8080/api/health)"
      REC20_USER="$(user_a_hit)"; REC20_ISO=$(user_a_iso && echo ok || echo no)
      ROWS20_REC="$(pg_client_rows18)"
      DUMMY20="$(psql18 "select count(*) from users where email='txn-abort-dummy@test.local'")"
      P2502_20="$(docker exec "$APP18B_CID" sh -c 'grep -c "25P02" /var/www/html/storage/logs/laravel.log 2>/dev/null' || true)"
      [ -z "$P2502_20" ] && P2502_20=0
      if [ "$REC20_HEALTH" = "200" ] \
        && [ "$REC20_USER" = "200" ] && [ "$REC20_ISO" = "ok" ] \
        && [ "$ROWS20_REC" = "$ROWS20_BEFORE" ] \
        && [ "$DUMMY20" = "0" ] \
        && [ "$P2502_20" = "0" ] \
        && { { [ "$mode20" = "exception" ] && [ "$ABORT20_CODE" = "500" ]; } || { [ "$mode20" = "exit" ] && [ "$ABORT20_PROOF" = "1" ]; }; }; then
        ok "case20b mode=$mode20: request died mid-transaction (proof: $ABORT20_PROOF), next health+user 200 on the SAME pid, no uncommitted row, no 25P02"
      else
        fail "case20b mode=$mode20 recovery must hold (abort: $ABORT20_CODE, proof: $ABORT20_PROOF, health: $REC20_HEALTH, user: $REC20_USER/$REC20_ISO, rows '$ROWS20_REC', dummy rows: $DUMMY20, 25P02 count: $P2502_20)"
      fi
    done

    # 20d: abrupt exit with a HEALTHY still-open transaction (NOT aborted by
    # 1/0) holding one uncommitted row — separate from the 20b aborted
    # cases. The cleanup must roll it back: the next request on the reused
    # connection sees none of it (marker file = direct proof the exit path
    # ran while the transaction was still open and healthy).
    ABORT20_CODE_D="$(docker exec "$APP18B_CID" curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8080/_test_txn_abort.php?mode=exit_open")"
    sleep 2
    OPEN_PROOF20="$(docker exec "$APP18B_CID" sh -c 'cat /tmp/case20_exit_open_marker 2>/dev/null' || true)"
    [ -z "$OPEN_PROOF20" ] && OPEN_PROOF20=0
    REC20_HEALTH_D="$(code_of18 "$APP18B_CID" http://127.0.0.1:8080/api/health)"
    REC20_USER_D="$(user_a_hit)"; REC20_ISO_D=$(user_a_iso && echo ok || echo no)
    ROWS20_REC_D="$(pg_client_rows18)"
    DUMMY20_D="$(psql18 "select count(*) from users where email='txn-abort-dummy@test.local'")"
    P2502_20_D="$(docker exec "$APP18B_CID" sh -c 'grep -c "25P02" /var/www/html/storage/logs/laravel.log 2>/dev/null' || true)"
    [ -z "$P2502_20_D" ] && P2502_20_D=0
    if [ "$OPEN_PROOF20" = "1" ] \
      && [ "$REC20_HEALTH_D" = "200" ] \
      && [ "$REC20_USER_D" = "200" ] && [ "$REC20_ISO_D" = "ok" ] \
      && [ "$ROWS20_REC_D" = "$ROWS20_BEFORE" ] \
      && [ "$DUMMY20_D" = "0" ] \
      && [ "$P2502_20_D" = "0" ]; then
      ok "case20d exit with HEALTHY open transaction (proof: $OPEN_PROOF20, http $ABORT20_CODE_D): rolled back, next health+user 200 on same pid+backend_start ('$ROWS20_REC_D'), no uncommitted row, no 25P02"
    else
      fail "case20d recovery must hold (proof: $OPEN_PROOF20, http: $ABORT20_CODE_D, health: $REC20_HEALTH_D, user: $REC20_USER_D/$REC20_ISO_D, rows '$ROWS20_REC_D' vs '$ROWS20_BEFORE', dummy rows: $DUMMY20_D, 25P02 count: $P2502_20_D)"
    fi

    docker exec "$APP18B_CID" rm -f /var/www/html/public/_test_txn_abort.php /var/www/html/public/_test_hooks.php /tmp/seed20.php /tmp/seed20_done /tmp/case20_exit_marker /tmp/case20_exit_open_marker
    if [ "$(docker exec "$APP18B_CID" sh -c '[ -f /var/www/html/public/_test_txn_abort.php ] && echo exists || echo gone')" = "gone" ]; then
      ok "case20c temporary transaction-abort fixture deleted from the container"
    else
      fail "case20c temporary fixture must be deleted after the case"
    fi

    # ---- Case 21: server drops the connection; next request reconnects transparently ----
    ROWS21_0="$(pg_client_rows18)"
    PID21_BEFORE="$(cut -d'|' -f1 <<<"$ROWS21_0")"
    docker exec "$PG18_CID" psql -U postgres -c "SELECT pg_terminate_backend($PID21_BEFORE);" >/dev/null
    sleep 2
    HEALTH21_1="$(code_of18 "$APP18B_CID" http://127.0.0.1:8080/api/health)"
    sleep 1
    ROWS21_1="$(pg_client_rows18)"
    PID21_NEW="$(cut -d'|' -f1 <<<"$ROWS21_1")"
    HEALTH21_2="$(code_of18 "$APP18B_CID" http://127.0.0.1:8080/api/health)"
    sleep 1
    ROWS21_2="$(pg_client_rows18)"
    if [ "$HEALTH21_1" = "200" ] \
      && [ "$(grep -c . <<<"$ROWS21_1" || true)" = "1" ] && [[ "$ROWS21_1" == *'|true|idle|'* ]] \
      && [ -n "$PID21_NEW" ] && [ "$PID21_NEW" != "$PID21_BEFORE" ] \
      && [ "$HEALTH21_2" = "200" ] \
      && [ "$ROWS21_2" = "$ROWS21_1" ]; then
      ok "case21 pg_terminate_backend($PID21_BEFORE) recovered: health 200 on NEW pid $PID21_NEW (ssl idle), reused again after"
    else
      fail "case21 must reconnect transparently (health: $HEALTH21_1/$HEALTH21_2, pid before: $PID21_BEFORE, rows after: '$ROWS21_1' / '$ROWS21_2')"
    fi

    # ---- Case 18c: Railway-like staging (flag on, NO container marker) stays OFF ----
    # Same staging + pgsql + PHP-FPM + DB_PERSISTENT=true as 18b, but
    # WITHOUT CLOUDFLARE_CONTAINER: the guard must keep the persistent
    # option AND the cleanup hooks off (this is what protects production /
    # Railway when someone sets the flag there by mistake).
    APP18C_CID="$(docker run -d --name "cf-tdd-app18c-$$" --network "$NET18" "${common_env[@]}" -e DB_PERSISTENT=true --entrypoint sh "$IMAGE" -c "$FPM_ONE_CHILD")"
    if ! wait_up18 "$APP18C_CID"; then
      fail "case18c container (persistent=true, no container marker) did not come up in time"
    fi
    write_hooks_probe_fixture "$APP18C_CID"
    HOOKS18C="$(docker exec "$APP18C_CID" sh -c 'curl -s http://127.0.0.1:8080/_test_hooks.php')"
    WM18C0="$(pg_auth18)"
    off18c_all200=1
    for i in $(seq 1 10); do
      [ "$(code_of18 "$APP18C_CID" http://127.0.0.1:8080/api/health)" = "200" ] || off18c_all200=0
    done
    sleep 2
    WM18C1="$(pg_auth18)"
    DELTA18C=$((WM18C1 - WM18C0))
    if [ "$off18c_all200" = "1" ] && [ "$DELTA18C" -ge 10 ]; then
      ok "case18c persistent WITHOUT container marker (Railway-like staging): 10/10 health 200, $DELTA18C new connections (>= 10) — reuse stays OFF"
    else
      fail "case18c must keep reuse OFF without the container marker (health all 200: $off18c_all200, new connections: $DELTA18C, hooks probe: '$HOOKS18C')"
    fi
    if [ "$HOOKS18C" = "0" ]; then
      ok "case18c hooks probe: cleanup hooks NOT installed in the real FPM child (guard closed without the marker)"
    else
      fail "case18c hooks probe must report registered=0 without the container marker; got: '$HOOKS18C'"
    fi
    docker exec "$APP18C_CID" rm -f /var/www/html/public/_test_hooks.php
  else
    fail "case18-21 local SSL postgres did not become ready in time"
  fi
fi

# ---- Case 22 (real image): merged Reverb runs on 8081 alongside nginx/php-fpm on 8080 ----
if docker image inspect "$IMAGE" >/dev/null 2>&1; then
  MSYS_NO_PATHCONV=1
  export MSYS_NO_PATHCONV
  APP22_CID="$(docker run -d --name "cf-tdd-app22-$$" \
    -e APP_ENV=staging \
    -e APP_KEY="base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=" \
    -e BROADCAST_CONNECTION=reverb \
    -e CACHE_STORE=file \
    -e FILESYSTEM_DISK=local \
    -e ENABLE_SCHEDULER=false \
    -e ENABLE_QUEUE_WORKERS=false \
    -e RUN_MIGRATIONS_ON_BOOT=false \
    -e REVERB_APP_ID=123456 \
    -e REVERB_APP_KEY=staging-dummy-key \
    -e REVERB_APP_SECRET=staging-dummy-secret \
    -e REVERB_HOST=127.0.0.1 \
    -e REVERB_PORT=8081 \
    -e REVERB_SCHEME=http \
    -e REVERB_SCALING_ENABLED=false \
    -e REVERB_ALLOWED_ORIGINS=cf-app.botjao.com \
    "$IMAGE")"
  HTTP8080_22=""
  HTTP8081_22=""
  for i in $(seq 1 40); do
    HTTP8080_22="$(docker exec "$APP22_CID" sh -c "curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/up" 2>/dev/null || echo 000)"
    HTTP8081_22="$(docker exec "$APP22_CID" sh -c "curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8081/up" 2>/dev/null || echo 000)"
    if [ "$HTTP8080_22" = "200" ] && [ "$HTTP8081_22" = "200" ]; then
      break
    fi
    sleep 1
  done
  if [ "$HTTP8080_22" = "200" ] && [ "$HTTP8081_22" = "200" ]; then
    ok "case22c real image answers 200 on both 127.0.0.1:8080/up and 127.0.0.1:8081/up"
  else
    fail "case22c expected 200 on 8080/up and 8081/up (got 8080='$HTTP8080_22', 8081='$HTTP8081_22')"
  fi

  REVERB_PID22="$(docker exec "$APP22_CID" sh -c "pgrep -u www-data -f 'reverb:start' 2>/dev/null | head -1" || true)"
  REVERB_HOME22=""
  if [ -n "$REVERB_PID22" ]; then
    REVERB_HOME22="$(docker exec -u www-data "$APP22_CID" sh -c "tr '\0' '\n' < '/proc/$REVERB_PID22/environ' 2>/dev/null | grep '^HOME=' | head -1" || true)"
  fi
  if [ -n "$REVERB_PID22" ] && [ "$REVERB_HOME22" = "HOME=/tmp" ]; then
    ok "case22d reverb:start runs as www-data (pid=$REVERB_PID22) with $REVERB_HOME22"
  else
    fail "case22d reverb:start must run as www-data with HOME=/tmp (pid='${REVERB_PID22:-<none>}', home='${REVERB_HOME22:-<none>}')"
  fi

  PROBE22="$(docker exec -u www-data "$APP22_CID" sh -c 'php artisan tinker --execute="echo json_encode((new \App\Services\Health\RealtimeHealthProbe)->check());"' 2>/dev/null || true)"
  if [[ "$PROBE22" == *'"live":true'* ]]; then
    ok "case22e RealtimeHealthProbe check() returns live:true over loopback 127.0.0.1:8081"
  else
    fail "case22e RealtimeHealthProbe check() must return '"live":true'; got: '$PROBE22'"
  fi
  docker rm -f "$APP22_CID" >/dev/null 2>&1 || true
  APP22_CID=""
fi

FINAL=$FAILURES
if [ "$FAILURES" -eq 0 ]; then
  echo "ALL ENTRYPOINT TESTS PASSED"
  exit 0
else
  echo "$FAILURES ENTRYPOINT TEST(S) FAILED"
  exit 1
fi
