-- Bilder, die per MCP hochgeladen wurden: öffentlich freigegebene Eingaben, warten auf menschliche Übernahme (ADR-CONNECT-016). Additiv.
CREATE TABLE IF NOT EXISTS mcp_media (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner       VARCHAR(64) NOT NULL,
  sha256      CHAR(64) NOT NULL,
  ext         ENUM('jpg','png','webp') NOT NULL,
  mime        VARCHAR(30) NOT NULL,
  width       SMALLINT UNSIGNED NOT NULL,
  height      SMALLINT UNSIGNED NOT NULL,
  data        MEDIUMBLOB NOT NULL,
  alt         VARCHAR(200) NOT NULL,
  caption     VARCHAR(300) NOT NULL DEFAULT '',
  creator     VARCHAR(120) NOT NULL,
  license     VARCHAR(120) NOT NULL,
  source      VARCHAR(300) NOT NULL DEFAULT '',
  article_slug VARCHAR(120) NULL,
  role        ENUM('library','cover','inline') NOT NULL DEFAULT 'library',
  created_at  DATETIME NOT NULL,
  expires_at  DATETIME NOT NULL,
  UNIQUE KEY uq_mcpmedia_owner_sha (owner, sha256),
  KEY ix_mcpmedia_slug (article_slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
