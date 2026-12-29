# ADR-CATALOG-024 – Universal Lookup & Content Enrichment (Catalog SchemaVersion 2)

Status: umgesetzt auf Branch `feature/catalog-enrichment`, **noch nicht freigegeben/deployt** (Stand 2026-12-29; Nachweis und Grenzen: CATALOG-ENRICHMENT.md) · ergänzt ADR-CATALOG-014/015/016/023 · Stufe: wird meilensteinweise umgesetzt (Stand siehe [CATALOG-ENRICHMENT.md](../CATALOG-ENRICHMENT.md))

## Problem
Der Catalog liefert Listeneinträge; Lookup-Quellen (ADR-CATALOG-016) kennen nur CVE/GHSA/ADV, Deep Links (ADR-CATALOG-015) rufen Referenzen nur nach Link-Richtlinie ab. Es fehlt eine konfigurierbare, deterministische Anreicherung (Originalartikel, Kennungen, Referenzen, Ketten) ohne KI-Kosten.

## Entscheidung
- **Additive SchemaVersion 2.** `schemaVersion` fehlend/1 wird von `CatalogSchema::validate` unverändert verarbeitet (Golden-Test `tests/fixtures/catalog-v1-golden.json`); V1 wird nie automatisch umgeschrieben. `schemaVersion: 2` wird von `CatalogSchemaV2` geprüft und enthält zusätzlich den Block `enrichment`. Andere Versionen werden abgewiesen. Der Block `sources[].lookup` bleibt unverändert gültig.
- **Regeln stehen in der Catalog-Definition** (ein Modell für Assistent und JSON). Versionierung, Wiederherstellung und Audit liefern `catalog_versions`; deshalb keine eigenen Tabellen für Regeln, Regelversionen und Vorlagen. Vorlagen sind Dateien (`catalogs/enrichment-templates`).
- **Ausführung nur am Agent** (`agent/src/catalog/enrich/`). Der Server (STRATO) ruft nie fremde URLs ab; er validiert, speichert, zeigt an und erzwingt beim Ablegen erneut die `allowedHosts` der gespeicherten Regel.
- **Provider-Registry** mit einheitlicher Schnittstelle. Phase 1: `article_url`, `reference_url`, `json_api`, `legacy_lookup` (Adapter auf die bestehende Lookup-Ausführung, keine Kopie). Weitere Typen (`vendor_advisory`, `doi`, …) werden nur registriert, nicht neu gebaut.
- **Extraktion deterministisch:** HTML-Metadaten, Open Graph, JSON-LD, Artikeltext (vorhandene `extract.mjs`), JSON-Pfad (vorhandene Pfadsyntax), feste Kennungsmuster (cve, ghsa, cwe, mitre_attack), Link-Erkennung. Kein ausführbarer Code, keine frei wählbaren regulären Ausdrücke. Jeder Wert trägt Herkunft (Regel, URL, Methode).
- **Ketten:** `dependsOn`, `when`, Eingabefelder aus fester Liste; Zyklen werden bei der Validierung abgewiesen. `legacy_lookup` verweist auf Quellen (auch anderer Catalogs); fehlende oder deaktivierte Ziele ergeben einen Status, keinen Abbruch.
- **Sicherheit:** dieselbe URL-Prüfung (`safeFetch`: HTTPS, Allowlist, private Adressen gesperrt, DNS-Pinning, jede Weiterleitung neu geprüft) im Testlabor wie im Lauf; Byte-, Zeit-, Tiefen-, Anfragelimits; Cache nie für private Catalogs global; Inhalte sind Daten, nie Anweisungen; keine Paywall-Umgehung; Roh-Body wird nicht gespeichert.
- **Speicherung:** vorhandene Wissenstabellen (`technical_documents`, `_facts`, `_relationships`, `evidence_records`) werden wiederverwendet; additiv neu: Ergebnisse, Kennungen, Referenzen, Läufe (Migration 055).
- **Veröffentlichung** bleibt ausgeschlossen (`autoPublish: false`, Prüfung Pflicht).

## Abgrenzung (offen)
CSS-Selektor/XPath/Wörterbuch (benötigen HTML-Parser-Abhängigkeit), weitere Provider, KI-Extraktion, Ereignis-Deduplizierung, PDF/JS-Rendering, robots.txt, serverseitiger zentraler HTTP-Cache.

## Tests
V1-Golden, `CatalogV2Test`, `agent/test/enrich.test.mjs` (synthetische Fixtures, keine Live-Abrufe).
