# ADR-CATALOG-015 – Deep Link Fetching und kontrollierter Internetzugriff
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Der Deep Link Fetcher am Agent ruft Referenzen eines Datensatzes nur gemäß Link-Policy des Catalogs ab (Hosts, Pfade, Dokumenttypen, Tiefe, Anzahl, Größe, Zeit, Rate). Jeder Redirect wird neu geprüft; SSRF-Gateway (`agent/src/gateway/ssrf.mjs`) ist verbindlich; keine Zugangsdaten über Hostgrenzen; keine Paywall-Umgehung; robots.txt/Nutzungsbedingungen beachten.
- Neue Hosts erfordern administrative Freigabe; externe Inhalte erzeugen nie Freigaben. Fehlgeschlagene Abrufe sind **Wissenslücken** und im Bericht/Monitoring sichtbar. Extraktion deterministisch (HTML/XML/JSON/Markdown/PDF-Text); JS-Rendering nur als optionaler isolierter Adapter.
- Native Provider-Websuche ist für Catalog-Recherchen deaktiviert; eine Websuche darf nur als konfigurierter Catalog-Discovery-Adapter laufen.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
