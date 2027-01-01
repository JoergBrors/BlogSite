-- Dokumente erweitern (ADR-CATALOG-031, M8): Revision, Extraktions-/Indexstatus, Adapterversion, Größe, Datenklasse/Gültigkeit; Tabellen mit Struktur; Revisionsverlauf.
-- Additiv und idempotent; alte Zeilen und alte Agents lassen die neuen Spalten leer (NULL = unbekannt).
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS revision INT NOT NULL DEFAULT 1;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS extraction_status VARCHAR(20) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS index_status VARCHAR(20) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS adapter_version VARCHAR(32) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS bytes INT UNSIGNED NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS data_class VARCHAR(16) NULL;
ALTER TABLE technical_documents ADD COLUMN IF NOT EXISTS valid_until DATE NULL;

CREATE TABLE IF NOT EXISTS technical_document_tables (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    doc_id     BIGINT UNSIGNED NOT NULL,
    position   SMALLINT UNSIGNED NOT NULL,
    heading    VARCHAR(200) NOT NULL DEFAULT '',
    header     TEXT NOT NULL,
    row_count  INT UNSIGNED NOT NULL DEFAULT 0,
    sample     MEDIUMTEXT NULL,
    KEY ix_tab_doc (doc_id, position),
    CONSTRAINT fk_tab_doc FOREIGN KEY (doc_id) REFERENCES technical_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS technical_document_revisions (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    doc_id       BIGINT UNSIGNED NOT NULL,
    revision     INT NOT NULL,
    content_hash CHAR(64) NOT NULL,
    fetched_at   DATETIME NOT NULL,
    KEY ix_drev_doc (doc_id, revision),
    CONSTRAINT fk_drev_doc FOREIGN KEY (doc_id) REFERENCES technical_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
