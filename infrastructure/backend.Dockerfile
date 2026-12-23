FROM composer:2 AS composer-bin
FROM php:8.4-fpm-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libzip-dev libxml2-dev libonig-dev libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install bcmath mbstring pdo_mysql zip gd \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
WORKDIR /srv/backend
COPY --chown=www-data:www-data backend/ /srv/backend/
RUN chown www-data:www-data /srv/backend
ENV COMPOSER_HOME=/tmp/composer
USER www-data
RUN touch .env && composer install --no-interaction --prefer-dist
CMD ["php-fpm","-F"]
