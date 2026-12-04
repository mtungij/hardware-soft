#!/usr/bin/env sh
set -e
umask 022

mkdir -p \
    storage/framework/cache \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache

if [ "${RUN_LARAVEL_CACHE:-true}" = "true" ]; then
    su -s /bin/sh www-data -c 'umask 077; php artisan config:cache' || true
    su -s /bin/sh www-data -c 'php artisan route:cache' || true
    su -s /bin/sh www-data -c 'php artisan view:cache' || true
fi

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force
fi

if [ "${RUN_SMS_WORKER:-false}" = "true" ] && [ "${1:-}" = "apache2-foreground" ]; then
    exec /usr/bin/supervisord -c /etc/supervisor/hardex-sms.conf
fi

exec "$@"
