-- ADR-PLATFORM-002/004: Definitionsvorschläge, die eine Runtime auf Anforderung sendet (nur freigegebene Felder, nie Geheimnisse).
-- Additiv. Ein Vorschlag wird erst durch eine Administratorin oder einen Administrator zur zentralen Komponente.
CREATE TABLE IF NOT EXISTS workload_proposals (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  connection_id INT UNSIGNED NOT NULL,
  local_key     VARCHAR(27) NOT NULL,
  config_version INT UNSIGNED NOT NULL,
  definition    TEXT NOT NULL,
  checksum      CHAR(64) NOT NULL,
  status        ENUM('pending','adopted','rejected') NOT NULL DEFAULT 'pending',
  received_at   DATETIME NOT NULL,
  UNIQUE KEY uq_proposal (connection_id, local_key),
  CONSTRAINT fk_proposal_conn FOREIGN KEY (connection_id) REFERENCES connect_connections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
