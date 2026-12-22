FROM php:8.5-cli-bookworm@sha256:a46a30aa1caf32c10565e24aba8c311842c48befea929bfe8881f4aaa6dd056d
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libgmp-dev libzip-dev libicu-dev libpng-dev python3 openssl git unzip && TERM=xterm docker-php-ext-install -j4 pdo_pgsql zip intl gd bcmath gmp pcntl && rm -rf /var/lib/apt/lists/*
COPY docker/test/quality.ini /usr/local/etc/php/conf.d/zz-proxyma-test.ini
WORKDIR /work
