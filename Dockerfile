# Stage base: PHP 8.4 FPM + extension cần cho Laravel, MySQL, Redis.
FROM php:8.4-fpm-alpine AS base
COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis zip bcmath intl pcntl opcache
# Python phụ trợ: chỉ số F5.1 (python/metrics.py), đọc NetCDF4 F2.2 (python/to_csv.py, h5py). Gói Alpine, không cần trình biên dịch.
# Gói h5py của Alpine báo lệch phiên bản HDF5 khi nạp; to_csv.py đặt HDF5_DISABLE_VERSION_CHECK=2 (đọc vẫn đúng, đã đối chiếu CSV gốc).
RUN apk add --no-cache python3 py3-numpy py3-scikit-learn py3-h5py
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-khdb.ini
WORKDIR /var/www/html

# Stage dev: mã nguồn gắn vào bằng volume (docker-compose của repo INfra).
FROM base AS dev
ENV COMPOSER_ALLOW_SUPERUSER=1

# Stage prod: đóng gói mã nguồn, chỉ phụ thuộc production.
FROM base AS prod
COPY . .
RUN composer install --no-dev --optimize-autoloader --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
