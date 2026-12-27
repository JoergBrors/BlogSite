-- Source Registry (ADR-CATALOG-013): eine Quelle wird einmal beschrieben und von mehreren Catalogs referenziert. Additiv.
CREATE TABLE IF NOT EXISTS source_definitions (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source_key   CHAR(64) NOT NULL,
  type         VARCHAR(10) NOT NULL,
  url          VARCHAR(500) NOT NULL,
  trust        VARCHAR(10) NOT NULL DEFAULT 'official',
  check_status VARCHAR(12) NOT NULL DEFAULT 'unverified',
  checked_at   DATETIME NULL,
  link_policy  TEXT NULL,
  created_at   DATETIME NOT NULL,
  updated_at   DATETIME NOT NULL,
  UNIQUE KEY ux_source_key (source_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS catalog_sources (
  catalog_id    INT UNSIGNED NOT NULL,
  source_id     VARCHAR(40) NOT NULL,
  source_def_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (catalog_id, source_id),
  KEY ix_catsrc_def (source_def_id),
  CONSTRAINT fk_catsrc_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE,
  CONSTRAINT fk_catsrc_def FOREIGN KEY (source_def_id) REFERENCES source_definitions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
