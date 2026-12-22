# syntax=docker/dockerfile:1
#
# Fuzzphony demo image. The build context is the REPOSITORY ROOT (the demo needs ../src and ../benchmarks):
#   docker build -f demo/Dockerfile --target php .
#
# Targets
#   php  runtime for php-fpm, the queue worker and the init job (immutable: dependencies, compiled assets and the
#        Symfony cache are baked in; no composer, no dev tooling)
#   web  nginx serving the compiled assets and proxying the rest to php-fpm
#   dev  php + composer for docker-compose.dev.yml (source bind-mounted, APP_ENV=dev)
ARG PHP_IMAGE=php:8.6.1-fpm-alpine3.24@sha256:82ad7bbdce820fac7963de97e5958966135b69d5967cd9745dfe6c49256ea03d
ARG NGINX_IMAGE=nginxinc/nginx-unprivileged:1.31.6-alpine3.24@sha256:b9241c6e7b8e9a862f129d8d4199ab64b10390949a78bdd5603379b32c844083
ARG COMPOSER_IMAGE=composer:2.10.3@sha256:9715c7f69044da2a212a5fbde29ee7da24e364d426560ae6367b060236f847d7

FROM ${COMPOSER_IMAGE} AS composer

# ---------------------------------------------------------------------------------------------------------------
FROM ${PHP_IMAGE} AS base
RUN set -eux; \
    apk add --no-cache libpq postgresql-client fcgi icu-libs oniguruma; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev icu-dev oniguruma-dev; \
    # mbstring is no longer part of the official 8.6 image (it was built in up to 8.5)
    docker-php-ext-install -j"$(nproc)" pdo_pgsql pcntl intl mbstring; \
    apk del .build-deps; \
    rm -f /usr/local/etc/php-fpm.d/*.conf /usr/local/etc/php-fpm.d/*.default; \
    addgroup -g 10001 -S app; \
    adduser -u 10001 -S -G app -h /home/app -s /sbin/nologin app
COPY demo/docker/php/php.ini /usr/local/etc/php/conf.d/10-app.ini
COPY demo/docker/php/php-fpm.conf /usr/local/etc/php-fpm.d/00-app.conf
ENV PHP_FPM_MAX_CHILDREN=16 \
    PHP_FPM_START_SERVERS=4 \
    PHP_FPM_MIN_SPARE_SERVERS=2 \
    PHP_FPM_MAX_SPARE_SERVERS=6 \
    PHP_FPM_MAX_REQUESTS=500 \
    PHP_FPM_SLOWLOG_TIMEOUT=3s

# ---------------------------------------------------------------------------------------------------------------
FROM base AS build
COPY --from=composer /usr/bin/composer /usr/bin/composer
RUN apk add --no-cache git unzip
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_CACHE_DIR=/tmp/composer-cache
# The path repository in demo/composer.json (symlink: true) points at the repository root (the one package
# fuzzphony/fuzzphony: composer.json + src/), so the tree keeps its layout.
WORKDIR /app
COPY composer.json ./composer.json
COPY src ./src
WORKDIR /app/demo
COPY demo/composer.json demo/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist
COPY demo/ ./
# Placeholders for the build only (not persisted in the image); the real values come from the environment at runtime.
ENV APP_ENV=prod APP_DEBUG=0
RUN --mount=type=cache,target=/tmp/composer-cache \
    export APP_SECRET=build-only FUZZPHONY_LINKAGE_PEPPER=build-only DATABASE_URL='postgresql://build:build@localhost/build?serverVersion=18'; \
    set -eux; \
    composer dump-autoload --no-dev --optimize --classmap-authoritative; \
    php bin/console importmap:install; \
    php bin/console asset-map:compile; \
    php bin/console cache:warmup; \
    # primes the property-type cache the Live Components read: the cache is read-only at run time, a miss logs a warning on every request
    php bin/console debug:live-component >/dev/null; \
    # the same for a stack without record linkage (DEMO_LINKAGE=0, its own container: src/Kernel.php)
    DEMO_LINKAGE=0 php bin/console cache:warmup; \
    DEMO_LINKAGE=0 php bin/console debug:live-component >/dev/null; \
    test -f var/cache/prod/App_KernelProdContainer.preload.php; \
    # pre-compressed copies for nginx's gzip_static
    find public/assets -type f \( -name '*.js' -o -name '*.css' -o -name '*.svg' \) -exec gzip -9 -k -n {} +; \
    rm -rf docker Dockerfile docker-compose*.yml README.md .env.example .gitattributes .gitignore; \
    # symfony/runtime insists on the file; the real configuration comes from the environment
    echo 'APP_ENV=prod' > .env

# ---------------------------------------------------------------------------------------------------------------
FROM base AS php
COPY --from=build /app/src /app/src
COPY --from=build /app/demo /app/demo
COPY --from=build --chown=app:app /app/demo/var /app/demo/var
COPY CHANGELOG.md /app/CHANGELOG.md
COPY benchmarks/seed.sql /app/benchmarks/seed.sql
COPY tools/linkage/generate.sql tools/linkage/pools.sql /app/tools/linkage/
COPY demo/docker/php/fpm.ini /usr/local/etc/php/fpm.d/20-preload.ini
COPY --chmod=0755 demo/docker/init.sh /usr/local/bin/demo-init
# the live progress file of init (volume initstatus: written by init, read-only for web, see the starting page)
RUN mkdir -p /status /places && chown app:app /status /places
USER app
WORKDIR /app/demo
EXPOSE 9000
# FPM's own ping handler (no PHP code runs, no database is touched).
HEALTHCHECK --interval=10s --timeout=3s --start-period=10s --retries=3 \
    CMD SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong
CMD ["php-fpm", "--nodaemonize"]

# ---------------------------------------------------------------------------------------------------------------
FROM ${NGINX_IMAGE} AS web
USER root
# the stock entrypoint scripts only rewrite the default vhost / templates, which this image does not use
RUN rm -f /docker-entrypoint.d/*
USER 101
COPY demo/docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY demo/docker/nginx/security-headers.conf demo/docker/nginx/fastcgi-php.conf demo/docker/nginx/starting-headers.conf demo/docker/nginx/starting.html demo/docker/nginx/starting.css demo/docker/nginx/starting.js /etc/nginx/
COPY --from=build /app/demo/public/assets /app/demo/public/assets
HEALTHCHECK --interval=10s --timeout=3s --start-period=5s --retries=3 \
    CMD wget -q -O /dev/null http://127.0.0.1:8080/healthz || exit 1

# ---------------------------------------------------------------------------------------------------------------
FROM base AS dev
COPY --from=composer /usr/bin/composer /usr/bin/composer
RUN apk add --no-cache git unzip
COPY demo/docker/php/dev.ini /usr/local/etc/php/conf.d/20-dev.ini
COPY --chmod=0755 demo/docker/init.sh /usr/local/bin/demo-init
# The bind mount (..:/app) hides the app; vendor lives in a named volume that composer fills on first start.
RUN mkdir -p -m 0777 /app/demo/vendor /home/app /status /places && chmod 0777 /home/app /status /places
ENV APP_ENV=dev APP_DEBUG=1 COMPOSER_HOME=/tmp/composer HOME=/tmp
WORKDIR /app/demo
EXPOSE 9000
HEALTHCHECK --interval=10s --timeout=3s --start-period=10s --retries=3 \
    CMD SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong
CMD ["php-fpm", "--nodaemonize"]
