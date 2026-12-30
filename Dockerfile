FROM php:8.4-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install mysqli \
    && printf '[www]\nclear_env = no\n' > /usr/local/etc/php-fpm.d/zz-mesh.conf \
    && printf 'upload_max_filesize=10M\npost_max_size=12M\nmax_file_uploads=5\nexpose_php=Off\ndisplay_errors=Off\nlog_errors=On\n' > /usr/local/etc/php/conf.d/mesh.ini

WORKDIR /var/www/html
COPY api/ /var/www/html/
COPY nginx.conf /etc/nginx/conf.d/mesh.conf

RUN rm -f /etc/nginx/sites-enabled/default /etc/nginx/sites-available/default \
    && php-fpm -t \
    && php -l /var/www/html/index.php \
    && php -l /var/www/html/health.php \
    && nginx -t \
    && mkdir -p /var/www/private_uploads \
    && chown -R www-data:www-data /var/www/html /var/www/private_uploads

EXPOSE 80
CMD ["sh", "-c", "set -eu; mkdir -p /var/www/private_uploads; chown -R www-data:www-data /var/www/html /var/www/private_uploads; php-fpm -t; nginx -t; php-fpm -F & PHP_FPM_PID=$!; trap 'kill -TERM $PHP_FPM_PID 2>/dev/null || true' TERM INT; exec nginx -g 'daemon off;' -e /dev/stderr"]
