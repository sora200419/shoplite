# PHP-FPM image for the Laravel API, the queue worker and the scheduler.
# Every version that affects runtime behaviour is pinned here, so local and CI builds match:
# PHP 8.4.28, Composer 2.11.3, phpredis 6.3.0. Bundled extensions follow the PHP version.
# git/unzip come from Debian bookworm and are only used by Composer to fetch packages.
FROM php:8.4.28-fpm-bookworm

# Extension installer and Composer, copied from their official images.
COPY --from=mlocati/php-extension-installer:2.13.4 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2.11.3 /usr/bin/composer /usr/local/bin/composer

RUN install-php-extensions pdo_mysql redis-6.3.0 pcntl opcache intl zip bcmath \
    && apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

COPY php.ini /usr/local/etc/php/conf.d/zz-shoplite.ini

# Run as the host user so files written into the bind mount stay editable on the host.
# -o allows a UID/GID that already exists in the image (e.g. GID 20 on macOS = "dialout" here).
ARG UID=1000
ARG GID=1000
RUN groupadd -o -g "${GID}" app && useradd -o -u "${UID}" -g app -m app
USER app

WORKDIR /var/www/html
