-- Archiv: archivierte Artikel und Entwürfe werden als gzip-Paket abgelegt (ADR-UX-010). Additiv.
CREATE TABLE IF NOT EXISTS archive_items (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind         ENUM('article','draft') NOT NULL,
  ref          VARCHAR(26) NOT NULL,
  title        VARCHAR(300) NOT NULL DEFAULT '',
  archived_by  VARCHAR(64) NOT NULL DEFAULT '',
  archived_at  DATETIME NOT NULL,
  raw_bytes    INT UNSIGNED NOT NULL,
  gz_bytes     INT UNSIGNED NOT NULL,
  sha256       CHAR(64) NOT NULL,
  payload      MEDIUMBLOB NOT NULL,
  UNIQUE KEY uq_archive_ref (kind, ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
