FROM php:8.4-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx libonig-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install mysqli mbstring opcache \
    && printf '[www]\nclear_env = no\n' > /usr/local/etc/php-fpm.d/zz-mesh.conf \
    && printf 'upload_max_filesize=10M\npost_max_size=12M\nmax_file_uploads=5\nmemory_limit=128M\nmax_execution_time=60\nexpose_php=Off\ndisplay_errors=Off\nlog_errors=On\nopcache.enable=1\nopcache.memory_consumption=96\nopcache.max_accelerated_files=10000\nopcache.validate_timestamps=1\n' > /usr/local/etc/php/conf.d/mesh.ini

WORKDIR /var/www/html
COPY api/ /var/www/html/
COPY nginx.conf /etc/nginx/conf.d/mesh.conf
COPY nginx-main.conf /etc/nginx/nginx.conf

RUN rm -rf /etc/nginx/sites-enabled /etc/nginx/sites-available \
    && mkdir -p /var/cache/nginx/client_temp /var/cache/nginx/proxy_temp /var/cache/nginx/fastcgi_temp /var/cache/nginx/uwsgi_temp /var/cache/nginx/scgi_temp /var/www/private_uploads \
    && php-fpm -t \
    && find /var/www/html -type f -name '*.php' -print0 | xargs -0 -r -n1 php -l \
    && nginx -t \
    && chown -R www-data:www-data /var/www/html /var/www/private_uploads /var/cache/nginx

EXPOSE 80
CMD ["sh", "-c", "set -eu; mkdir -p /var/www/private_uploads /var/cache/nginx/client_temp /var/cache/nginx/proxy_temp /var/cache/nginx/fastcgi_temp /var/cache/nginx/uwsgi_temp /var/cache/nginx/scgi_temp; chown -R www-data:www-data /var/www/html /var/www/private_uploads /var/cache/nginx; php-fpm -t; nginx -t; php-fpm -F & PHP_FPM_PID=$!; trap 'kill -TERM $PHP_FPM_PID 2>/dev/null || true' TERM INT; exec nginx -g 'daemon off;' -e /dev/stderr"]
