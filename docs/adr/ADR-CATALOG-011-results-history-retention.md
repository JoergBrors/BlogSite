# ADR-CATALOG-011 – Ergebnisablage, Historie und Aufbewahrung
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Der Agent liefert normalisierte Datensätze (Datenmodell: `external_id, title, summary, canonical_url, published_at, updated_at, effective_at, vendor, products, classification, trust_level, relevance_score, evidence, attributes`) an STRATO; Ablage idempotent je (Catalog, Quelle, `external_id`) in `catalog_records`.
- **Historie:** Eine Revision (`catalog_record_revisions`) entsteht bei der ersten Sichtung und jedes Mal, wenn sich der `content_hash` ändert. Jeder Abruf wird in `catalog_runs` protokolliert (neu/geändert/gleich/verworfen, Code, Schema-Drift).
- **Aufbewahrung je Catalog:** `retention_days` (Ergebnisse) und `history_days` (Revisionen), 1–730 Tage, Standard 90; je Quelle darf die Frist nur kürzer sein. Teil der versionierten Definition (Rollback möglich). Bereinigung ohne Dauerprozess: opportunistisch bei jeder Datenübernahme (Pakete zu 500) und per Verwaltungsaktion; `purgeable()` zeigt vor dem Verkürzen, wie viele Datensätze entfielen.
- **Datenschutz:** Nur `visibility=public`-Catalogs speichern Klartext-Ergebnisse auf STRATO (öffentliche Quellen; Zweckbindung wie ADR-CONNECT-013/015). Private Catalogs lehnen die Übernahme ab (`ingest`); ihre Ergebnisse bleiben lokal am Agent oder laufen age-verschlüsselt über die bestehende Ergebnisstrecke. Inhalte gelten als unvertrauenswürdig (Prompt-Injection) und werden nie automatisch veröffentlicht.
- Speicherabschätzung: je Datensatz ≈ 2–6 KB plus Revisionen; bei 90 Tagen und ~1 300 Meldungen/Woche ≈ 20–60 MB – im STRATO-Kontingent unkritisch; Frist je Catalog begrenzbar.

Tests: `CatalogTest::testIngestIsIdempotentAndKeepsHistory`, `::testRetentionIsPerCatalog`, `::testPrivateOrDisabledCatalogsStoreNothing`.
