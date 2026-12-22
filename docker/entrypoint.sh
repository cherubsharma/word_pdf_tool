#!/bin/sh
# =============================================================
# Docker entrypoint for DocuLite (Laravel 12 + LibreOffice)
#
# Responsibilities (by design — intentionally minimal):
#   1. Abort immediately if APP_KEY is missing
#   2. Run Laravel's runtime preparation (config/route/view cache)
#   3. Create the PHP-FPM socket directory
#   4. Start PHP-FPM
#   5. Start Nginx in the foreground (keeps the container alive)
#
# DATABASE MIGRATIONS ARE NOT RUN HERE — this is intentional.
# Run migrations manually as a one-off job before or after deploy:
#
#   docker exec <container> php artisan migrate --force
#   -- or via Render shell --
#   php artisan migrate --force
#
# =============================================================

set -e  # exit immediately on any error

# -------------------------------------------------------------
# 1. Guard: APP_KEY must be present
#    Without it Laravel cannot decrypt sessions or cookies and
#    every request will fail with an encryption error.
# -------------------------------------------------------------
if [ -z "$APP_KEY" ]; then
    echo "[entrypoint] ERROR: APP_KEY environment variable is not set."
    echo "[entrypoint] Generate one with: php artisan key:generate --show"
    echo "[entrypoint] Then add it to your Render environment variables."
    exit 1
fi

# -------------------------------------------------------------
# 2. Laravel runtime preparation
#    These commands are safe to re-run on every container start.
#    They write to bootstrap/cache/ and storage/ which are
#    writable by www-data (set up in the Dockerfile).
#
#    Running as www-data keeps file ownership consistent.
# -------------------------------------------------------------
echo "[entrypoint] Caching Laravel configuration..."
php artisan config:cache  --no-interaction

echo "[entrypoint] Caching routes..."
php artisan route:cache   --no-interaction

echo "[entrypoint] Caching views..."
php artisan view:cache    --no-interaction

# Create the public/storage symlink if it doesn't exist.
# Required if any part of the app uses Storage::disk('public').
if [ ! -L /var/www/html/public/storage ]; then
    echo "[entrypoint] Creating storage symlink..."
    php artisan storage:link --no-interaction 2>/dev/null || true
fi

# -------------------------------------------------------------
# 3. PHP-FPM socket directory
#    The official PHP Docker image doesn't pre-create this dir.
#    Nginx expects the socket at /var/run/php/php8.2-fpm.sock
# -------------------------------------------------------------
mkdir -p /var/run/php
chown www-data:www-data /var/run/php

# -------------------------------------------------------------
# 4. Start PHP-FPM as a background daemon
#    -F = stay in the foreground (inside the daemon, not the shell)
#    We background it with & so we can continue to start Nginx.
# -------------------------------------------------------------
echo "[entrypoint] Starting PHP-FPM..."
php-fpm --daemonize

# Brief pause to allow PHP-FPM to create its socket before
# Nginx tries to connect to it on the first request.
sleep 1

# -------------------------------------------------------------
# 5. Start Nginx in the foreground
#    -g "daemon off;" keeps Nginx in the foreground so the
#    container stays alive and Docker can monitor the process.
# -------------------------------------------------------------
echo "[entrypoint] Starting Nginx..."
exec nginx -g "daemon off;"
