# ADR-CATALOG-015 – Deep Link Fetching und kontrollierter Internetzugriff
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Der Deep Link Fetcher am Agent ruft Referenzen eines Datensatzes nur gemäß Link-Policy des Catalogs ab (Hosts, Pfade, Dokumenttypen, Tiefe, Anzahl, Größe, Zeit, Rate). Jeder Redirect wird neu geprüft; SSRF-Gateway (`agent/src/gateway/ssrf.mjs`) ist verbindlich; keine Zugangsdaten über Hostgrenzen; keine Paywall-Umgehung; robots.txt/Nutzungsbedingungen beachten.
- Neue Hosts erfordern administrative Freigabe; externe Inhalte erzeugen nie Freigaben. Fehlgeschlagene Abrufe sind **Wissenslücken** und im Bericht/Monitoring sichtbar. Extraktion deterministisch (HTML/XML/JSON/Markdown/PDF-Text); JS-Rendering nur als optionaler isolierter Adapter.
- Native Provider-Websuche ist für Catalog-Recherchen deaktiviert; eine Websuche darf nur als konfigurierter Catalog-Discovery-Adapter laufen.

## Umsetzung (Slice D, Stand)
- Link-Richtlinie im Catalog (`linkPolicy`: `enabled`, `hosts`, `paths`, `types`, `maxLinks` 1–5, `maxBytes`; Standard aus, ohne Hosts nie aktiv), validiert in `CatalogSchema::linkPolicy`, Pflege im Catalog Center (Übersicht → „Deep Links“, versioniert, auditiert). Host-Freigabe ist damit eine bewusste Admin-Entscheidung.
- Agent: `agent/src/catalog/deeplink.mjs` (`fetchReference`: https, Host/Pfad/Typ/Größe, jede Weiterleitung über `safeFetch` erneut gegen die Hostliste, SSRF-Prüfung) und `extract.mjs` (deterministisch HTML → Abschnitte/Tabellen/Listen, JSON, Text, Markdown); Fakten über `facts.mjs`. Der Worker ruft Links neuer Einträge ab (≤20 je Zyklus, Erfolge 7 Tage, Fehler 1 Tag nicht erneut).
- Server: `op: document` erzwingt dieselbe Link-Richtlinie erneut (Host/Pfad, öffentlicher aktiver Catalog); Ablage in `technical_documents` + `_sections` mit Beleg und Fakten (Herkunft `extracted`); Fehler werden als Wissenslücke (`status` ≠ `ok`) gespeichert und im Catalog Center angezeigt. Migration 040/041.
- Abfrage-Operationen der Connect-API (`search`, `get_item`, `get_evidence`, `get_document`, `get_changes`, `get_related`, `gaps`) liefern das Catalog-Werkzeug-Verhalten; FULLTEXT über Einträge und Abschnitte.
**Offen:** PDF-Extraktion (Typ wird abgelehnt), optionaler isolierter JS-Rendering-Adapter, robots.txt-Auswertung, Linktiefe > 1, Anbindung der Operationen als Tool-Aufrufe im LLM-Lauf der Provider (kommt mit dem Orchestrator, Slice E; bis dahin nur API/Agent-Funktionen). Tests: Agent „Deep Link Fetcher“ und „Worker: Deep Links“, `CatalogTest::testLinkPolicyValidationAndDocumentStoreEnforcesHosts`, `::testSearchEvidenceChangesAndRelatedItems`.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
