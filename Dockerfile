# syntax=docker/dockerfile:1

# The asset and dependency stages produce the same files on every architecture, so they run on the build machine's
# platform. Only the application stage is built per architecture (emulated for a multi-arch image).

# --- Front-end assets -------------------------------------------------------
FROM --platform=$BUILDPLATFORM node:24-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
# Tailwind scans the PHP classes for class names too.
COPY app ./app
RUN npm run build

# --- PHP dependencies (the platform is checked in the application stage) -----
FROM --platform=$BUILDPLATFORM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader --ignore-platform-reqs

# --- Application ------------------------------------------------------------
FROM php:8.5-apache AS app

# PHP extensions: intl (number and date formatting) and pdo_pgsql (optional PostgreSQL). OPcache is built into PHP 8.5.
# Build-only packages are removed again; the shared libraries the extensions need are kept.
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends libicu-dev libpq-dev; \
    docker-php-ext-install -j"$(nproc)" intl pdo_pgsql; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark; \
    find "$(php -r 'echo ini_get("extension_dir");')" -type f -name '*.so' -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    a2enmod rewrite headers; \
    a2dissite 000-default; \
    mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/apache.conf /etc/apache2/sites-available/employee-onboarding.conf
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-employee-onboarding.ini"
RUN a2ensite employee-onboarding \
    && sed -ri 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && sed -ri 's/^ServerTokens .*/ServerTokens Prod/; s/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf \
    && echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
ENV COMPOSER_ALLOW_SUPERUSER=1
# The code belongs to root: the web server user can write only to storage, bootstrap/cache and /data.
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
RUN composer check-platform-reqs --no-dev \
    && composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && rm -f /usr/local/bin/composer .env \
    && mkdir -p /data storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data /data storage bootstrap/cache /var/run/apache2 /var/lock/apache2 /var/log/apache2 \
    && chmod +x docker/entrypoint.sh

ENV APP_NAME="Employee Onboarding" \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/data/database.sqlite \
    SESSION_DRIVER=database \
    CACHE_STORE=database \
    QUEUE_CONNECTION=sync

USER www-data
VOLUME ["/data"]
EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/up") === false ? 1 : 0);'

ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["apache2-foreground"]
