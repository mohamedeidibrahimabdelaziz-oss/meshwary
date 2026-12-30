FROM php:8.4-apache

RUN docker-php-ext-install mysqli \
    && a2enmod rewrite headers

WORKDIR /var/www/html
COPY api/ /var/www/html/

RUN mkdir -p /var/www/private_uploads \
    && printf '%s\\n' \
       'ServerTokens Prod' \
       'ServerSignature Off' \
       'Header always set X-Content-Type-Options "nosniff"' \
       'Header always set Referrer-Policy "strict-origin-when-cross-origin"' \
       'Header always set X-Frame-Options "DENY"' \
       > /etc/apache2/conf-available/mesh-security.conf \
    && a2enconf mesh-security \
    && chown -R www-data:www-data /var/www/html

EXPOSE 80
CMD ["sh", "-c", "mkdir -p /var/www/private_uploads && chown -R www-data:www-data /var/www/private_uploads && apache2-foreground"]
