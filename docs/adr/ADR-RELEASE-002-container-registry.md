# ADR-RELEASE-002 – Docker Container Registry
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

- Image `ghcr.io/joergbrors/blogsite-agent`, Tags `<version>`, `<version>-<commit>`, zusätzlich `latest` (nicht für reproduzierbare Installationen). Produktive Compose-Dateien verweisen auf **Version@Digest**.
- Veröffentlichung nur nach **ausdrücklicher Release-Freigabe** (geschützte Umgebung `release`), Multi-Arch (amd64, arm64), Berechtigungen minimal (`packages: write` nur im Release-Job).
- Offline-Archiv (`docker save`) optional als Release-Artefakt mit Prüfsumme. Die Supportseite zeigt Pull-Befehl, Compose, Digest und Archiv **nur**, wenn sie im Manifest stehen.
