-- Catalogs: vom Agent gemeldeter naechster Abruf je Quelle (ADR-CATALOG-005, additiv)
ALTER TABLE catalog_runs ADD COLUMN IF NOT EXISTS next_at DATETIME NULL;
