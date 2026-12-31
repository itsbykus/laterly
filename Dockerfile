FROM php:8.5-apache

# The official image already ships every extension we need; fail the build if that ever changes.
RUN for ext in pdo_sqlite sodium curl mbstring; do php -m | grep -qix "$ext" || { echo "missing PHP extension: $ext"; exit 1; }; done \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'expose_php = Off\n' > "$PHP_INI_DIR/conf.d/app.ini" \
    && a2enmod headers \
    && echo 'Listen 8080' > /etc/apache2/ports.conf \
    && install -d -o www-data -g www-data -m 0700 /data

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
COPY src /app/src
COPY bin /app/bin
COPY templates /app/templates
COPY public /app/public
# The build context may come from a file system without Unix permissions.
RUN chmod -R a+rX /app && chmod 0755 /usr/local/bin/app-entrypoint

WORKDIR /app
# Scheduled tasks run through "docker exec" and inherit this user, so /data stays writable for the site.
USER www-data
EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS -o /dev/null "http://127.0.0.1:8080/api.php?action=health" || exit 1

ENTRYPOINT ["app-entrypoint"]
CMD ["apache2-foreground"]
