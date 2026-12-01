FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libzip-dev \
    zip \
    unzip \
    python3 \
    python3-pil \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) pdo pdo_mysql gd zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Allow .htaccess overrides in /var/www/html
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY . /var/www/html/

RUN mkdir -p /var/www/html/uploads /var/www/html/storage/supervisor_ids \
    && chown -R www-data:www-data /var/www/html/uploads /var/www/html/storage

# Respect dynamic $PORT (Railway / Render) while defaulting to 80
CMD sh -c 'PORT_NUM=${PORT:-80}; sed -i "s/Listen 80/Listen ${PORT_NUM}/" /etc/apache2/ports.conf; sed -i "s/:80>/:${PORT_NUM}>/" /etc/apache2/sites-available/000-default.conf; exec apache2-foreground'
