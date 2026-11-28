# ============================================================
# Dockerfile: Smart Komposter Web
# Production-ready container based on PHP 8.2 Apache
# ============================================================

FROM php:8.2-apache

# Metadata label
LABEL maintainer="Smart Komposter Engineering"
LABEL description="Smart Komposter Web Dashboard & Telemetry Gateway"

# Install ekstensi PHP yang diperlukan (PDO MySQL, OpCache)
RUN apt-get update && apt-get install -y --no-install-recommends \
    libzip-dev \
    unzip \
    && docker-php-ext-install pdo pdo_mysql \
    && docker-php-ext-enable pdo_mysql \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Aktifkan modul Apache rewrite, headers, dan remoteip untuk reverse proxy
RUN a2enmod rewrite headers remoteip \
    && { \
        echo 'RemoteIPHeader X-Forwarded-For'; \
        echo 'RemoteIPInternalProxy 127.0.0.1/8 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16'; \
    } > /etc/apache2/conf-available/remoteip.conf \
    && a2enconf remoteip \
    && sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Konfigurasi PHP runtime (Timezone WITA, Memory limit, Security)
RUN { \
    echo 'date.timezone = Asia/Makassar'; \
    echo 'memory_limit = 128M'; \
    echo 'upload_max_filesize = 10M'; \
    echo 'post_max_size = 10M'; \
    echo 'max_execution_time = 60'; \
    echo 'expose_php = Off'; \
    echo 'display_errors = Off'; \
    echo 'log_errors = On'; \
    echo 'error_log = /var/log/apache2/php_error.log'; \
} > /usr/local/etc/php/conf.d/smartkomposter.ini

# Set working directory
WORKDIR /var/www/html

# Salin source code proyek
COPY . /var/www/html/

# Atur kepemilikan dan permission agar aman
RUN chown -R www-data:www-data /var/www/html \
    && find /var/www/html -type d -exec chmod 755 {} \; \
    && find /var/www/html -type f -exec chmod 644 {} \;

# Port yang diexpose
EXPOSE 80

# Jalankan Apache foreground
CMD ["apache2-foreground"]
