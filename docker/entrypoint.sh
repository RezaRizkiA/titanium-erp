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

if [ "$1" = "frankenphp" ]; then
    php /app/artisan optimize
fi

exec "$@"
