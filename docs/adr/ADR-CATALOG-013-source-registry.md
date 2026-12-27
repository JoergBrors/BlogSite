# ADR-CATALOG-013 – Source Registry und Template-Bibliothek
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Eine **Quelle** (URL/Typ/Zugriffsregeln) wird einmal technisch beschrieben (`source_definitions`, versioniert, mit Zugriffsrichtlinie) und von mehreren Catalogs referenziert (`catalog_sources`). Kompatible Abrufe (gleicher Quell-Key und Richtlinie) werden am Agent nur einmal ausgeführt.
- Templates (Hersteller und Community getrennt klassifiziert) tragen Herkunft, Format, Authentifizierung, Frequenz, Vertrauensniveau, Nutzungsbedingungen, Deep-Link-Richtlinie, Testfälle und einen **Prüfstatus je Quelle** (`verified|unverified|failed` mit Datum). Eine URL gilt nur nach realem Abruf und Parsing als `verified`.

## Umsetzung (Slice B)
Migration 038: `source_definitions` (Schlüssel = SHA-256 über Typ+URL, Prüfstatus `unverified|verified|failed`, `link_policy` für Slice D) und `catalog_sources`; `CatalogRepository::syncRegistry` hält sie bei jedem Speichern aktuell, `registry()` zeigt sie im Catalog Center („Quellenregister“). Agent: `runSource(..., { memo })` – der Worker ruft dieselbe Quelle (Typ+URL) in mehreren Catalogs je Zyklus nur einmal ab. Der Prüfstatus wird bislang nicht automatisch gesetzt (offen, Slice C). Tests: `CatalogTest::testSourceRegistrySharesOneSourceAcrossCatalogs`, Agent-Test „Source Registry am Agent“.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
