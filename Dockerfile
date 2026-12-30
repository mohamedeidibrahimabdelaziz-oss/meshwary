FROM php:8.4-apache

RUN docker-php-ext-install mysqli \
    && rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.* /etc/apache2/mods-enabled/mpm_prefork.* \
    && a2enmod mpm_prefork rewrite headers \
    && printf 'upload_max_filesize=10M\\npost_max_size=12M\\nmax_file_uploads=5\\nexpose_php=Off\\ndisplay_errors=Off\\nlog_errors=On\\n' > /usr/local/etc/php/conf.d/mesh.ini

WORKDIR /var/www/html
COPY api/ /var/www/html/
RUN php -l /var/www/html/index.php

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
