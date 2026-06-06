#!/usr/bin/env sh
# docker-entrypoint.sh
# Boot sequence for the borrowing-service php-fpm container.
# - Waits for the DB to accept connections
# - Generates APP_KEY if missing
# - Caches config / routes / views (idempotent)
# - Runs migrations on first boot (controlled by env var)
# - Then executes the CMD (php-fpm by default)

set -e

cd /var/www

# ---- 1. Wait for DB ----------------------------------------------------------
# Skip when DB_HOST is empty (e.g. running artisan one-shot) or explicitly disabled.
if [ -n "${DB_HOST:-}" ] && [ "${WAIT_FOR_DB:-true}" = "true" ]; then
  DB_PORT="${DB_PORT:-3306}"
  echo "[entrypoint] waiting for ${DB_HOST}:${DB_PORT} ..."
  i=0
  until nc -z "${DB_HOST}" "${DB_PORT}" 2>/dev/null; do
    i=$((i+1))
    if [ "$i" -ge 60 ]; then
      echo "[entrypoint] DB still not reachable after 60s, continuing anyway"
      break
    fi
    sleep 1
  done
  echo "[entrypoint] DB reachable (or timed out)."
fi

# ---- 2. App key --------------------------------------------------------------
# Only generate if APP_KEY isn't already set in the .env / env vars.
if [ -z "${APP_KEY:-}" ] && [ -f ".env" ] && ! grep -qE '^APP_KEY=base64:' .env; then
  echo "[entrypoint] APP_KEY missing, generating..."
  php artisan key:generate --force || true
fi

# ---- 3. Storage symlink (safe to re-run) -------------------------------------
php artisan storage:link 2>/dev/null || true

# ---- 4. Cache config / routes / views ----------------------------------------
# Wrapped in `|| true` so a single broken config doesn't crash the container loop.
php artisan config:cache  || true
php artisan route:cache   || true
php artisan view:cache    || true

# ---- 5. Optional migrate on boot ---------------------------------------------
# Set RUN_MIGRATIONS=true in the friend's compose env to auto-run on first boot.
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  echo "[entrypoint] running migrations..."
  php artisan migrate --force || echo "[entrypoint] migrate failed (continuing)"
fi

# ---- 6. Hand off to the real command -----------------------------------------
echo "[entrypoint] starting: $*"
exec "$@"
