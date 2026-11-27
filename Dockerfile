FROM dunglas/frankenphp:1-php8.4-bookworm

LABEL org.opencontainers.image.title="LevalsBoard" \
      org.opencontainers.image.description="Next-Generation High-Performance VPN & Proxy Management Panel (Laravel 12 + FrankenPHP Octane + Horizon + WebSocket)" \
      org.opencontainers.image.source="https://github.com/harryngne/levalsboard"

RUN apt-get update && apt-get install -y --no-install-recommends \
    curl ca-certificates unzip git procps psmisc default-mysql-client \
    && install-php-extensions \
       pdo_mysql mysqli redis pcntl posix bcmath intl zip gd opcache sockets \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app/server
COPY server/ /app/server/

RUN COMPOSER_ALLOW_SUPERUSER=1 composer install \
    --no-dev --optimize-autoloader --no-interaction --no-progress \
    && mkdir -p storage/app/vpn/uploads storage/logs \
       storage/framework/cache storage/framework/sessions storage/framework/views \
       bootstrap/cache plugins \
    && chmod -R 775 storage bootstrap/cache plugins

COPY docker/entrypoint.sh /usr/local/bin/levals-entrypoint
RUN chmod +x /usr/local/bin/levals-entrypoint

EXPOSE 8110 8112

HEALTHCHECK --interval=15s --timeout=5s --start-period=30s --retries=5 \
  CMD curl -fsS "http://127.0.0.1:${VPN_PORT:-8110}/up" >/dev/null || exit 1

ENTRYPOINT ["/usr/local/bin/levals-entrypoint"]
