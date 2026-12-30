FROM php:8.4-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install mysqli \
    && printf '%s\\n' '[www]' 'clear_env = no' > /usr/local/etc/php-fpm.d/zz-mesh.conf \
    && printf '%s\\n' 'upload_max_filesize=10M' 'post_max_size=12M' 'max_file_uploads=5' 'expose_php=Off' 'display_errors=Off' 'log_errors=On' > /usr/local/etc/php/conf.d/mesh.ini

WORKDIR /var/www/html
COPY api/ /var/www/html/
COPY nginx.conf /etc/nginx/conf.d/mesh.conf

# Remove Debian's packaged default virtual host and its include to prevent
# a duplicate default_server from shadowing the Meshwary host.
RUN rm -f /etc/nginx/sites-enabled/default /etc/nginx/sites-available/default \
    && sed -i '/sites-enabled/d' /etc/nginx/nginx.conf \
    && php -l /var/www/html/index.php \
    && php -l /var/www/html/health.php \
    && nginx -t \
    && mkdir -p /var/www/private_uploads \
    && chown -R www-data:www-data /var/www/html /var/www/private_uploads

EXPOSE 80
CMD ["sh", "-c", "mkdir -p /var/www/private_uploads && chown -R www-data:www-data /var/www/html /var/www/private_uploads && php-fpm -D && nginx -g 'daemon off;'"]
