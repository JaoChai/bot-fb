# Cloudflare Containers image for the bot-fb backend (api.botjao.com).
# The build context is the REPOSITORY ROOT — see Dockerfile.dockerignore:
#   docker build -f cloudflare/backend/Dockerfile -t bot-fb-backend .
# Pinned to the PHP security release (CVE-2026-109618/109619), same as Railway.
# Diffs from backend/Dockerfile (Railway): port 8080 (the Worker forwards
# there), tunned php-fpm/opcache for 1 GiB RAM, and an entrypoint whose
# safety flags are fail-closed (no scheduler/workers/migrations by default).
FROM php:8.4.27-fpm-alpine AS base

# Install system dependencies
RUN apk add --no-cache \
    nginx \
    supervisor \
    curl \
    libpng-dev \
    libzip-dev \
    postgresql-dev \
    oniguruma-dev \
    libxml2-dev \
    && docker-php-ext-install pdo pdo_pgsql pgsql mbstring exif pcntl bcmath gd zip opcache

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install PHP dependencies first (layer cache; vendor/ is excluded from the
# build context by Dockerfile.dockerignore, so the image always gets a fresh,
# consistent vendor tree).
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-scripts --no-interaction

# Copy application
COPY backend/ .
RUN composer dump-autoload --optimize

# Create storage directories and set permissions (storage contents are excluded
# from the build context; the realtime health snapshot dir is recreated at boot)
RUN mkdir -p storage/logs \
    storage/framework/cache \
    storage/framework/sessions \
    storage/framework/views \
    storage/framework/health \
    && touch storage/logs/laravel.log \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 775 storage \
    && chmod -R 775 bootstrap/cache

# nginx listens on 8080 — the port the Worker's Durable Object forwards to.
# SSE (Chat Emulator stream): responses carrying X-Accel-Buffering: no are not
# buffered, same as the Railway image.
RUN mkdir -p /run/nginx
COPY <<'NGINX' /etc/nginx/http.d/default.conf
server {
    listen 8080;
    server_name _;
    root /var/www/html/public;
    index index.php;

    # Gzip compression
    gzip on;
    gzip_vary on;
    gzip_proxied any;
    gzip_comp_level 6;
    gzip_min_length 256;
    gzip_types text/plain text/css application/json application/javascript text/xml application/xml application/xml+rss text/javascript;

    client_max_body_size 20M;
    keepalive_timeout 65;

    # Security headers
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "SAMEORIGIN" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass 127.0.0.1:9000;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_buffers 16 16k;
        fastcgi_buffer_size 32k;
        fastcgi_connect_timeout 5s;
        fastcgi_read_timeout 35s;
        fastcgi_send_timeout 10s;
    }
}
NGINX

# Tuned PHP-FPM pool + OPcache for the 1 GiB instance (replaces defaults)
COPY cloudflare/backend/php-fpm.conf /usr/local/etc/php-fpm.d/www.conf
COPY cloudflare/backend/opcache.ini /usr/local/etc/php/conf.d/zz-opcache.ini

# Supervisor template is rendered by the entrypoint (safety flags -> autostart)
COPY cloudflare/backend/supervisord.conf.tpl /etc/supervisor/laravel.conf.tpl
COPY cloudflare/backend/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 8080

# Health check — /up verifies framework boot; DB connectivity is checked by
# /api/health which the keep-warm cron and monitors use.
HEALTHCHECK --interval=30s --timeout=10s --start-period=30s --retries=3 \
    CMD curl -f http://localhost:8080/up || exit 1

# entrypoint.sh: cache config, apply the fail-closed safety flags, optionally
# migrate (RUN_MIGRATIONS_ON_BOOT=true only), then start supervisord.
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
