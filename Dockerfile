# syntax=docker/dockerfile:1

ARG PHP_VERSION=8.4

# Stage 1: Build Vite frontend assets (Tailwind CSS v4 + Alpine.js + QRCode)
FROM node:22-alpine AS assets
WORKDIR /app

COPY package.json package-lock.json* ./
RUN npm install --no-audit --no-fund

COPY vite.config.js ./
COPY resources ./resources
COPY public ./public
RUN npm run build

# Stage 2: Runtime PHP-FPM (8.4 / 8.5 switchable) + Nginx (lean, no Python/Supervisor overhead)
FROM php:${PHP_VERSION}-fpm-alpine AS app

ARG PHP_VERSION=8.4
ARG ALPINE_MIRROR=""
ENV TZ=Asia/Shanghai

RUN set -eux; \
    if [ -n "$ALPINE_MIRROR" ]; then \
        sed -i "s|dl-cdn.alpinelinux.org|${ALPINE_MIRROR}|g" /etc/apk/repositories; \
    fi; \
    apk add --no-cache \
        nginx \
        tzdata \
        curl \
    && EXTS="pdo_mysql bcmath pcntl" \
    && if ! php -m | grep -qi '^Zend OPcache$'; then EXTS="$EXTS opcache"; fi \
    && docker-php-ext-install -j"$(nproc)" $EXTS \
    && ln -snf /usr/share/zoneinfo/$TZ /etc/localtime \
    && echo $TZ > /etc/timezone \
    && rm -rf /var/cache/apk/* /tmp/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install Composer dependencies first for better layer caching
COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-scripts \
    --prefer-dist \
    --optimize-autoloader

# Copy application source & compiled Vite assets
COPY . .
COPY --from=assets /app/public/build ./public/build

# Run package discovery now that full source is copied
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

# Configure Nginx, PHP, PHP-FPM & Entrypoint
COPY docker/nginx/default.conf /etc/nginx/http.d/default.conf
COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-app.ini
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD curl -fsS http://127.0.0.1/up || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
