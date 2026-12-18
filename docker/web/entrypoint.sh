#!/bin/sh
set -e
# Selbstsigniertes Zertifikat für https://localhost (nur Test; im Browser einmal bestätigen)
if [ ! -f /etc/ssl/local/localhost.crt ]; then
  openssl req -x509 -nodes -newkey rsa:2048 -days 825 -keyout /etc/ssl/local/localhost.key -out /etc/ssl/local/localhost.crt \
    -subj "/CN=localhost" -addext "subjectAltName=DNS:localhost,IP:127.0.0.1" 2>/dev/null
  chmod 600 /etc/ssl/local/localhost.key
fi
# Webspace gehört dem Webspace-Benutzer (wie nach einem SFTP-Upload)
chown webspace:webspace /var/www/webspace
exec docker-php-entrypoint "$@"
