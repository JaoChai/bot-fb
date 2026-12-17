# Cloudflare Containers image for Laravel Reverb (ws.botjao.com).
# The build context is the REPOSITORY ROOT — see Dockerfile.dockerignore:
#   docker build -f cloudflare/reverb/Dockerfile -t bot-fb-reverb .
# Mirrors backend/Dockerfile.reverb (Railway) with the PHP 8.4.28 security pin (CVE-2026-129289) and
# port 8080 (the port the Worker forwards to).
FROM php:8.4.28-cli-alpine

# Install system dependencies
RUN apk add --no-cache \
    curl \
    libpng-dev \
    libzip-dev \
    postgresql-dev \
    oniguruma-dev \
    libxml2-dev \
    && docker-php-ext-install pdo pdo_pgsql pgsql mbstring bcmath pcntl

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install PHP dependencies first (vendor/ excluded from the build context)
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-scripts --no-interaction

# Copy application
COPY backend/ .
RUN composer dump-autoload --optimize

RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html/storage

EXPOSE 8080

# No HEALTHCHECK — WebSocket servers don't answer HTTP GET on the app port;
# Cloudflare monitors via TCP port binding.
# Cache config, then run Reverb on 0.0.0.0:8080 (same steps as Railway's
# docker/start-reverb.sh, port fixed to the Worker's forwarded port).
CMD ["sh", "-c", "php artisan config:cache && exec php artisan reverb:start --host=0.0.0.0 --port=8080"]
