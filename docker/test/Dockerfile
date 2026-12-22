FROM php:8.6-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libgmp-dev libzip-dev libicu-dev libpng-dev libonig-dev python3 openssl git unzip && TERM=xterm docker-php-ext-install -j4 pdo_pgsql mbstring zip intl gd bcmath gmp pcntl && rm -rf /var/lib/apt/lists/*
COPY docker/test/quality.ini /usr/local/etc/php/conf.d/zz-proxyma-test.ini
WORKDIR /work
