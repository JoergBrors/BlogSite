-- ADR-IAM-015: redaktionelle Zuweisung je Entwurf/Artikel (Besitzer vergibt Bearbeiten/Pruefen), fruehere Bearbeiter fuer das Vier-Augen-Prinzip. Additiv.
ALTER TABLE drafts ADD COLUMN IF NOT EXISTS editor_oids VARCHAR(1000) NOT NULL DEFAULT '';
ALTER TABLE articles ADD COLUMN IF NOT EXISTS owner_oid VARCHAR(64) NULL;
CREATE TABLE IF NOT EXISTS editorial_assignments (
  kind       ENUM('draft','article') NOT NULL,
  ref        VARCHAR(26) NOT NULL,
  user_oid   VARCHAR(64) NOT NULL,
  role       ENUM('edit','review') NOT NULL,
  granted_by VARCHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (kind, ref, user_oid, role),
  KEY ix_ea_user (user_oid, kind)
) ENGINE=InnoDB;
