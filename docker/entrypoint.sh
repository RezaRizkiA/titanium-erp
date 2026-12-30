#!/bin/sh
set -e

mkdir -p \
    /app/storage/app/public \
    /app/storage/framework/cache/data \
    /app/storage/framework/runtime \
    /app/storage/framework/sessions \
    /app/storage/framework/views \
    /app/storage/logs \
    /app/bootstrap/cache

php -r '
$flag = "/app/storage/framework/runtime/demo-resetting.json";
if (is_file($flag)) {
    $mtime = @filemtime($flag);
    if ($mtime !== false && (time() - $mtime) >= 300) {
        @unlink($flag);
    }
}
'

if [ ! -L /app/public/storage ]; then
    rm -rf /app/public/storage
    ln -s /app/storage/app/public /app/public/storage
fi

if [ "$1" = "frankenphp" ]; then
    php /app/artisan optimize
fi

exec "$@"
