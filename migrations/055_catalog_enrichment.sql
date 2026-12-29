-- Anreicherung (ADR-CATALOG-024): additive Tabellen, nur für ÖFFENTLICHE Catalogs gefüllt (private Ergebnisse verlassen den Agenten nie).
-- Bestehende Tabellen bleiben unverändert; V1-Catalogs legen hier nichts ab.
CREATE TABLE IF NOT EXISTS catalog_enrichment_results (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  catalog_id   INT UNSIGNED NOT NULL,
  record_id    BIGINT UNSIGNED NOT NULL,
  rule_id      VARCHAR(40) NOT NULL,
  rule_type    VARCHAR(20) NOT NULL,
  status       VARCHAR(20) NOT NULL,
  code         VARCHAR(40) NOT NULL DEFAULT 'ok',
  url_hash     CHAR(64) NULL,
  config_hash  CHAR(16) NULL,
  content_hash CHAR(64) NOT NULL,
  data         MEDIUMTEXT NULL,
  provenance   MEDIUMTEXT NULL,
  fetched_at   DATETIME NOT NULL,
  UNIQUE KEY uq_enr_rec_rule (record_id, rule_id),
  KEY ix_enr_url (url_hash, config_hash, fetched_at),
  CONSTRAINT fk_enr_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE,
  CONSTRAINT fk_enr_record FOREIGN KEY (record_id) REFERENCES catalog_records(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS catalog_item_identifiers (
  record_id BIGINT UNSIGNED NOT NULL,
  id_type   VARCHAR(20) NOT NULL,
  id_value  VARCHAR(60) NOT NULL,
  rule_id   VARCHAR(40) NOT NULL,
  PRIMARY KEY (record_id, id_type, id_value),
  KEY ix_cii_value (id_type, id_value),
  CONSTRAINT fk_cii_record FOREIGN KEY (record_id) REFERENCES catalog_records(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS catalog_item_references (
  record_id BIGINT UNSIGNED NOT NULL,
  url_hash  CHAR(64) NOT NULL,
  url       VARCHAR(500) NOT NULL,
  rule_id   VARCHAR(40) NOT NULL,
  PRIMARY KEY (record_id, url_hash),
  CONSTRAINT fk_cir_record FOREIGN KEY (record_id) REFERENCES catalog_records(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Messwerte je Regel und Lauf (Monitoring, nur gemessene Zähler; Legacy-Lookup und Universal getrennt über `kind`).
CREATE TABLE IF NOT EXISTS catalog_enrichment_runs (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  catalog_id INT UNSIGNED NOT NULL,
  rule_id    VARCHAR(40) NOT NULL,
  kind       VARCHAR(10) NOT NULL DEFAULT 'universal',
  requests   INT UNSIGNED NOT NULL DEFAULT 0,
  cache_hits INT UNSIGNED NOT NULL DEFAULT 0,
  n_ok       INT UNSIGNED NOT NULL DEFAULT 0,
  n_failed   INT UNSIGNED NOT NULL DEFAULT 0,
  n_skipped  INT UNSIGNED NOT NULL DEFAULT 0,
  bytes      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ms         INT UNSIGNED NOT NULL DEFAULT 0,
  codes      VARCHAR(600) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_enrrun (catalog_id, created_at),
  CONSTRAINT fk_enrrun_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
