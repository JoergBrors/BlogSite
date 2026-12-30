-- ADR-CONNECT-019: dauerhafte Verknuepfung Auftrag -> veroeffentlichter Artikel (ueberlebt die Bereinigung der Auftraege) und Nutzdaten-Pruefsumme fuer Idempotenz.
ALTER TABLE mcp_jobs ADD COLUMN IF NOT EXISTS payload_hash CHAR(64) NULL AFTER payload;

CREATE TABLE IF NOT EXISTS mcp_job_publications (
  job_id        CHAR(26) NOT NULL PRIMARY KEY,
  owner         VARCHAR(64) NOT NULL,
  article_id    INT UNSIGNED NULL,
  kind          VARCHAR(20) NOT NULL,
  lang          CHAR(2) NOT NULL,
  slug          VARCHAR(120) NOT NULL,
  version_no    INT UNSIGNED NULL,
  published_at  DATETIME NOT NULL,
  superseded_at DATETIME NULL,
  created_at    DATETIME NOT NULL,
  KEY ix_jobpub_article (article_id),
  KEY ix_jobpub_owner (owner)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
