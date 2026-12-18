#!/usr/bin/env bash
# Baut das Webspace-Paket auf Linux (GitHub Actions) mit demselben Inhalt wie tools/build-release.ps1.
# Aufruf: tools/build-release.sh <Zielordner>   (Ordner darf nicht existieren). Lädt nichts hoch.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
out="${1:?Zielordner angeben}"
[ -e "$out" ] && { echo "Zielordner existiert bereits: $out" >&2; exit 1; }
mkdir -p "$out/config" "$out/tools"
for d in src templates migrations public; do cp -R "$root/$d" "$out/$d"; done
cp "$root/.htaccess" "$out/.htaccess"   # Absicherung bei falscher Dokumentenwurzel
rm -f "$out/public/router.php"                      # nur für den PHP-Entwicklungsserver
for t in bootstrap-token migrate backup restore secret-check rotate-cert audit-prune audit-archive notify-tasks pool-key; do cp "$root/tools/$t.php" "$out/tools/$t.php"; done
cp "$root/config/.env.example" "$out/config/.env.example"
mkdir -p "$out/config/certs"; cp "$root/tools/deny.htaccess" "$out/config/.htaccess"; cp "$root/tools/deny.htaccess" "$out/config/certs/.htaccess"
for f in composer.json composer.lock THIRD_PARTY_NOTICES.md; do cp "$root/$f" "$out/$f"; done
( cd "$out" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress )
# Schutzprüfungen: verbotene Dateien, Syntax, Geheimnisse
bad="$(find "$out" -type f \( -name '.env' -o -name '.env.*' -o -name installed.lock -o -name router.php -o -name '*.key' -o -name '*.pem' -o -name '*.age' \) ! -name '.env.example' || true)"
[ -z "$bad" ] || { echo "Verbotene Dateien im Paket:" >&2; echo "$bad" >&2; exit 1; }
while IFS= read -r f; do php -l "$f" >/dev/null || { echo "PHP-Syntaxfehler: $f" >&2; exit 1; }; done < <(find "$out/src" "$out/public" "$out/templates" "$out/tools" "$out/migrations" -name '*.php')
python3 "$root/tools/secret-scan.py" "$out"
printf 'BlogSite-Paket\nCommit: %s\nGebaut mit: tools/build-release.sh (GitHub Actions %s)\n' "${GITHUB_SHA:-$(git -C "$root" rev-parse HEAD)}" "${GITHUB_RUN_ID:-lokal}" > "$out/VERSION.txt"
echo "Paket: $out ($(find "$out" -type f | wc -l) Dateien)"
