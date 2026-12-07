ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-apache

RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite \
    && sed -ri 's#DocumentRoot /var/www/html#DocumentRoot /var/www/html/public\n    <Directory /var/www/html/public>\n        AllowOverride All\n    </Directory>#' \
        /etc/apache2/sites-available/000-default.conf
