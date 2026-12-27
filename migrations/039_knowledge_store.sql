-- Knowledge Store (ADR-DATA-001..003): Belege, Entitaeten, Fakten, Beziehungen, Dokumente. Additiv, nur oeffentliche Inhalte.
CREATE TABLE IF NOT EXISTS evidence_records (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  catalog_id   INT UNSIGNED NULL,
  record_id    BIGINT UNSIGNED NULL,
  source_url   VARCHAR(500) NOT NULL DEFAULT '',
  content_hash CHAR(64) NOT NULL,
  excerpt      VARCHAR(500) NOT NULL DEFAULT '',
  retrieved_at DATETIME NOT NULL,
  KEY ix_ev_catalog (catalog_id, retrieved_at),
  KEY ix_ev_hash (content_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS technical_entities (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entity_key CHAR(64) NOT NULL,
  etype      VARCHAR(20) NOT NULL,
  name       VARCHAR(190) NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY ux_entity_key (entity_key),
  KEY ix_entity_type (etype, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS technical_facts (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entity_id   BIGINT UNSIGNED NOT NULL,
  predicate   VARCHAR(40) NOT NULL,
  value       VARCHAR(300) NOT NULL,
  origin      VARCHAR(10) NOT NULL,
  status      VARCHAR(12) NOT NULL DEFAULT 'unvalidated',
  evidence_id BIGINT UNSIGNED NULL,
  observed_at DATETIME NOT NULL,
  fact_hash   CHAR(64) NOT NULL,
  UNIQUE KEY ux_fact (fact_hash),
  KEY ix_fact_entity (entity_id, predicate),
  CONSTRAINT fk_fact_entity FOREIGN KEY (entity_id) REFERENCES technical_entities(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS technical_relationships (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  from_id     BIGINT UNSIGNED NOT NULL,
  rel         VARCHAR(40) NOT NULL,
  to_id       BIGINT UNSIGNED NOT NULL,
  origin      VARCHAR(10) NOT NULL,
  evidence_id BIGINT UNSIGNED NULL,
  created_at  DATETIME NOT NULL,
  UNIQUE KEY ux_rel (from_id, rel, to_id, origin),
  CONSTRAINT fk_rel_from FOREIGN KEY (from_id) REFERENCES technical_entities(id) ON DELETE CASCADE,
  CONSTRAINT fk_rel_to FOREIGN KEY (to_id) REFERENCES technical_entities(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS technical_documents (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  catalog_id   INT UNSIGNED NOT NULL,
  source_id    VARCHAR(40) NOT NULL DEFAULT '',
  url          VARCHAR(500) NOT NULL,
  url_hash     CHAR(64) NOT NULL,
  title        VARCHAR(300) NOT NULL DEFAULT '',
  content_type VARCHAR(40) NOT NULL DEFAULT '',
  content_hash CHAR(64) NOT NULL,
  fetched_at   DATETIME NOT NULL,
  UNIQUE KEY ux_doc (catalog_id, url_hash),
  CONSTRAINT fk_doc_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS technical_document_sections (
  id       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  doc_id   BIGINT UNSIGNED NOT NULL,
  position SMALLINT UNSIGNED NOT NULL,
  heading  VARCHAR(200) NOT NULL DEFAULT '',
  body     TEXT NOT NULL,
  KEY ix_sec_doc (doc_id, position),
  FULLTEXT KEY ft_sec (heading, body),
  CONSTRAINT fk_sec_doc FOREIGN KEY (doc_id) REFERENCES technical_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE catalog_records ADD FULLTEXT INDEX IF NOT EXISTS ft_catrec (title, summary);
