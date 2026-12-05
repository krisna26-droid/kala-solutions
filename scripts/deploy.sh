#!/usr/bin/env bash
set -euo pipefail

ENV_FILE="${ENV_FILE:-.env.production}"
COMPOSE="docker compose -f docker-compose.prod.yml --env-file ${ENV_FILE}"

if [ ! -f "${ENV_FILE}" ]; then
    echo "ERROR: ${ENV_FILE} not found. Copy .env.production.example and fill production secrets first."
    exit 1
fi

if grep -q "REPLACE_" "${ENV_FILE}"; then
    echo "ERROR: ${ENV_FILE} still contains REPLACE_ placeholder values."
    exit 1
fi

if grep -q "^APP_DEBUG=true" "${ENV_FILE}"; then
    echo "ERROR: APP_DEBUG must be false in production."
    exit 1
fi

echo "==> [1/5] Building immutable production images (app + nginx)..."
${COMPOSE} build --pull

echo "==> [2/5] Starting core services (mysql, redis, app, nginx, queue, scheduler, reverb)..."
${COMPOSE} up -d --remove-orphans

echo "==> [3/5] Running database migrations..."
${COMPOSE} exec -T app php artisan migrate --force

echo "==> [4/5] Rebuilding Laravel production caches & recycling workers..."
${COMPOSE} exec -T app php artisan optimize:clear
${COMPOSE} exec -T app php artisan optimize
${COMPOSE} exec -T app php artisan queue:restart
${COMPOSE} exec -T reverb php artisan reverb:restart || true

echo "==> [5/5] Verifying health endpoint..."
sleep 2
${COMPOSE} exec -T nginx wget -qO- http://127.0.0.1/health/kala
echo ""
echo "Deployment complete."