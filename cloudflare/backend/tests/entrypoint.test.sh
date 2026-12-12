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
# Case 18a: wrangler.jsonc keeps env.staging.vars.REGISTRATION_OPEN="false"
#          permanently and the top-level (production) vars carry no
#          REGISTRATION_OPEN key at all (round 4: a CLI --var override does
#          not survive the next deploy that re-reads the file)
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

# ---- Case 18a: staging closes registration permanently in wrangler.jsonc (round 4) ----
# A CLI `--var REGISTRATION_OPEN:false` override only lasts until the next
# deploy reads the file's value again. The file itself must carry "false"
# for env.staging.vars (exactly one occurrence of the flag in the whole
# file), and the top-level (production) vars block must never carry the
# flag at all.
WJ="$HERE/wrangler.jsonc"
STAGING_REG_VALUE="$(awk '/"staging": \{/{f=1} f && /"REGISTRATION_OPEN"/{gsub(/"/, "", $2); print $2; exit}' "$WJ")"
TOP_VARS_REG_HITS="$(grep -cE '^  "vars":.*REGISTRATION_OPEN' "$WJ" || true)"
REG_OPEN_COUNT="$(grep -c '"REGISTRATION_OPEN"' "$WJ" || true)"
if [ "$REG_OPEN_COUNT" = "1" ] && [ "$STAGING_REG_VALUE" = "false" ] && [ "$TOP_VARS_REG_HITS" = "0" ]; then
  ok "case18a wrangler.jsonc: staging REGISTRATION_OPEN=\"false\", single occurrence, top-level vars carry none"
else
  fail "case18a staging REGISTRATION_OPEN must be \"false\" in wrangler.jsonc env.staging.vars (value '${STAGING_REG_VALUE:-<none>}', occurrences '$REG_OPEN_COUNT', top-level hits '$TOP_VARS_REG_HITS')"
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
    for pat in 'schedule:run' 'queue=llm,webhooks,default' 'queue=webhooks,default,low'; do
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

FINAL=$FAILURES
if [ "$FAILURES" -eq 0 ]; then
  echo "ALL ENTRYPOINT TESTS PASSED"
  exit 0
else
  echo "$FAILURES ENTRYPOINT TEST(S) FAILED"
  exit 1
fi
