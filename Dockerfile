# syntax=docker/dockerfile:1
#
# BulSU SSO server: production image.
#
# One container runs nginx in front of PHP-FPM 8.3. PHP-FPM (not Apache mod_php or `php artisan serve`) is
# chosen because the server sends single-logout notices after the response (Laravel's afterResponse(), which
# needs fastcgi_finish_request()), so a slow app never holds up the person signing out, and because it
# answers many requests at once.
#
# Nothing secret is in the image: no .env, no signing key (see .dockerignore). Settings come from the
# environment (compose.yaml reads .env.docker); the signing key is created at first start into the
# storage volume by docker/entrypoint.sh. See docs/docker.md.

FROM php:8.3-fpm-bookworm AS base

# Extensions: pdo_mysql (MariaDB/MySQL), bcmath and gmp (phpseclib and league/uri use them when present),
# intl (suggested by several packages), opcache. sodium, openssl, mbstring, dom, fileinfo, tokenizer and
# ctype are already in the official image. The runtime libraries are installed by name so they stay when
# the -dev packages are removed.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends nginx libicu72 libgmp10 libicu-dev libgmp-dev; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql bcmath intl gmp opcache; \
    apt-get purge -y libicu-dev libgmp-dev; \
    apt-get autoremove -y; \
    rm -rf /var/lib/apt/lists/* /var/www/html/index.nginx-debian.html; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-sso.ini"
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-sso.conf
COPY docker/nginx.conf /etc/nginx/nginx.conf

WORKDIR /var/www/html

# ---------------------------------------------------------------------------------------------------------
# Composer dependencies, built in a separate stage so Composer itself is not in the final image.
FROM base AS vendor

COPY --from=composer:2.11 /usr/bin/composer /usr/bin/composer
RUN set -eux; apt-get update; apt-get install -y --no-install-recommends unzip; rm -rf /var/lib/apt/lists/*

# Equivalent to `composer install --no-dev --optimize-autoloader`, split so that the dependency layer is
# cached and the autoloader (which needs the app's own classes) is built after the code is copied.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
RUN set -eux; \
    mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
             storage/framework/views storage/logs bootstrap/cache; \
    composer dump-autoload --no-dev --optimize --no-interaction; \
    php artisan package:discover --ansi

# ---------------------------------------------------------------------------------------------------------
FROM base

# The code belongs to root and is read-only for the web server's account; only storage/ (signing key,
# compiled views) and bootstrap/cache/ (cached config and routes) are writable by it.
COPY --from=vendor /var/www/html /var/www/html
RUN set -eux; \
    chown -R www-data:www-data storage bootstrap/cache; \
    chmod +x docker/entrypoint.sh

USER www-data

# www-data's home (/var/www) is not writable: `php artisan tinker` keeps its history under /tmp instead.
ENV XDG_CONFIG_HOME=/tmp/.config

EXPOSE 8080

HEALTHCHECK --interval=10s --timeout=5s --start-period=90s --retries=5 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/actuator/health") === false ? 1 : 0);'

ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["web"]
