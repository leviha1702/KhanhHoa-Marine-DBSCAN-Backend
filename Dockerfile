# Stage base: PHP 8.4 FPM + extension cần cho Laravel, MySQL, Redis.
FROM php:8.4-fpm-alpine AS base
COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis zip bcmath intl pcntl opcache
# Python phụ trợ: chỉ số F5.1 (python/metrics.py), đọc NetCDF4 F2.2 (python/to_csv.py, h5py). Gói Alpine, không cần trình biên dịch.
# Gói h5py của Alpine báo lệch phiên bản HDF5 khi nạp; to_csv.py đặt HDF5_DISABLE_VERSION_CHECK=2 (đọc vẫn đúng, đã đối chiếu CSV gốc).
RUN apk add --no-cache python3 py3-numpy py3-scikit-learn py3-h5py
# F2.2 tải trực tiếp: Copernicus Marine Toolbox trong venv riêng (/opt/copernicus), dùng chung numpy/xarray/pyarrow/pydantic/boto3 của Alpine.
# numcodecs cần trình biên dịch C: cài build-base tạm rồi gỡ trong cùng lớp.
RUN apk add --no-cache py3-xarray py3-pyarrow py3-pydantic py3-boto3 \
    && apk add --no-cache --virtual .cm-build build-base python3-dev \
    && python3 -m venv --system-site-packages /opt/copernicus \
    && /opt/copernicus/bin/pip install --no-cache-dir copernicusmarine==2.5.2 \
    && apk del .cm-build
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-khdb.ini
WORKDIR /var/www/html

# Stage dev: mã nguồn gắn vào bằng volume (docker-compose của repo INfra).
FROM base AS dev
ENV COMPOSER_ALLOW_SUPERUSER=1

# Stage prod: đóng gói mã nguồn, chỉ phụ thuộc production (.dockerignore bỏ .env, vendor, tests).
# N4: opcache không kiểm lại tệp, cache cấu hình/route/event khi container khởi động (docker/prod/entrypoint.sh).
FROM base AS prod
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr
COPY docker/prod/php.ini /usr/local/etc/php/conf.d/zz-khdb-prod.ini
COPY docker/prod/www.conf /usr/local/etc/php-fpm.d/zz-khdb-pool.conf
COPY . .
RUN composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
ENTRYPOINT ["/bin/sh", "/var/www/html/docker/prod/entrypoint.sh"]
CMD ["php-fpm"]
