FROM php:8.3-fpm-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends \
    libonig-dev libxml2-dev libzip-dev libsqlite3-dev libjpeg62-turbo-dev libpng-dev libwebp-dev unzip \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j2 mbstring dom zip pdo_sqlite bcmath opcache exif gd pcntl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app/backend
COPY . .
RUN composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache
RUN printf 'expose_php=Off\ndisplay_errors=Off\nlog_errors=On\nmemory_limit=128M\nupload_max_filesize=16M\npost_max_size=17M\nopcache.enable=1\nopcache.validate_timestamps=0\n' > /usr/local/etc/php/conf.d/wedding.ini \
    && printf '[www]\npm = ondemand\npm.max_children = 4\npm.process_idle_timeout = 10s\n' > /usr/local/etc/php-fpm.d/zz-wedding.conf
