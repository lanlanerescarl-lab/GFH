FROM php:8.3-apache

# System libraries needed to build pdo_pgsql and gd (with JPEG, PNG and WebP support).
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libpq-dev \
        libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql gd opcache \
    && rm -rf /var/lib/apt/lists/*

# Stop the build early if a PHP extension GFH needs is missing (json, mbstring, sodium and fileinfo come with the image).
RUN php -r 'foreach (["pdo_pgsql", "sodium", "gd", "mbstring", "json", "fileinfo", "Zend OPcache"] as $ext) { if (!extension_loaded($ext)) { fwrite(STDERR, "Missing extension: $ext\n"); exit(1); } } $gd = gd_info(); if (empty($gd["JPEG Support"]) || empty($gd["PNG Support"]) || empty($gd["WebP Support"])) { fwrite(STDERR, "GD lacks JPEG/PNG/WebP support\n"); exit(1); }'

# Apache modules: front-controller rewrites, response headers, cache lifetimes, real visitor address.
RUN a2enmod rewrite headers expires remoteip

WORKDIR /var/www/html

# The application. Secrets and tests are left out by .dockerignore.
COPY . /var/www/html

# Production settings. Windows line endings (CRLF) are stripped so the shell script and the configs always work.
COPY docker/php.ini /usr/local/etc/php/conf.d/99-gfh.ini
COPY docker/apache-gfh.conf /etc/apache2/sites-available/000-default.conf
COPY docker/entrypoint.sh /usr/local/bin/gfh-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/etc/php/conf.d/99-gfh.ini /etc/apache2/sites-available/000-default.conf /usr/local/bin/gfh-entrypoint.sh \
    && chmod +x /usr/local/bin/gfh-entrypoint.sh

# Copy the apps' CSS, JavaScript and fonts into public/assets/ when the image is built.
RUN php bin/publish-assets.php \
    && mkdir -p /var/www/html/storage/logs /var/www/html/storage/sessions /var/www/html/storage/uploads \
    && chown -R www-data:www-data /var/www/html/storage

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/gfh-entrypoint.sh"]
