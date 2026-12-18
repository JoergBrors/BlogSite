-- P2: Audit, Rate-Limits und serverseitige Entwurfs-/Versionsspeicher.
-- Private Entwürfe: ausschließlich age-Ciphertext und neutrale IDs (SEC-04). Kein Klartext, keine Titel.
CREATE TABLE IF NOT EXISTS audit_events (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at_utc     DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  type       VARCHAR(60) NOT NULL,           -- z. B. auth.login, auth.denied, workflow.publish
  outcome    ENUM('success','failure','denied') NOT NULL,
  actor_oid  VARCHAR(64) NULL,               -- pseudonyme Entra-Objekt-ID
  object_id  VARCHAR(64) NULL,               -- neutrale ID, nie Titel oder Inhalt
  ip_hash    CHAR(16) NULL,                  -- HMAC-gekürzt, keine Klar-IP
  detail     VARCHAR(200) NULL,              -- neutraler Fehlercode, keine Tokens/Inhalte
  KEY ix_audit_time (at_utc),
  KEY ix_audit_actor (actor_oid, at_utc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket_key CHAR(64) NOT NULL PRIMARY KEY,
  hits       INT UNSIGNED NOT NULL DEFAULT 0,
  expires_at INT UNSIGNED NOT NULL,
  KEY ix_rate_expires (expires_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS drafts (
  id            CHAR(26) NOT NULL PRIMARY KEY,   -- neutrale ULID-artige ID
  author_oid    VARCHAR(64) NOT NULL,
  status        ENUM('DRAFT','IN_REVIEW','APPROVED','PUBLISHED','ARCHIVED') NOT NULL DEFAULT 'DRAFT',
  ciphertext    MEDIUMBLOB NOT NULL,             -- age-verschlüsselt, PHP entschlüsselt nie
  cipher_sha256 CHAR(64) NOT NULL,
  version_no    INT UNSIGNED NOT NULL DEFAULT 1,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY ix_drafts_author (author_oid, status)
) ENGINE=InnoDB;

-- Öffentliche, freigegebene Fassungen (Klartext erst beim ausdrücklichen Publizieren, SEC-09)
CREATE TABLE IF NOT EXISTS article_versions (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  article_id    INT UNSIGNED NOT NULL,
  version_no    INT UNSIGNED NOT NULL,
  manifest_hash CHAR(64) NOT NULL,               -- Hash aus Text und Medien
  body_md       MEDIUMTEXT NOT NULL,
  approved_hash CHAR(64) NULL,
  approved_by   VARCHAR(64) NULL,
  published_by  VARCHAR(64) NULL,
  published_at  DATETIME NULL,
  is_current    TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_version (article_id, version_no),
  CONSTRAINT fk_av_article FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
