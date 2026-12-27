# syntax=docker/dockerfile:1

# publish-worker consuming the builds queue.
# Build context is the repo root: docker build -f docker/Dockerfile .
FROM alpine:latest

# openssl, zip and git are for composer: ssg-library comes from its git repository.
RUN apk add --no-cache \
        php85 php85-pcntl \
        php85-ctype php85-iconv php85-simplexml \
        php85-dom php85-mbstring php85-tokenizer php85-xml php85-xmlwriter \
        php85-curl php85-phar php85-openssl php85-zip php85-pdo_pgsql \
        git tar tzdata

ENV TZ=UTC
COPY docker/php/php.ini /etc/php85/conf.d/99-publish-worker.ini

ARG UID=10001
ARG GID=10001
RUN addgroup -S -g "$GID" publish-worker && adduser -S -u "$UID" -G publish-worker publish-worker

WORKDIR /publish-worker

COPY --from=composer/composer:2-bin /composer /usr/bin/composer
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress

COPY . .
# dump-env writes .env.local.php with APP_ENV=prod.
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && composer dump-env prod

# var/ holds the Symfony cache, var/log/, var/builds/ and var/sites/, the only directory the worker writes.
# var/builds exists so a new named volume mounted there belongs to publish-worker.
RUN mkdir -p var/builds && chown -R publish-worker:publish-worker var

USER publish-worker

RUN php bin/console cache:warmup

CMD ["php", "bin/console", "messenger:consume", "builds", \
     "--keepalive", "--time-limit=3600", "--memory-limit=512M"]
