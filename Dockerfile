FROM php:8.3-fpm-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev freeradius-utils \
 && docker-php-ext-install pdo_pgsql \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www
COPY . /var/www
RUN mkdir -p storage/logs storage/wireguard \
 && chown -R www-data:www-data storage \
 && chmod +x bin/xentibill

# php-fpm listens on 9000
CMD ["php-fpm"]
