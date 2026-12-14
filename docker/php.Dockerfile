# PHP 8.4 CLI with the extensions the app needs (the stock image has no pdo_pgsql).
FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libicu-dev unzip git \
    && docker-php-ext-install pdo_pgsql intl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Run under the same limit the brief sets for a 200,000-row import.
RUN echo "memory_limit=128M" > /usr/local/etc/php/conf.d/memory.ini \
    && printf "upload_max_filesize=256M\npost_max_size=256M\n" > /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /app
