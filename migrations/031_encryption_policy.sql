-- ADR-CONNECT-015: globale Verschluesselungsrichtlinie (Schalter + je Methode) und optionale Klartext-Entwuerfe. Additiv.
CREATE TABLE IF NOT EXISTS app_settings (
  k          VARCHAR(64) NOT NULL PRIMARY KEY,
  v          VARCHAR(255) NOT NULL,
  updated_by VARCHAR(64) NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;
ALTER TABLE drafts ADD COLUMN IF NOT EXISTS is_plain TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE drafts ADD COLUMN IF NOT EXISTS body_plain MEDIUMTEXT NULL;
