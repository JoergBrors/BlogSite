-- Deep Link Fetching (ADR-CATALOG-015): Status je Referenz; nicht abrufbare Dokumente sind sichtbare Wissensluecken. Additiv.
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'ok';
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS parent_record_id BIGINT UNSIGNED NULL;
