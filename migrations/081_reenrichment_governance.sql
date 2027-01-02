-- Reenrichment nach Aktivierung (P0 Post-Activation): Bindung freigegebener Läufe an Catalog-Version und Plan-Fingerabdruck,
-- Scope-Zustand von Dokumenten (außerhalb des aktuellen Scopes statt Löschung, Historie bleibt). Additiv und idempotent; NULL = unbekannt.
ALTER TABLE enrichment_runs ADD COLUMN IF NOT EXISTS proposal_id BIGINT UNSIGNED NULL;
ALTER TABLE enrichment_runs ADD COLUMN IF NOT EXISTS catalog_version INT NULL;
ALTER TABLE enrichment_runs ADD COLUMN IF NOT EXISTS plan_hash CHAR(16) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS scope_state VARCHAR(16) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS scope_checked_at DATETIME NULL;
