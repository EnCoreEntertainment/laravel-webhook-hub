# syntax=docker/dockerfile:1.7

# Base PHP 8.4 runtime with the extensions required by Laravel, Horizon, Redis and PostgreSQL.
# Uses Alpine's packaged PHP 8.4 build (with intl, pdo_pgsql, pcntl, posix, redis, opcache).
FROM alpine:3.25 AS base

ENV APP_HOME=/app

RUN apk add --no-cache \
        bash \
        curl \
        icu-libs \
        libpq \
        php84 \
        php84-ctype \
        php84-curl \
        php84-dom \
        php84-fileinfo \
        php84-iconv \
        php84-intl \
        php84-mbstring \
        php84-opcache \
        php84-openssl \
        php84-pcntl \
        php84-pdo_pgsql \
        php84-pecl-igbinary \
        php84-pecl-msgpack \
        php84-pecl-redis \
        php84-zip \
        php84-phar \
        php84-posix \
        php84-session \
        php84-simplexml \
        php84-sodium \
        php84-tokenizer \
        php84-xml \
        php84-xmlreader \
        php84-xmlwriter \
        unzip \
    && ln -sf /usr/bin/php84 /usr/bin/php \
    && ln -sf /usr/bin/php84 /usr/local/bin/php \
    && addgroup -g 10001 -S app \
    && adduser -S -D -H -u 10001 -G app -h /app app \
    && mkdir -p /app

COPY docker/php/php.ini /etc/php84/conf.d/98-app.ini
COPY docker/php/opcache.ini /etc/php84/conf.d/99-opcache.ini

WORKDIR /app

# Composer helper stage.
FROM base AS with-composer

RUN curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php \
    && php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet \
    && rm /tmp/composer-setup.php

# Production vendor build (no dev dependencies).
FROM with-composer AS vendor

COPY composer.json composer.lock* ./
RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --no-scripts \
        --no-autoloader

COPY . .

RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction \
    && APP_KEY=base64:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8= \
       php artisan filament:assets --ansi

# Runtime image: non-root user, opcache enabled.
FROM base AS runtime

COPY --from=vendor /app /app

RUN chown -R app:app /app/storage /app/bootstrap/cache \
    && mkdir -p /app/storage/framework/cache /app/storage/framework/sessions /app/storage/framework/views /app/storage/logs \
    && chown -R app:app /app/storage

USER app

EXPOSE 8000

CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]

# Development/test image with dev dependencies (Pest, PHPStan, Pint, PCOV).
FROM with-composer AS development

RUN apk add --no-cache php84-pecl-pcov \
    && printf "pcov.enabled=1\npcov.directory=/app/app\n" > /etc/php84/conf.d/99-pcov.ini

COPY composer.json composer.lock* ./
RUN composer install \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --no-scripts \
        --no-autoloader

COPY . .

RUN composer dump-autoload --optimize --no-interaction \
    && APP_KEY=base64:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8= \
       php artisan filament:assets --ansi \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && chown -R app:app /app/storage /app/bootstrap/cache \
        /app/vendor/pestphp/pest/.temp \
        /app/vendor/nunomaduro/collision/.temp \
        /app/vendor/pestphp/pest-plugin-mutate/.temp

USER app

CMD ["php", "artisan", "test"]
