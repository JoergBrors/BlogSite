-- Kostenmatrix der KI-Anbieter (ADR-AI-007): öffentliche Listenpreise als Daten, zentral eingespielt und an die Agents verteilt.
-- Versionen bleiben erhalten (Rollback = frühere Version aktivieren); „seen“ zeigt, welche Runtime welche Version gemeldet hat.
CREATE TABLE IF NOT EXISTS cost_matrix_versions (
  version_no   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  checksum     CHAR(64) NOT NULL,
  retrieved_at DATE NOT NULL,
  size_bytes   INT UNSIGNED NOT NULL,
  models       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  doc          MEDIUMTEXT NOT NULL,
  created_by   VARCHAR(64) NOT NULL DEFAULT '',
  created_at   DATETIME NOT NULL,
  KEY ix_cmv_checksum (checksum)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cost_matrix_state (
  id             TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  active_version INT UNSIGNED NULL,
  changed_by     VARCHAR(64) NOT NULL DEFAULT '',
  changed_at     DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cost_matrix_seen (
  connection_id INT UNSIGNED NOT NULL PRIMARY KEY,
  checksum      CHAR(64) NOT NULL DEFAULT '',
  seen_at       DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
