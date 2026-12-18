# Nachbau eines Shared-Hosting-Webspace (STRATO-ähnlich): Apache + PHP, .htaccess aktiv, Dokumentenwurzel im Unterordner,
# PHP läuft als derselbe Benutzer, der per SFTP hochlädt, open_basedir, abgeschaltete Shell-Funktionen, kein Cron, kein Shell-Zugang.
# Kein Ersatz für einen Test auf dem echten Tarif (siehe docker/README.md, „Unterschiede zu STRATO“).
ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
      libicu-dev libonig-dev libpng-dev libjpeg-dev libwebp-dev libfreetype6-dev msmtp msmtp-mta openssl ca-certificates \
 && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring intl gd opcache \
 && a2enmod rewrite headers ssl expires deflate \
 && rm -rf /var/lib/apt/lists/*

# Webspace-Benutzer = SFTP-Benutzer (gleiche UID), so wie bei Shared Hosting
ARG WEBSPACE_UID=1001
RUN groupadd -g ${WEBSPACE_UID} webspace && useradd -u ${WEBSPACE_UID} -g webspace -d /var/www/webspace -s /usr/sbin/nologin webspace \
 && mkdir -p /var/www/webspace /etc/ssl/local && chown webspace:webspace /var/www/webspace
ENV APACHE_RUN_USER=webspace APACHE_RUN_GROUP=webspace

COPY php-strato.ini /usr/local/etc/php/conf.d/zz-strato.ini
COPY msmtprc /etc/msmtprc
COPY vhost.conf /etc/apache2/sites-available/000-default.conf
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod 644 /etc/msmtprc && chmod +x /usr/local/bin/entrypoint.sh \
 && rm -f /etc/apache2/sites-enabled/default-ssl.conf \
 && sed -i 's/^ServerTokens .*/ServerTokens Prod/; s/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf

EXPOSE 80 443
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["apache2-foreground"]
