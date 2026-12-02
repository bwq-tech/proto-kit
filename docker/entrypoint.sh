#!/usr/bin/env sh
set -eu

cd /var/www/html

mkdir -p \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/testing \
    storage/framework/views \
    storage/logs \
    bootstrap/cache \
    /run/nginx

chown -R www-data:www-data storage bootstrap/cache

if [ "${AUTO_MIGRATE:-false}" = "true" ]; then
    echo "[entrypoint] Running database migrations..."
    attempt=1
    max_attempts=15
    until php artisan migrate --force --no-interaction; do
        if [ "$attempt" -ge "$max_attempts" ]; then
            echo "[entrypoint] Database migration failed after ${max_attempts} attempts."
            exit 1
        fi
        echo "[entrypoint] Waiting for MySQL (${attempt}/${max_attempts})..."
        attempt=$((attempt + 1))
        sleep 2
    done
fi

if [ "${APP_ENV:-production}" = "production" ]; then
    php artisan config:cache --no-interaction || true
    php artisan route:cache --no-interaction || true
    php artisan view:cache --no-interaction || true
else
    php artisan optimize:clear --no-interaction || true
fi

# Start PHP-FPM in background
php-fpm --nodaemonize &
FPM_PID=$!

# Start lightweight Laravel scheduler loop (runs 7-day soft-delete prune hourly)
(
    while true; do
        su -s /bin/sh www-data -c "php /var/www/html/artisan schedule:run --no-interaction" || true
        sleep 60
    done
) &
SCHEDULER_PID=$!

# Start Nginx in foreground
nginx -g "daemon off;" &
NGINX_PID=$!

shutdown() {
    echo "[entrypoint] Shutting down..."
    kill -TERM "$NGINX_PID" "$FPM_PID" "$SCHEDULER_PID" 2>/dev/null || true
    wait "$NGINX_PID" "$FPM_PID" 2>/dev/null || true
    exit 0
}

trap shutdown TERM INT QUIT

# Monitor critical processes (php-fpm & nginx)
while kill -0 "$FPM_PID" 2>/dev/null && kill -0 "$NGINX_PID" 2>/dev/null; do
    sleep 2
done

shutdown
