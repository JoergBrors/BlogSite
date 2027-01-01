-- Administrative Entscheidung über nichtkritische Qualitätswarnungen (Schweregrad warning): mit Begründung, gebunden an den Konfigurationshash.
-- Kritische Befunde (fail, Sicherheit, Runtime) lassen sich nie freigeben. Additiv, idempotent.
CREATE TABLE IF NOT EXISTS eng_waivers (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  draft_id    BIGINT UNSIGNED NOT NULL,
  config_hash CHAR(64) NOT NULL,
  finding_id  VARCHAR(120) NOT NULL,
  reason      VARCHAR(400) NOT NULL,
  decided_by  VARCHAR(64) NOT NULL,
  created_at  DATETIME NOT NULL,
  UNIQUE KEY uq_engwaiver (draft_id, config_hash, finding_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
