# syntax=docker/dockerfile:1

# The Filament theme @imports CSS from vendor/, so the asset build needs the PHP
# packages on disk (files only, no autoloader or scripts).
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs

FROM node:24-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json .npmrc ./
RUN npm ci
COPY . .
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

FROM serversideup/php:8.4-fpm-nginx AS base
USER root
RUN install-php-extensions gd intl bcmath
WORKDIR /var/www/html
COPY --chown=www-data:www-data . .
COPY --chown=www-data:www-data --from=assets /app/public/build ./public/build
RUN mkdir -p vendor storage/app/public && chown www-data:www-data . vendor storage/app/public
USER www-data

# Used by "docker compose run tests".
FROM base AS tests
RUN composer install --no-interaction
CMD ["php", "artisan", "test"]

# php-fpm behind nginx, running as www-data.
FROM base AS app
RUN composer install --no-dev --optimize-autoloader --no-interaction && rm -rf tests
COPY --chmod=755 docker/entrypoint.d/90-filament-optimize.sh /etc/entrypoint.d/90-filament-optimize.sh

# Migrations, the storage link and the config/route/view caches run on container start.
ENV AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION=true \
    AUTORUN_LARAVEL_MIGRATION_SEED=false \
    AUTORUN_LARAVEL_STORAGE_LINK=true \
    AUTORUN_LARAVEL_CONFIG_CACHE=true \
    AUTORUN_LARAVEL_ROUTE_CACHE=true \
    AUTORUN_LARAVEL_VIEW_CACHE=true \
    HEALTHCHECK_PATH=/up \
    SSL_MODE=off

EXPOSE 8080
