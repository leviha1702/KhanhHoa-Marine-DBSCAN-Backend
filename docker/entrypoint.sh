#!/bin/sh
# Chuẩn bị môi trường dev trước khi chạy php-fpm: cài vendor nếu thiếu, tạo APP_KEY, quyền ghi.
set -e
cd /var/www/html
[ -f .env ] || cp .env.example .env
[ -f vendor/autoload.php ] || composer install --no-interaction --prefer-dist
grep -q '^APP_KEY=base64' .env || php artisan key:generate --force
mkdir -p storage/framework/cache storage/framework/views storage/logs storage/api-docs
chmod -R ug+rwX storage bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true
exec "$@"
