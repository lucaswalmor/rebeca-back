FROM php:8.3.30-fpm

RUN apt-get update && apt-get install -y \
    nginx \
    age \
    bash \
    gzip \
    mariadb-client \
    curl \
    zip \
    unzip \
    git \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libpq-dev \
    libzip-dev \
    && docker-php-ext-install pdo pdo_mysql mbstring exif pcntl bcmath gd zip

COPY --from=composer:2.9.5 /usr/bin/composer /usr/bin/composer

# Limites globais do PHP; Nginx aplica um limite menor nas demais rotas.
RUN echo "upload_max_filesize=100M" > /usr/local/etc/php/conf.d/uploads.ini \
 && echo "post_max_size=2016M" >> /usr/local/etc/php/conf.d/uploads.ini \
 && echo "max_file_uploads=20" >> /usr/local/etc/php/conf.d/uploads.ini \
 && echo "memory_limit=512M" >> /usr/local/etc/php/conf.d/uploads.ini \
 && echo "max_execution_time=600" >> /usr/local/etc/php/conf.d/uploads.ini \
 && echo "max_input_time=600" >> /usr/local/etc/php/conf.d/uploads.ini

RUN mkdir -p /var/log/nginx

WORKDIR /var/www
COPY . .

RUN composer install --no-dev --optimize-autoloader

RUN chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache

COPY docker/nginx.conf /etc/nginx/sites-available/default

COPY docker/rebeca-fastcgi.conf /etc/nginx/rebeca-fastcgi.conf
COPY docker/entrypoint.sh /usr/local/bin/rebeca-entrypoint

EXPOSE 80
CMD ["sh", "/usr/local/bin/rebeca-entrypoint"]
