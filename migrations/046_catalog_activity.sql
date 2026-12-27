-- Laufstatus (ADR-CATALOG-018): der Agent meldet Start und Ende eines Quellenabrufs; nur additiv, kein Inhalt, nur Zeitpunkt.
CREATE TABLE IF NOT EXISTS catalog_activity (
  catalog_id INT UNSIGNED NOT NULL,
  source_id VARCHAR(60) NOT NULL,
  runtime VARCHAR(80) NOT NULL DEFAULT '',
  started_at DATETIME NOT NULL,
  PRIMARY KEY (catalog_id, source_id),
  KEY ix_ca_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
