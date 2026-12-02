FROM php:8.4-fpm-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libzip-dev \
        libmaxminddb-dev \
        $PHPIZE_DEPS \
    && docker-php-ext-install -j"$(nproc)" zip \
    && pecl install apcu maxminddb \
    && docker-php-ext-enable apcu maxminddb \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/*

COPY php.ini /usr/local/etc/php/conf.d/greentds.ini
COPY entrypoint.sh /usr/local/bin/greentds-entrypoint
RUN chmod +x /usr/local/bin/greentds-entrypoint

WORKDIR /var/www/html

ENTRYPOINT ["greentds-entrypoint"]
CMD ["php-fpm"]
