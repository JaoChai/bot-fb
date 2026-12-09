#!/usr/bin/env bash
# Tests for cloudflare/backend/entrypoint.sh (dry-run mode, no Docker needed).
#
# Case 1: no flags -> scheduler + both queue workers autostart=false, no migrate (fail-closed)
# Case 2: ENABLE_SCHEDULER=true + ENABLE_QUEUE_WORKERS=true -> autostart=true everywhere,
#         config covers all 4 queues with --timeout=160
# Case 3: APP_ENV=production + FILESYSTEM_DISK=local -> refused (exit non-zero)
# Case 4: APP_ENV=production + FILESYSTEM_DISK=r2 -> allowed
# Case 5: Dockerfile.dockerignore keeps .env / .git / frontend / vendor / .worktrees out of the image
# Case 6: production guard matches APP_ENV case-insensitively (e.g. "Production")
# Case 7: APP_ENV=staging + flags true WITHOUT sentinel -> forced off (fail-closed)
# Case 8: APP_ENV=staging + flags true WITH sentinel -> flags stay on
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

# ---- Case 2: explicit true -> autostart everywhere, 4 queues, timeout 160 ---
OUT2="$WORK/case2"
SUMMARY2="$(run_dry "$OUT2" ENABLE_SCHEDULER=true ENABLE_QUEUE_WORKERS=true bash "$ENTRYPOINT")"
CONF2="$OUT2/supervisord.conf"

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
if grep -q "staging_guard=missing" <<<"$SUMMARY7" \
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
if grep -q "staging_guard=ok" <<<"$SUMMARY8" \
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

echo
if [ "$FAILURES" -eq 0 ]; then
  echo "ALL ENTRYPOINT TESTS PASSED"
  exit 0
else
  echo "$FAILURES ENTRYPOINT TEST(S) FAILED"
  exit 1
fi
