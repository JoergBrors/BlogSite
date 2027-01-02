-- Textqualität extrahierter Dokumente (P1 PDF Extraction Quality): Status, Kennzahlen, Ursachen, unzuverlässige Seiten; Adapterversion und Qualität je Revision.
-- Additiv und idempotent; NULL = unbekannt (ältere Dokumente, ältere Agents). Revisionen bleiben erhalten (Historie), auch bei erneuter Extraktion mit neuem Adapter.
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS quality_status VARCHAR(12) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS quality_metrics TEXT NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS quality_causes VARCHAR(400) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS unreliable_pages VARCHAR(400) NULL;
ALTER TABLE technical_document_revisions ADD COLUMN IF NOT EXISTS adapter_version VARCHAR(32) NULL;
ALTER TABLE technical_document_revisions ADD COLUMN IF NOT EXISTS quality_status VARCHAR(12) NULL;
