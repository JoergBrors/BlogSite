#!/usr/bin/env bash
# Prüft die .htaccess-Dateien in einem Wegwerf-Apache (Docker): sensible Pfade müssen gesperrt sein, bei richtiger UND bei falscher Dokumentenwurzel.
# Aufruf: bash tests/e2e/htaccess.sh   (benötigt Docker; startet/entfernt nur die Container ht-root und ht-pub)
set -u; export MSYS_NO_PATHCONV=1
R="$(cd "$(dirname "$0")/../.." && pwd)"; T="${TMPDIR:-${TEMP:-/tmp}}/htt-$$"; rm -rf "$T"
mkdir -p "$T/public/assets/css" "$T/public/assets/x" "$T/config" "$T/src" "$T/vendor" "$T/tools" "$T/migrations" "$T/templates"
cp "$R/.htaccess" "$T/.htaccess"; cp "$R/public/.htaccess" "$T/public/.htaccess"
echo '<?php echo "INDEX"; echo isset($_SERVER["HTTP_AUTHORIZATION"]) ? " AUTH:" . $_SERVER["HTTP_AUTHORIZATION"] : (isset($_SERVER["REDIRECT_HTTP_AUTHORIZATION"]) ? " AUTH:" . $_SERVER["REDIRECT_HTTP_AUTHORIZATION"] : " NOAUTH");' > "$T/public/index.php"; echo 'body{}' > "$T/public/assets/css/a.css"
echo '<?php echo "EVIL";' > "$T/public/assets/x/evil.php"; for f in .env dump.sql backup.bak my.cer my.key; do echo SECRET > "$T/public/$f"; done
for d in config src vendor tools migrations templates; do echo SECRET > "$T/$d/.env"; echo '<?php echo "SECRETPHP";' > "$T/$d/x.php"; echo S > "$T/$d/data.sql"; done
echo S > "$T/composer.json"; echo S > "$T/VERSION.txt"
printf 'ServerName localhost\nLoadModule rewrite_module /usr/lib/apache2/modules/mod_rewrite.so\nLoadModule headers_module /usr/lib/apache2/modules/mod_headers.so\n<Directory /var/www/site>\n AllowOverride All\n Require all granted\n</Directory>\n' > "$T/apache.conf"
W="$(cygpath -w "$T" 2>/dev/null || echo "$T")"; SEP=$([ "$W" != "$T" ] && echo '\\' || echo '/')
docker rm -f ht-root ht-pub >/dev/null 2>&1
run(){ docker run -d --name "$1" -p "127.0.0.1:$2:80" -v "$W:/var/www/site" -v "$W${SEP}apache.conf:/etc/apache2/conf-enabled/t.conf:ro" php:8.3-apache sh -c "sed -i 's#/var/www/html#$3#g' /etc/apache2/sites-enabled/000-default.conf && a2enmod rewrite headers >/dev/null && apache2-foreground" >/dev/null; }
run ht-root 18081 /var/www/site; run ht-pub 18082 /var/www/site/public; sleep 7
fail=0
chk(){ port=$1; path=$2; want=$3; got=$(curl -s -H 'X-Forwarded-Proto: https' -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port$path"); body=$(curl -s -H 'X-Forwarded-Proto: https' "http://127.0.0.1:$port$path" | head -c 400)
  if [ "$want" = deny ]; then { [ "$got" = 403 ] || [ "$got" = 404 ]; } && ! echo "$body" | grep -q "SECRET\|EVIL" ; else [ "$got" = 200 ]; fi && echo "PASS $port $path ($got)" || { echo "FAIL $port $path ($got)"; fail=1; }; }
for port in 18081 18082; do
  chk $port /assets/css/a.css ok
  for p in /assets/x/evil.php /.env /dump.sql /backup.bak /my.cer /my.key /config/.env /config/x.php /config/data.sql /src/x.php /vendor/x.php /tools/x.php /migrations/data.sql /templates/x.php /.htaccess /public/.env /index.php.bak; do chk $port $p deny; done
done
# HTTPS-Pflicht und HSTS (ADR-SEC-003): ohne HTTPS nie Inhalt, sondern 301 auf https; hinter dem Proxy (X-Forwarded-Proto) kein Redirect und HSTS auf allen Antworten
for port in 18081 18082; do
  for h in brors.org www.brors.org; do hdr=$(curl -s -i -H "Host: $h" "http://127.0.0.1:$port/artikel?x=1"); echo "$hdr" | head -1 | grep -q " 301 " && echo "$hdr" | grep -qi "^location: https://$h/artikel?x=1" && ! echo "$hdr" | grep -q "INDEX" && echo "PASS $port http $h -> 301 https" || { echo "FAIL $port http $h ($(echo "$hdr" | head -1))"; fail=1; }; done
  hdr=$(curl -s -i -H 'Host: evil.example' "http://127.0.0.1:$port/"); echo "$hdr" | grep -qi "^location: https://brors.org/" && echo "PASS $port fremder Host -> fester Host" || { echo "FAIL $port fremder Host"; fail=1; }
  hdr=$(curl -s -i -H 'Host: brors.org' "http://127.0.0.1:$port/.env"); echo "$hdr" | head -1 | grep -q " 301 " && echo "PASS $port http .env -> 301 (kein Inhalt)" || { echo "FAIL $port http .env"; fail=1; }
  for p in /assets/css/a.css /index.php /nichts-da /.env; do hdr=$(curl -s -i -H 'Host: brors.org' -H 'X-Forwarded-Proto: https' "http://127.0.0.1:$port$p"); echo "$hdr" | head -1 | grep -q " 301 " && { echo "FAIL $port https $p Redirect-Schleife"; fail=1; continue; }; echo "$hdr" | grep -qi "^strict-transport-security: max-age=[0-9]*$" && ! echo "$hdr" | grep -qi "includeSubDomains" && echo "PASS $port HSTS $p" || { echo "FAIL $port HSTS $p"; fail=1; }; done
  hdr=$(curl -s -i "http://127.0.0.1:$port/assets/css/a.css" -H 'Host: brors.org'); echo "$hdr" | grep -qi "^strict-transport-security" && { echo "FAIL $port HSTS über HTTP"; fail=1; } || echo "PASS $port kein HSTS über HTTP"
done
# Authorization-Header (Bearer) muss bei PHP ankommen (MCP-Endpunkt)
for port in 18082; do b=$(curl -s -H 'X-Forwarded-Proto: https' -H 'Authorization: Bearer abcdefghijklmnopqrstu' "http://127.0.0.1:$port/mcp"); echo "$b" | grep -q "AUTH:Bearer abcdefghijklmnopqrstu" && echo "PASS $port Authorization-Header erreicht PHP" || { echo "FAIL $port Authorization-Header ($b)"; fail=1; }; done
for p in /composer.json /VERSION.txt; do chk 18081 $p deny; done
docker rm -f ht-root ht-pub >/dev/null 2>&1; rm -rf "$T"
[ $fail = 0 ] && echo "Alle Prüfungen bestanden" || { echo "FEHLER"; exit 1; }
