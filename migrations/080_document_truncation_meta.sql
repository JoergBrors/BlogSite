-- Dokumente: ausdrückliche Kürzungsangaben und Klassifikation (ADR-CATALOG-031, Regressionskorrektur GMM).
-- Additiv und idempotent; NULL = unbekannt (alte Zeilen und alte Agents). Nie stillschweigend kürzen: truncated/original_chars/stored_chars belegen den Umfang.
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS truncated TINYINT(1) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS original_chars INT UNSIGNED NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS stored_chars INT UNSIGNED NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS doc_type VARCHAR(24) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS season SMALLINT NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS doc_class VARCHAR(24) NULL;
