#!/bin/bash
# Safe Cloudflare deploy helper using cf CLI (never wrangler, never bare deploy).
# Requires explicit target (backend|frontend), mode (staging|live), CI gate, and confirmation.

set -euo pipefail

TARGET="${1:-}"
MODE="${2:-}"

if [[ "$TARGET" != "backend" && "$TARGET" != "frontend" ]] || [[ "$MODE" != "staging" && "$MODE" != "live" ]]; then
    echo "Usage: $0 <backend|frontend> <staging|live>" >&2
    exit 1
fi

parse_ci_json() {
    if command -v node >/dev/null 2>&1; then
        CI_JSON="$1" HEAD_SHA="$2" node -e '
            const raw = process.env.CI_JSON || "";
            const head = process.env.HEAD_SHA || "";
            let runs;
            try { runs = JSON.parse(raw); } catch (e) { console.log("error:invalid JSON from gh"); process.exit(0); }
            if (!Array.isArray(runs)) { console.log("error:unexpected gh output"); process.exit(0); }
            const matching = runs.filter(r => r && r.headSha === head);
            if (matching.length === 0) { console.log("missing:no ci.yml run found for " + head); process.exit(0); }
            const latest = matching[0];
            if (latest.status !== "completed") { console.log("pending:latest ci.yml run status is " + latest.status); process.exit(0); }
            if (latest.conclusion !== "success") { console.log("failed:latest ci.yml run conclusion is " + latest.conclusion); process.exit(0); }
            console.log("pass:ci.yml passed for " + head);
        '
    elif command -v python3 >/dev/null 2>&1 || command -v python >/dev/null 2>&1; then
        local pybin
        pybin="$(command -v python3 || command -v python)"
        CI_JSON="$1" HEAD_SHA="$2" "$pybin" -c '
import json, os, sys
raw = os.environ.get("CI_JSON", "")
head = os.environ.get("HEAD_SHA", "")
try:
    runs = json.loads(raw)
except Exception:
    print("error:invalid JSON from gh"); sys.exit(0)
if not isinstance(runs, list):
    print("error:unexpected gh output"); sys.exit(0)
matching = [r for r in runs if isinstance(r, dict) and r.get("headSha") == head]
if not matching:
    print("missing:no ci.yml run found for " + head); sys.exit(0)
latest = matching[0]
if latest.get("status") != "completed":
    print("pending:latest ci.yml run status is " + str(latest.get("status"))); sys.exit(0)
if latest.get("conclusion") != "success":
    print("failed:latest ci.yml run conclusion is " + str(latest.get("conclusion"))); sys.exit(0)
print("pass:ci.yml passed for " + head)
'
    else
        echo "error:neither node nor python found to parse gh JSON"
    fi
}

REPO_ROOT="$(git rev-parse --show-toplevel)"
cd "$REPO_ROOT"

echo "BotFacebook Cloudflare Deployment Helper ($TARGET / $MODE)"
echo "=========================================================="

if [ -n "$(git status --porcelain)" ]; then
    echo "ERROR: Working tree is not clean. Commit or stash changes first." >&2
    git status --short
    exit 1
fi

BRANCH="$(git branch --show-current)"
if [ "$MODE" = "live" ] && [ "$BRANCH" != "main" ]; then
    echo "ERROR: Live deploys must run from a clean main checkout (current: $BRANCH)." >&2
    exit 1
fi

HEAD_SHA="$(git rev-parse HEAD)"
echo "1. Checking GitHub Actions CI (ci.yml) for commit $HEAD_SHA..."
CI_STATUS="error"
CI_REASON=""

if ! command -v gh >/dev/null 2>&1; then
    CI_REASON="gh CLI not found"
elif CI_JSON="$(gh run list --workflow ci.yml --commit "$HEAD_SHA" --json headSha,status,conclusion --limit 20 2>&1)"; then
    if CI_CHECK_OUT="$(parse_ci_json "$CI_JSON" "$HEAD_SHA" 2>&1)"; then
        CI_STATUS="${CI_CHECK_OUT%%:*}"
        CI_REASON="${CI_CHECK_OUT#*:}"
    else
        CI_REASON="failed to parse CI status"
    fi
else
    CI_REASON="gh run list failed"
fi

if [ "$CI_STATUS" = "pass" ]; then
    echo "   OK: $CI_REASON"
else
    echo "   CI check did not pass: $CI_REASON" >&2
    if [ "$MODE" = "live" ]; then
        echo "ERROR: Live deploys require a completed successful ci.yml run for exact HEAD ($HEAD_SHA)." >&2
        exit 1
    fi
    if ! read -r -p "   Continue staging deploy anyway? (y/N) " REPLY; then
        echo ""
        echo "Aborted (EOF)." >&2
        exit 1
    fi
    if [[ ! "$REPLY" =~ ^[Yy]$ ]]; then
        echo "Aborted." >&2
        exit 1
    fi
fi

echo "2. Checking cf authentication (read-only)..."
(cd "cloudflare/$TARGET" && npx cf auth whoami -m "$MODE")

if [ "$TARGET" = "frontend" ]; then
    echo "3. Building frontend SPA and syncing headers..."
    (cd frontend && npm run build)
    (cd cloudflare/frontend && npm run sync:headers)
fi

echo "4. Running dry-run..."
if [ "$TARGET" = "backend" ]; then
    (cd cloudflare/backend && npx cf deploy -m "$MODE" --containers-rollout immediate --durable-objects-code-update-mode immediate --dry-run)
else
    (cd cloudflare/frontend && npx cf deploy -m "$MODE" --dry-run)
fi

if [ "$MODE" = "live" ]; then
    echo ""
    echo "WARNING: Deploying to LIVE requires explicit owner approval."
    if ! read -r -p "Type 'DEPLOY LIVE' to continue: " CONFIRM; then
        echo ""
        echo "Aborted (EOF)." >&2
        exit 1
    fi
    if [ "$CONFIRM" != "DEPLOY LIVE" ]; then
        echo "Aborted." >&2
        exit 1
    fi
fi

echo "5. Deploying via npm run deploy:$MODE..."
(cd "cloudflare/$TARGET" && npm run "deploy:$MODE")

echo ""
echo "Post-deploy checks (wait 60-90s for /api/health/realtime):"
echo "  curl -sS https://api.botjao.com/api/health"
echo "  curl -sS https://api.botjao.com/api/health/realtime"
echo "  curl -sS https://www.botjao.com/health"
