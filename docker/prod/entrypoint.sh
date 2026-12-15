#!/bin/sh
# N4: Prod - dựng cache cấu hình, route, event từ biến môi trường của container rồi mới chạy lệnh chính
# (php-fpm, queue:work, schedule:work). Không có tệp .env trong image: mọi cấu hình lấy từ compose.
set -e
cd /var/www/html
php artisan config:cache --no-interaction >/dev/null
php artisan route:cache --no-interaction >/dev/null
php artisan event:cache --no-interaction >/dev/null
exec "$@"
