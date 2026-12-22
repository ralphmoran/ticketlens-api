#!/usr/bin/env bash
# deploy.sh — Idempotent production deploy for TicketLens backend
#
# Usage:
#   ./scripts/deploy.sh
#
# Prerequisites:
#   - Docker and docker compose v2 installed
#   - .env file present and filled in (cp .env.production.example .env)
#   - SSL cert and key at the paths specified by SSL_CERT_PATH / SSL_KEY_PATH in .env
#   - Frontend built on this host after git pull; the image and nginx read public/:
#       npm ci && npm run build -- --emptyOutDir=false
#     (keeping old hashed files avoids missing assets while the new image builds)
#
# Idempotency guarantees:
#   - `docker compose up -d` only restarts containers whose image changed
#   - nginx always restarts, to load a pulled nginx.conf
#   - `php artisan migrate --force` is a no-op when schema is current
#   - `config:cache` and `route:cache` are always safe to re-run
#   - Running this script on an already-healthy deployment is harmless

set -euo pipefail

COMPOSE_FILE="docker-compose.prod.yml"

echo "==> Pulling latest code"
git pull origin main

if [ ! -f public/build/manifest.json ]; then
  echo "✗ public/build/manifest.json is missing: run 'npm ci && npm run build -- --emptyOutDir=false' — aborting"
  exit 1
fi

echo "==> Building app image (no cache to pick up PHP/composer changes)"
docker compose -f "$COMPOSE_FILE" build --no-cache app

# Runs in the new image before `up`, so a failure leaves the old containers serving.
echo "==> Checking license signing"
docker compose -f "$COMPOSE_FILE" run --rm --no-deps app php artisan license:check-signing

echo "==> Starting / restarting services"
# --wait returns once services are running, and healthy where a healthcheck exists.
docker compose -f "$COMPOSE_FILE" up -d --wait --wait-timeout 180 || {
  echo "✗ Services did not become ready within 180s — aborting"
  docker compose -f "$COMPOSE_FILE" ps
  docker compose -f "$COMPOSE_FILE" logs --tail=50 app mysql redis scheduler
  exit 1
}

# nginx.conf is a single-file mount: only a restart picks up a pulled change.
docker compose -f "$COMPOSE_FILE" restart nginx

echo "==> Running database migrations"
docker compose -f "$COMPOSE_FILE" exec app php artisan migrate --force

echo "==> Rendering landing page with config prices"
docker compose -f "$COMPOSE_FILE" exec app php artisan landing:build

echo "==> Caching config and routes"
docker compose -f "$COMPOSE_FILE" exec app php artisan config:cache
docker compose -f "$COMPOSE_FILE" exec app php artisan route:cache

echo "==> Running health check"
# Ask the container, so the check targets the same APP_URL the app runs with.
APP_URL="$(docker compose -f "$COMPOSE_FILE" exec -T app printenv APP_URL)"
: "${APP_URL:?set APP_URL in .env}"
./scripts/healthcheck.sh "${APP_URL%/}/v1/health"

echo ""
echo "✓ Deploy complete."
