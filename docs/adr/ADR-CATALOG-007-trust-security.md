# ADR-CATALOG-007 – Trust und Sicherheit
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- **Definitionen sind Daten:** `CatalogSchema` lehnt Schlüssel für Zugangsdaten und Ausführung (`secret`, `password`, `token`, `script`, `exec`, `command`, `eval`, `shell` …) in jeder Tiefe ab; nur feste Verarbeitungsbausteine und Feldpfade. `policy` ist fest `reviewRequired: true`, `autoPublish: false`.
- **Import und Vorlagen aktivieren nie:** Catalogs und Quellen starten deaktiviert; Aktivierung ist eine bewusste Aktion mit Audit (ADR-CATALOG-006).
- **Abruf nur am Agent** über das SSRF-geschützte Gateway (nur https, öffentliche Adressen, Weiterleitungen geprüft, 5 MB, Zeitlimit); der XML-Parser lehnt DOCTYPE/ENTITY ab (XXE, Billion Laughs).
- **Untrusted Inhalte:** Quelleninhalte erreichen Modelle nur als gekennzeichneter, unvertrauenswürdiger Kontext (Prompt-Injection); Agenten/MCP veröffentlichen nie.
- **Datenschutz:** Klartext-Ergebnisse zentral nur bei `visibility=public` (ADR-CATALOG-011); private Catalogs lokal oder verschlüsselt.
- **Rechte:** Ansehen `control.view`, Ändern `workload.manage`; POST mit CSRF, Rate-Limit, Audit.
- Quellenbedingungen/Urheberrecht: je Quelle `docs/CATALOG-SOURCES.md`; Community-Quellen sind als „nicht bestätigt“ zu behandeln.

Tests: `CatalogTest` (Verbote, Policy, private Catalogs), `agent/test/catalog.test.mjs` (XXE, Größe, SSRF).
