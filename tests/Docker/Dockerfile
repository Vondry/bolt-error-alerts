# syntax=docker/dockerfile:1

# A Bolt website in production, set up like the README says: the newest bolt/project from Packagist, and
# this extension from the working copy. See compose.yaml.

ARG PHP_VERSION=8.4

FROM php:${PHP_VERSION}-fpm-alpine AS php

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions exif gd intl opcache zip @composer \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

ENV COMPOSER_ALLOW_SUPERUSER=1 APP_ENV=prod APP_DEBUG=0

# COMPOSER_AUTH: CI has a token for GitHub, which limits anonymous downloads. It doesn't get into the image.
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    composer create-project --no-dev --no-install --no-interaction --no-progress bolt/project /site \
    && cd /site \
    && composer config --json policy.advisories.ignore-id '{"PKSA-y368-ctxy-f5hd":{"on-audit":false,"reason":"Fixed in api-platform/core 4.3.24 (api-platform/core#9107), advisory still lists <4.4.13."},"PKSA-18x2-3py2-6t3d":{"on-audit":false,"reason":"Fixed in api-platform/core 4.3.24 (api-platform/core#9107), advisory still lists <4.4.13."}}' \
    && composer install --no-dev --no-interaction --no-progress \
    && composer run-script --no-interaction post-create-project-cmd
WORKDIR /site

COPY . /extension
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    composer config repositories.error-alerts '{"type": "path", "url": "/extension", "options": {"symlink": false}}' \
    && composer require --update-no-dev --with-all-dependencies --no-interaction --no-progress tomvondracek/bolt-error-alerts:@dev \
    && bin/console extensions:configure --with-config

# What makes it this website: its configuration, and code that breaks.
COPY tests/Docker/site/ ./

RUN bin/console doctrine:schema:create --no-interaction \
    && bin/console doctrine:fixtures:load --group=without-images --no-interaction \
    && php -d memory_limit=512M bin/console cache:clear \
    && chown -R www-data:www-data config public var

# The web server, with the files of public/.
FROM nginx:alpine AS web

COPY tests/Docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=php /site/public /site/public
