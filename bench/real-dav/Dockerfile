FROM php:8.2-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip ca-certificates curl \
    && rm -rf /var/lib/apt/lists/*

RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

WORKDIR /srv

COPY composer.json /srv/composer.json
RUN composer install --no-dev --no-interaction --no-progress

COPY server.php init-db.php /srv/

RUN mkdir -p /srv/data

EXPOSE 8900

# init-db.php is idempotent; run it on every container start, then serve
CMD ["sh", "-c", "php /srv/init-db.php && exec php -S 0.0.0.0:8900 /srv/server.php"]