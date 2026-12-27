-- Oeffentliche Vorlagen (ADR-RESEARCH-008): Einreichungen koennen Recherche-Vorlagen oder einzelne Catalogs sein und von einem Administrator oeffentlich bereitgestellt werden. Nur additiv.
ALTER TABLE component_submissions ADD COLUMN IF NOT EXISTS kind VARCHAR(12) NOT NULL DEFAULT 'component';
ALTER TABLE component_submissions ADD COLUMN IF NOT EXISTS is_public TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE component_submissions MODIFY COLUMN result_key VARCHAR(60) NULL;
ALTER TABLE component_submissions ADD INDEX IF NOT EXISTS ix_cs_public (is_public, status, kind);
