# Production images, two targets from one build:
#   app  PHP-FPM with the code. The same image runs the queue workers, the scheduler and migrations.
#   web  nginx serving public/ and passing PHP requests to app:9000.
#
#   docker build --target app -t print-server-app .
#   docker build --target web -t print-server-web .
#
# CI builds both for linux/amd64 and linux/arm64.

FROM php:8.5-fpm AS base
RUN apt-get update && apt-get install -y --no-install-recommends libicu-dev libpq-dev libzip-dev \
    && docker-php-ext-install intl pcntl pdo_pgsql zip \
    && pecl install redis && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
# Keep the container environment visible to PHP-FPM workers.
RUN printf '[www]\nclear_env = no\n' > /usr/local/etc/php-fpm.d/zz-app.conf
WORKDIR /var/www

FROM base AS build
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress --no-interaction
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-interaction

# The CSS imports Filament styles from vendor/, so assets build after Composer.
# The built CSS and JS are the same on every platform, so this stage runs natively, not emulated.
FROM --platform=$BUILDPLATFORM node:22-slim AS assets
WORKDIR /var/www
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY --from=build /var/www ./
RUN npm run build

FROM base AS app
COPY --from=build /var/www ./
COPY --from=assets /var/www/public/build public/build
RUN chown -R www-data:www-data storage bootstrap/cache
USER www-data
ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["php-fpm"]
EXPOSE 9000

FROM nginx:1-alpine AS web
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/public /var/www/public
