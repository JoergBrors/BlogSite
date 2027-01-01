-- Zentrales IAM (ADR-IAM-016): versionierte Konfiguration von Rollen-Mapping und Berechtigungsmatrix. Additiv und idempotent; ohne aktive Revision gelten die Standardwerte im Code.
CREATE TABLE IF NOT EXISTS iam_revision (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL,
  created_by VARCHAR(64) NOT NULL,
  note VARCHAR(200) NOT NULL DEFAULT '',
  config MEDIUMTEXT NOT NULL,
  config_hash CHAR(64) NOT NULL,
  restored_from BIGINT UNSIGNED NULL,
  active TINYINT(1) NOT NULL DEFAULT 0,
  KEY iam_revision_active (active, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
