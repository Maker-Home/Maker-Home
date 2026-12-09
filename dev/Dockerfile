# The one PHP image every PHP service runs: the server, the frontend, the scheduler and the worker.
# Built with dev/ as its context, so nothing else of the repository is sent to the builder, and no code
# is copied in: the repository is mounted (compose.override.yml), so an edit shows at once.

# ---------------- base ----------------
# Used everywhere, production included. PHP-FPM with the PostgreSQL driver, and pcntl for the worker's
# clean shutdown on a signal. OPcache is built into PHP itself. postgresql-client brings pg_dump, which
# mh db release (schema:dump) uses, and psql, with which the scheduler and the worker wait for their
# tables; it comes from this image's own Debian, the same major version as the database image, so the
# dump and the server agree. GD, with its PNG, JPEG and WebP libraries, is there because the frontend
# makes the installed portal's icons from the organization's logo (docs/design.md POR-2). The scheduler
# is artisan's own (schedule:work), so there is no cron.
# PHP runs on php.ini-production with phpIni.ini on top: no call's arguments in a trace, errors logged
# and never shown, and no version in an answer's headers (LOG-3).
# Trips a newcomer: this stage has no Composer and no debugger. vendor/ is installed by the server
# container's entrypoint in development and, in production, by the composer stage's tool service.
FROM php:8.5.12-fpm-trixie AS base

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev postgresql-client libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pcntl gd \
    && rm -rf /var/lib/apt/lists/* \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY phpIni.ini /usr/local/etc/php/conf.d/zz-makerhome.ini

# FPM's own access log carries the query string, which the request log must never hold (LOG-1);
# nginx writes the request log instead. The environment reaches FPM's workers (the image sets that).
COPY phpFpm.conf /usr/local/etc/php-fpm.d/zz-makerhome.conf

# Marks a process as running in this image, so a command run here without mh is known to be in the
# container and records no host or account the container made up (config/app.php, operator). A file
# and not a variable: a caller's exec cannot supply it, and a host's shell cannot set it.
RUN mkdir -p /etc/makerhome && echo 'MakerHome PHP image' > /etc/makerhome/serverContainer

CMD ["php-fpm"]

# ---------------- composer ----------------
# The base stage plus Composer and unzip, and nothing else: the image of production's one-shot tool
# service, mh-composer (production/compose.yml), which installs both vendor/ folders when mh update or
# the written install asks for it. The services that run never carry Composer, and this stage never
# carries the debugger.
# Trips a newcomer: the tool runs with no environment block and so holds no secret, so Composer's
# scripts, which would boot artisan, are off (--no-scripts); the server's trim of Amazon's kit is run by
# name (composer run-script pre-autoload-dump), and mh update has each running service find its packages
# itself afterwards (artisan package:discover).
FROM base AS composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2.11.2 /usr/bin/composer /usr/local/bin/composer

# ---------------- development ----------------
# The base stage plus what a developer needs and production never carries: the debugger (Xdebug,
# started only on request, on port 9103 of the host), Composer, and git and unzip for Composer.
# PHP runs on php.ini-development here, so assertions run, with phpIni.ini still on top.
# Trips a newcomer: Xdebug's mode is debug here, and the test runner switches it to coverage for a
# run with XDEBUG_MODE, so coverage works without editing this file.
FROM base AS development

RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini" \
    && apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && pecl install xdebug-3.5.3 \
    && docker-php-ext-enable xdebug

COPY --from=composer:2.11.2 /usr/bin/composer /usr/local/bin/composer
COPY xdebug.ini /usr/local/etc/php/conf.d/zz-xdebug.ini
