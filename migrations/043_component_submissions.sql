-- Einreichungen von Komponenten-Vorlagen (ADR-RESEARCH-004): geprueftes JSON, Freigabe durch einen Administrator.
CREATE TABLE IF NOT EXISTS component_submissions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  template_id VARCHAR(60) NOT NULL,
  name VARCHAR(80) NOT NULL,
  version VARCHAR(12) NOT NULL,
  payload MEDIUMTEXT NOT NULL,              -- bereinigte Vorlage (ohne _hilfe), nie Zugangsdaten
  payload_sha256 CHAR(64) NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',   -- pending | approved | rejected
  submitted_by VARCHAR(64) NOT NULL,
  submitted_at DATETIME NOT NULL,
  decided_by VARCHAR(64) NULL,
  decided_at DATETIME NULL,
  decision_note VARCHAR(500) NULL,
  result_key VARCHAR(27) NULL,              -- angelegte Komponente
  result_info VARCHAR(500) NULL,            -- z. B. importierte/uebersprungene Catalogs
  KEY ix_cs_status (status, submitted_at),
  KEY ix_cs_hash (payload_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
