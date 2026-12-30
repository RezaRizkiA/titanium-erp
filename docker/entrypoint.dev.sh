#!/bin/sh
set -e

mkdir -p \
    /app/storage/app/public \
    /app/storage/framework/cache/data \
    /app/storage/framework/sessions \
    /app/storage/framework/views \
    /app/storage/logs \
    /app/bootstrap/cache

if [ ! -L /app/public/storage ]; then
    rm -rf /app/public/storage
    ln -s /app/storage/app/public /app/public/storage
fi

if [ "$1" = "frankenphp" ] && [ -f /app/vendor/autoload.php ]; then
    php /app/artisan config:clear
    php /app/artisan route:clear
    php /app/artisan view:clear
fi

exec "$@"
