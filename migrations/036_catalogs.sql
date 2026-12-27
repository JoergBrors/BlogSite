-- Catalog Management Center (ADR-CATALOG-001/011): versionierte Catalog-Definitionen, normalisierte Ergebnisse, Historie, Aufbewahrung je Catalog. Nur additiv.
-- Definitionen enthalten weder Zugangsdaten noch Code. Klartext-Ergebnisse speichern nur oeffentliche Catalogs.
CREATE TABLE IF NOT EXISTS catalogs (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  catalog_key     VARCHAR(60) NOT NULL,
  name            VARCHAR(80) NOT NULL,
  category        VARCHAR(30) NOT NULL DEFAULT 'other',
  visibility      ENUM('public','private') NOT NULL DEFAULT 'public',
  is_template     TINYINT(1) NOT NULL DEFAULT 0,
  enabled         TINYINT(1) NOT NULL DEFAULT 0,
  current_version INT UNSIGNED NOT NULL DEFAULT 1,
  retention_days  SMALLINT UNSIGNED NOT NULL DEFAULT 90,
  history_days    SMALLINT UNSIGNED NOT NULL DEFAULT 90,
  created_by      VARCHAR(64) NULL,
  created_at      DATETIME NOT NULL,
  updated_at      DATETIME NOT NULL,
  UNIQUE KEY uq_catalog_key (catalog_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS catalog_versions (
  catalog_id  INT UNSIGNED NOT NULL,
  version_no  INT UNSIGNED NOT NULL,
  definition  MEDIUMTEXT NOT NULL,
  checksum    CHAR(64) NOT NULL,
  created_by  VARCHAR(64) NULL,
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (catalog_id, version_no),
  CONSTRAINT fk_catv_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS catalog_checks (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  catalog_id  INT UNSIGNED NOT NULL,
  source_id   VARCHAR(40) NOT NULL DEFAULT '',
  level       ENUM('source','catalog','component','runtime') NOT NULL DEFAULT 'source',
  code        VARCHAR(40) NOT NULL,
  detail      VARCHAR(300) NOT NULL DEFAULT '',
  checked_at  DATETIME NOT NULL,
  KEY ix_catchk (catalog_id, checked_at),
  CONSTRAINT fk_catchk_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Aktueller Stand je Meldung (Datenmodell ADR-CATALOG-001 §9).
CREATE TABLE IF NOT EXISTS catalog_records (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  catalog_id      INT UNSIGNED NOT NULL,
  source_id       VARCHAR(40) NOT NULL,
  external_id     VARCHAR(190) NOT NULL,
  catalog_version INT UNSIGNED NOT NULL,
  title           VARCHAR(300) NOT NULL,
  summary         TEXT NULL,
  canonical_url   VARCHAR(500) NOT NULL DEFAULT '',
  published_at    DATETIME NULL,
  updated_at      DATETIME NULL,
  effective_at    DATETIME NULL,
  retrieved_at    DATETIME NOT NULL,
  first_seen_at   DATETIME NOT NULL,
  vendor          VARCHAR(80) NOT NULL DEFAULT '',
  products        VARCHAR(300) NOT NULL DEFAULT '',
  classification  VARCHAR(40) NOT NULL DEFAULT '',
  trust_level     VARCHAR(20) NOT NULL DEFAULT 'unknown',
  relevance_score SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  content_hash    CHAR(64) NOT NULL,
  evidence        TEXT NULL,
  attributes      TEXT NULL,
  revisions       INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_catrec (catalog_id, source_id, external_id),
  KEY ix_catrec_time (catalog_id, retrieved_at),
  KEY ix_catrec_pub (catalog_id, published_at),
  CONSTRAINT fk_catrec_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Historie: eine Zeile je erster Sichtung und je Aenderung (content_hash).
CREATE TABLE IF NOT EXISTS catalog_record_revisions (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  record_id     BIGINT UNSIGNED NOT NULL,
  catalog_id    INT UNSIGNED NOT NULL,
  revision_no   INT UNSIGNED NOT NULL,
  title         VARCHAR(300) NOT NULL,
  summary       TEXT NULL,
  content_hash  CHAR(64) NOT NULL,
  snapshot      TEXT NULL,
  retrieved_at  DATETIME NOT NULL,
  UNIQUE KEY uq_catrev (record_id, revision_no),
  KEY ix_catrev_time (catalog_id, retrieved_at),
  CONSTRAINT fk_catrev_record FOREIGN KEY (record_id) REFERENCES catalog_records(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS catalog_runs (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  catalog_id  INT UNSIGNED NOT NULL,
  source_id   VARCHAR(40) NOT NULL DEFAULT '',
  runtime     VARCHAR(80) NOT NULL DEFAULT '',
  n_new       INT UNSIGNED NOT NULL DEFAULT 0,
  n_changed   INT UNSIGNED NOT NULL DEFAULT 0,
  n_same      INT UNSIGNED NOT NULL DEFAULT 0,
  n_dropped   INT UNSIGNED NOT NULL DEFAULT 0,
  code        VARCHAR(40) NOT NULL DEFAULT 'ok',
  drift       TINYINT(1) NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL,
  KEY ix_catrun (catalog_id, created_at),
  CONSTRAINT fk_catrun_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
