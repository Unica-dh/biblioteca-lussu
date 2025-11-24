FROM php:8.2-fpm

WORKDIR /var/www/html/biblioteca-lussu

RUN apt-get update && apt-get install -y \
    libjpeg-dev \
    libpng-dev \
    libwebp-dev \
    libfreetype-dev \
    libzip-dev \
    libicu-dev \
    libxml2-dev \
    libonig-dev \
    libxslt1-dev \
    unzip \
    git \
    imagemagick \
    pkg-config \
    && docker-php-ext-configure gd --enable-gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) gd pdo pdo_mysql mbstring zip intl opcache \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

RUN php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');" \
&& php composer-setup.php --install-dir=/usr/local/bin --filename=composer \
&& php -r "unlink('composer-setup.php');" \
&& composer --version

RUN mkdir -p /var/log/php-fpm && chown -R www-data:www-data /var/log/php-fpm

COPY ./docker/php-fpm/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY ./docker/php-fpm/php-custom.ini /usr/local/etc/php/conf.d/custom.ini
COPY ./docker/php-fpm/php-fpm.conf /usr/local/etc/php-fpm.d/www.conf

CMD ["php-fpm"]