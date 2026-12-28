-- Kurz-URLs (ADR-PUBLIC-005): Code -> Ziel. Keine IP, kein Referer, kein User-Agent; nur ein Trefferzähler.
CREATE TABLE IF NOT EXISTS short_link_keys (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  label VARCHAR(80) NOT NULL,
  key_hash CHAR(64) NOT NULL,
  max_per_day INT UNSIGNED NOT NULL DEFAULT 200,
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  revoked_at DATETIME NULL,
  UNIQUE KEY uq_slk_hash (key_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS short_links (
  code VARCHAR(16) NOT NULL PRIMARY KEY,
  target VARCHAR(2000) NOT NULL,
  target_sha CHAR(64) NOT NULL,
  key_id INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NULL,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_sl_target (key_id, target_sha),
  KEY ix_sl_created (key_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
