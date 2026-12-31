# syntax=docker/dockerfile:1
FROM composer:2.11.4 AS composer

FROM php:8.5.14-apache-trixie AS base
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        curl mariadb-client unzip git \
        libfreetype6-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libzip-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" gd pdo_mysql zip; \
    rm -rf /var/lib/apt/lists/*; \
    a2enmod rewrite headers expires
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-nuruiq.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
# Unprivileged port, so Apache can run entirely as www-data.
RUN echo 'Listen 8080' > /etc/apache2/ports.conf; \
    echo 'ServerTokens Prod' > /etc/apache2/conf-enabled/zz-nuruiq.conf
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
ENV PATH="/opt/cms/vendor/bin:${PATH}" COMPOSER_HOME=/tmp/composer
WORKDIR /opt/cms
COPY composer.json composer.lock ./

# Production dependencies only.
FROM base AS prod
RUN composer install --no-dev --no-interaction --no-progress --optimize-autoloader --classmap-authoritative
COPY . .
RUN mkdir -p web/sites/default/files /var/private /var/keys; \
    chown -R www-data:www-data web/sites/default /var/private /var/keys
USER www-data
EXPOSE 8080
ENTRYPOINT ["/bin/sh", "/opt/cms/docker/entrypoint.sh"]
CMD ["apache2-foreground"]

# Adds PHPUnit, PHPStan and PHPCS. Never deploy this target.
FROM base AS dev
RUN composer install --no-interaction --no-progress
COPY . .
RUN mkdir -p web/sites/default/files /var/private /var/keys; \
    chown -R www-data:www-data web/sites/default config /var/private /var/keys
USER www-data
EXPOSE 8080
ENTRYPOINT ["/bin/sh", "/opt/cms/docker/entrypoint.sh"]
CMD ["apache2-foreground"]
