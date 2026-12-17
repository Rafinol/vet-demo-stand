# The official image already has pdo_sqlite and mbstring.
FROM php:8.5-cli
RUN apt-get update && apt-get install -y --no-install-recommends unzip git ca-certificates \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
