-- ADR-UX-004: Komponenten archivieren statt löschen (Historie bleibt). Additiv.
ALTER TABLE workloads ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL;
