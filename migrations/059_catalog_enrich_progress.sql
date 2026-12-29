-- Live-Status der Anreicherung (ADR-CATALOG-028): der Agent meldet während eines Laufs nur Zähler und die Regelkennung, keine Inhalte.
-- Eine Zeile je Catalog; wird am Laufende gelöscht, verfällt sonst nach kurzer Zeit (Agent abgestürzt).
CREATE TABLE IF NOT EXISTS catalog_enrich_progress (
  catalog_id  INT UNSIGNED NOT NULL PRIMARY KEY,
  runtime     VARCHAR(80) NOT NULL DEFAULT '',
  rule_id     VARCHAR(60) NOT NULL DEFAULT '',
  rule_type   VARCHAR(40) NOT NULL DEFAULT '',
  rule_index  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  rule_count  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  done        INT UNSIGNED NOT NULL DEFAULT 0,
  total       INT UNSIGNED NOT NULL DEFAULT 0,
  n_ok        INT UNSIGNED NOT NULL DEFAULT 0,
  n_failed    INT UNSIGNED NOT NULL DEFAULT 0,
  requests    INT UNSIGNED NOT NULL DEFAULT 0,
  cache_hits  INT UNSIGNED NOT NULL DEFAULT 0,
  started_at  DATETIME NOT NULL,
  updated_at  DATETIME NOT NULL,
  KEY ix_cep_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
