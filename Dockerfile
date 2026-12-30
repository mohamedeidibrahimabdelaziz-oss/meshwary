FROM php:8.3-apache

RUN docker-php-ext-install mysqli     && a2enmod rewrite headers

WORKDIR /var/www/html
COPY api/ /var/www/html/

RUN mkdir -p /var/www/html/uploads/id_images /var/www/html/uploads/cv_files /var/www/html/exports     && chown -R www-data:www-data /var/www/html

EXPOSE 80
