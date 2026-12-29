-- Cockpit zurücksetzen: Quittierung des aktuellen Stands (ADR-UX-002). Neue Fehler erscheinen wieder; es wird nichts gelöscht.
CREATE TABLE IF NOT EXISTS cockpit_acks (
  ack_key   VARCHAR(60) NOT NULL PRIMARY KEY,
  baseline  INT UNSIGNED NOT NULL,
  acked_by  VARCHAR(64) NOT NULL DEFAULT '',
  acked_at  DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
