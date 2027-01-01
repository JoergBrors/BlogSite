-- Konfigurationsbewusster Lebenszyklus der Anreicherung (ADR-CATALOG-031): mit welcher Konfiguration wurde ein Ergebnis ausgewertet.
-- Additiv und idempotent; alte Zeilen und alte Agents lassen die Spalten leer (NULL = unbekannt, nie "aktuell" geraten). Zeiten UTC.
ALTER TABLE catalog_enrichment_results ADD COLUMN IF NOT EXISTS rule_hash CHAR(16) NULL;
ALTER TABLE catalog_enrichment_results ADD COLUMN IF NOT EXISTS link_policy_hash VARCHAR(16) NULL;
ALTER TABLE catalog_enrichment_results ADD COLUMN IF NOT EXISTS fact_schema_hash VARCHAR(16) NULL;
ALTER TABLE catalog_enrichment_results ADD COLUMN IF NOT EXISTS adapter_version VARCHAR(32) NULL;
ALTER TABLE catalog_enrichment_results ADD COLUMN IF NOT EXISTS evaluated_config_hash CHAR(16) NULL;
ALTER TABLE catalog_enrichment_results ADD COLUMN IF NOT EXISTS evaluated_at DATETIME NULL;
ALTER TABLE catalog_enrichment_results ADD COLUMN IF NOT EXISTS lifecycle_state VARCHAR(16) NULL;
