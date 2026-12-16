FROM php:8.4-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev libsqlite3-dev libcurl4-openssl-dev \
    && docker-php-ext-install pdo_pgsql pdo_sqlite curl pcntl \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . .

RUN mkdir -p data

EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public", "public/index.php"]
