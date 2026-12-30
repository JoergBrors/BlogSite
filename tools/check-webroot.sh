#!/usr/bin/env bash
# Prüft von außen, ob die Domain auf public/ zeigt und interne Pfade nicht ausgeliefert werden (ADR-SEC-003, docs/HOSTING-WEBROOT.md).
# Aufruf: bash tools/check-webroot.sh [https://brors.org https://www.brors.org]   (nur lesende GET-Anfragen, keine Anmeldung)
# Ablauf-Logik: Zeigt der Webroot fälschlich auf den Projektordner, wäre /public/… erreichbar und /composer.json, /VERSION.txt wären 403 (Auffangnetz) statt 404.
set -u
hosts=("$@"); [ ${#hosts[@]} -eq 0 ] && hosts=(https://brors.org https://www.brors.org)
fail=0
code(){ curl -s -m 20 -o /dev/null -w '%{http_code}' "$1"; }
chk(){ local h=$1 p=$2 want=$3 got; got=$(code "$h$p"); case " $want " in *" $got "*) echo "PASS $h$p ($got)";; *) echo "FAIL $h$p ($got, erwartet: $want)"; fail=1;; esac; }
for h in "${hosts[@]}"; do
  # www leitet dauerhaft auf die Hauptadresse um: dann zählt die Weiterleitung (301/308 auf die Startseite ohne www), mehr wird dort nicht ausgeliefert.
  case "$h" in https://www.*)
    apex="https://${h#https://www.}"
    loc=$(curl -s -m 20 -I -o /dev/null -w '%{http_code} %{redirect_url}' "$h/composer.json")
    case "$loc" in "301 $apex/"|"308 $apex/") echo "PASS $h leitet dauerhaft auf $apex um"; continue;; esac;;
  esac
  chk "$h" /manifest.webmanifest "200"                 # liegt direkt im Webroot = public/
  chk "$h" /public/manifest.webmanifest "404"          # 200 hieße: Webroot ist der Projektordner
  chk "$h" /composer.json "404"                        # nicht im Webroot (403 hieße: Auffangnetz aktiv)
  chk "$h" /VERSION.txt "404"
  for p in /config/.env /src/App.php /vendor/autoload.php /.env /.git/config /docker/.env /AGENTS.md /public/index.php; do chk "$h" "$p" "403 404"; done
done
for h in "${hosts[@]}"; do
  if curl -s -m 20 -I "$h/" | grep -qi '^x-powered-by:'; then echo "FAIL $h/ verrät X-Powered-By"; fail=1; else echo "PASS $h/ ohne X-Powered-By"; fi
done
[ $fail = 0 ] && echo "Webroot-Prüfung bestanden" || { echo "FEHLER: Webroot-Prüfung fehlgeschlagen"; exit 1; }
