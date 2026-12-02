FROM php:8.3-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends librdkafka-dev libpq-dev unzip git \
    && pecl install rdkafka \
    && docker-php-ext-enable rdkafka \
    && docker-php-ext-install pdo_pgsql pcntl \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover \
    && chmod +x docker/entrypoint.sh

EXPOSE 8000
CMD ["docker/entrypoint.sh"]
