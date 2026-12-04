FROM php:8.3-apache
COPY . /var/www/html/
COPY docker-entrypoint.sh /usr/local/bin/site-entrypoint
RUN rm /var/www/html/Dockerfile /var/www/html/docker-entrypoint.sh \
 && chmod +x /usr/local/bin/site-entrypoint \
 && chown -R www-data:www-data /var/www/html \
 && sed -i 's/^Listen 80$/Listen 3000/' /etc/apache2/ports.conf \
 && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:3000>/' /etc/apache2/sites-available/000-default.conf
ENV DATA_DIR=/data
VOLUME /data
EXPOSE 3000
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD curl -fsS -o /dev/null "http://127.0.0.1:3000/api.php?r=slots" || exit 1
ENTRYPOINT ["site-entrypoint"]
CMD ["apache2-foreground"]
