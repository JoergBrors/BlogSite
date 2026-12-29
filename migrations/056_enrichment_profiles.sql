-- Globale Anreicherungsprofile (ADR-CATALOG-025): versionierte Regelbausteine ohne Zugangsdaten, zentral verwaltet.
-- Catalog-Regeln verweisen per profile={id,version} darauf und tragen ihre aufgelöste, anpassbare Regel selbst.
CREATE TABLE IF NOT EXISTS enrichment_profiles (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  profile_key  VARCHAR(40) NOT NULL,
  version_no   INT UNSIGNED NOT NULL,
  title        VARCHAR(80) NOT NULL,
  subtitle     VARCHAR(120) NOT NULL DEFAULT '',
  icon         VARCHAR(20) NOT NULL DEFAULT '',
  note         VARCHAR(200) NOT NULL DEFAULT '',
  rule_json    MEDIUMTEXT NOT NULL,
  content_hash CHAR(64) NOT NULL,
  created_by   VARCHAR(64) NOT NULL DEFAULT '',
  created_at   DATETIME NOT NULL,
  deleted_at   DATETIME NULL,
  UNIQUE KEY uq_profile_version (profile_key, version_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
