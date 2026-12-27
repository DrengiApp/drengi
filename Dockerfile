FROM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer
FROM node:24-bookworm-slim@sha256:57701ab7c5e907b8a28c043c4ae5dad66156fc2016bc05602f07d688cf2c0202 AS ui
WORKDIR /src
COPY package*.json ./
RUN npm ci --ignore-scripts --no-fund --no-audit
COPY frontend/ frontend/
COPY tsconfig.json vite.config.ts VERSION ./
RUN npm run build

FROM php:8.5-apache-bookworm@sha256:064db5d626d35853eb910647cc0dfd9baa94ea19420afab8664d7951711ab877 AS base
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libzip-dev libpng-dev \
        libjpeg62-turbo-dev libwebp-dev zxing-cpp-tools poppler-utils \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j2 pdo_pgsql bcmath zip gd \
    && apt-mark manual libpq5 libzip4 libpng16-16 libjpeg62-turbo libwebp7 \
    && apt-get purge -y --auto-remove libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && rm -rf /var/lib/apt/lists/* \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'expose_php=Off\nallow_url_fopen=Off\nsession.use_strict_mode=1\n' > "$PHP_INI_DIR/conf.d/drengi.ini" \
    && a2enmod headers && echo 'Listen 8080' > /etc/apache2/ports.conf
WORKDIR /app

FROM base AS packages
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip ca-certificates
COPY composer.json composer.lock ./
# Set dependency permissions in the cached layer, before copying application code.
RUN composer install --no-plugins --no-scripts --no-dev --prefer-dist --no-progress --no-interaction --no-autoloader \
    && chmod -R a+rX vendor
COPY src/ src/
COPY migrations/ migrations/
COPY contracts/openapi.json contracts/openapi.json
COPY VERSION LICENSE ./
COPY bin/console bin/console
COPY public/index.php public/index.php
RUN composer dump-autoload --no-dev --classmap-authoritative --no-plugins --no-scripts \
    && chmod -R a+rX bin src migrations contracts public VERSION LICENSE composer.json composer.lock

FROM packages AS tests
RUN composer install --no-plugins --no-scripts --prefer-dist --no-progress --no-interaction
COPY tests/*.php tests/
COPY contracts/settlements-v2*.json contracts/
USER www-data

FROM base AS app
# Debian's directory listings reserve /icons/ for Apache's own images.
RUN sed -i '\|^Alias /icons/ |d' /etc/apache2/mods-available/alias.conf
COPY --chmod=0644 docker/web.conf /etc/apache2/sites-enabled/000-default.conf
# Only the CLI workers load pcntl, not the web server.
RUN docker-php-ext-install pcntl && rm "$PHP_INI_DIR/conf.d/docker-php-ext-pcntl.ini"
RUN install -d -m 700 -o www-data -g www-data /var/lib/drengi-exports
COPY --from=packages /app/ /app/
COPY --from=ui /src/public/build/ public/build/
USER www-data
EXPOSE 8080
