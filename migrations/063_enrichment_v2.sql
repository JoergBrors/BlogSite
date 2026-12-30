-- ADR-CATALOG-029: Anreicherung Ende-zu-Ende. Nur additiv/idempotent.
-- Letztes erfolgreiches Ergebnis (status/data/provenance/content_hash/fetched_at, last_ok_at) getrennt vom letzten Versuch (attempt_*).
ALTER TABLE catalog_enrichment_results
  ADD COLUMN IF NOT EXISTS last_ok_at     DATETIME NULL,
  ADD COLUMN IF NOT EXISTS attempt_status VARCHAR(20) NULL,
  ADD COLUMN IF NOT EXISTS attempt_code   VARCHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS attempt_at     DATETIME NULL,
  ADD COLUMN IF NOT EXISTS attempts       INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS validity       VARCHAR(12) NOT NULL DEFAULT 'valid',
  ADD COLUMN IF NOT EXISTS result_schema  TINYINT UNSIGNED NOT NULL DEFAULT 1;

UPDATE catalog_enrichment_results SET last_ok_at = fetched_at WHERE status = 'ok' AND last_ok_at IS NULL;
UPDATE catalog_enrichment_results SET attempt_status = status, attempt_code = code, attempt_at = fetched_at WHERE attempt_status IS NULL;

-- Enrichment-Inhaltshash je Datensatz (kanonisch, ohne Abrufzeitpunkte): Grundlage der Aenderungserkennung fuer Research.
ALTER TABLE catalog_records
  ADD COLUMN IF NOT EXISTS enrichment_hash CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS enriched_at     DATETIME NULL;
CREATE INDEX IF NOT EXISTS ix_catrec_enriched ON catalog_records (catalog_id, enriched_at);

-- Kennungen und Referenzen koennen von mehreren Regeln belegt sein; Entfernen einer Regel loescht nur ihren Beleg.
ALTER TABLE catalog_item_identifiers DROP PRIMARY KEY, ADD PRIMARY KEY (record_id, id_type, id_value, rule_id);
ALTER TABLE catalog_item_references DROP PRIMARY KEY, ADD PRIMARY KEY (record_id, url_hash, rule_id);

-- Kurze Aenderungshistorie (nur wenn sich der fachliche Inhalt eines Ergebnisses aendert; Aufbewahrung begrenzt).
CREATE TABLE IF NOT EXISTS catalog_enrichment_history (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  catalog_id   INT UNSIGNED NOT NULL,
  record_id    BIGINT UNSIGNED NOT NULL,
  rule_id      VARCHAR(40) NOT NULL,
  content_hash CHAR(64) NOT NULL,
  prev_hash    CHAR(64) NULL,
  changed_at   DATETIME NOT NULL,
  KEY ix_enh_record (record_id, rule_id, changed_at),
  KEY ix_enh_time (changed_at),
  CONSTRAINT fk_enh_catalog FOREIGN KEY (catalog_id) REFERENCES catalogs(id) ON DELETE CASCADE,
  CONSTRAINT fk_enh_record FOREIGN KEY (record_id) REFERENCES catalog_records(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
