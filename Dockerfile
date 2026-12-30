FROM php:8.4-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install mysqli \
    && sed -i 's/^;*clear_env = yes/clear_env = no/' /usr/local/etc/php-fpm.d/www.conf \
    && printf 'upload_max_filesize=10M\\npost_max_size=12M\\nmax_file_uploads=5\\nexpose_php=Off\\ndisplay_errors=Off\\nlog_errors=On\\n' > /usr/local/etc/php/conf.d/mesh.ini

WORKDIR /var/www/html
COPY api/ /var/www/html/
COPY nginx.conf /etc/nginx/sites-enabled/default
RUN php -l /var/www/html/index.php \
    && mkdir -p /var/www/private_uploads \
    && chown -R www-data:www-data /var/www/html /var/www/private_uploads

EXPOSE 80
CMD ["sh", "-c", "mkdir -p /var/www/private_uploads && chown -R www-data:www-data /var/www/private_uploads && php-fpm -D && nginx -g 'daemon off;'"]
