FROM php:8.3-fpm-alpine

# Install system dependencies
RUN apk add --no-cache \
    bash \
    curl \
    git \
    libpng-dev \
    libxml2-dev \
    libzip-dev \
    mysql-client \
    nginx \
    nodejs \
    npm \
    oniguruma-dev \
    openssl \
    supervisor \
    unzip \
    zip

# Install PHP extensions
RUN docker-php-ext-install \
    bcmath \
    exif \
    gd \
    mbstring \
    pdo \
    pdo_mysql \
    pcntl \
    xml \
    zip

# Install Redis extension
RUN pecl install redis && docker-php-ext-enable redis

# Install Composer
COPY --from=composer:2.7 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Copy composer files and install dependencies
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

# Copy application code
COPY . .

# Generate optimized autoload
RUN composer dump-autoload --optimize

# Set permissions : seul le stockage est inscriptible par l'application
RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

# SEC-023 : le processus ne tourne pas en root
USER www-data

# PHP-FPM écoute sur 9000 : le placer derrière Nginx (ou Caddy) qui termine le HTTPS.
# `php artisan serve` est un serveur de développement, à ne pas exposer en production.
EXPOSE 9000

CMD ["php-fpm"]
