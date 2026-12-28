#!/bin/bash
# Safe Cloudflare deploy helper using cf CLI (never wrangler, never bare deploy).
# Requires explicit target (backend|frontend), mode (staging|live), and human confirmation.

set -euo pipefail

TARGET="${1:-}"
MODE="${2:-}"

if [[ "$TARGET" != "backend" && "$TARGET" != "frontend" ]] || [[ "$MODE" != "staging" && "$MODE" != "live" ]]; then
    echo "Usage: $0 <backend|frontend> <staging|live>" >&2
    exit 1
fi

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

echo "1. Checking cf authentication (read-only)..."
(cd "cloudflare/$TARGET" && npx cf auth whoami -m "$MODE")

if [ "$TARGET" = "frontend" ]; then
    echo "2. Building frontend SPA and syncing headers..."
    (cd frontend && npm run build)
    (cd cloudflare/frontend && npm run sync:headers)
fi

echo "3. Running dry-run..."
if [ "$TARGET" = "backend" ]; then
    (cd cloudflare/backend && npx cf deploy -m "$MODE" --containers-rollout immediate --durable-objects-code-update-mode immediate --dry-run)
else
    (cd cloudflare/frontend && npx cf deploy -m "$MODE" --dry-run)
fi

if [ "$MODE" = "live" ]; then
    echo ""
    echo "WARNING: Deploying to LIVE requires explicit owner approval."
    read -r -p "Type 'DEPLOY LIVE' to continue: " CONFIRM
    if [ "$CONFIRM" != "DEPLOY LIVE" ]; then
        echo "Aborted."
        exit 1
    fi
fi

echo "4. Deploying via npm run deploy:$MODE..."
(cd "cloudflare/$TARGET" && npm run "deploy:$MODE")

echo ""
echo "Post-deploy checks (wait 60-90s for /api/health/realtime):"
echo "  curl -sS https://api.botjao.com/api/health"
echo "  curl -sS https://api.botjao.com/api/health/realtime"
echo "  curl -sS https://www.botjao.com/health"
