# GO International – "Étudier en France" landing page
# Static page + one PHP endpoint (lead.php). Built for Coolify (or any Docker host).
FROM php:8.3-apache

# Apache: compression, cache headers, real visitor IP behind Coolify's proxy; no directory listings.
# Debian's global deflate.conf is removed so the site's rule (Brotli first, then gzip) decides.
RUN a2enmod headers expires deflate remoteip \
 && (a2enmod brotli || true) \
 && a2dismod -f autoindex status \
 && rm -f /etc/apache2/mods-enabled/deflate.conf \
 && mkdir -p /data/leads \
 && chown -R www-data:www-data /data

COPY docker/apache-site.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-landing.ini
COPY docker/entrypoint.sh /usr/local/bin/landing-entrypoint
RUN chmod +x /usr/local/bin/landing-entrypoint

# Only the public files go into the web root
COPY --chown=www-data:www-data index.html lead.php /var/www/html/
COPY --chown=www-data:www-data assets/ /var/www/html/assets/

# Leads are written outside the web root. Mount a persistent volume on /data (see README).
ENV LEADS_DIR=/data/leads \
    TZ=Africa/Casablanca

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
  CMD curl -fsS -o /dev/null http://127.0.0.1/ || exit 1

ENTRYPOINT ["landing-entrypoint"]
CMD ["apache2-foreground"]
