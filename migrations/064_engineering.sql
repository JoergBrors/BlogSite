-- ADR-CATALOG-030: Autonomous Catalog Engineering. Nur Vorschlaege/Entwuerfe/Berichte; aktive Konfigurationen bleiben unberuehrt. Additiv.
CREATE TABLE IF NOT EXISTS eng_runs (
  id          CHAR(26) NOT NULL PRIMARY KEY,
  owner       VARCHAR(64) NOT NULL,
  idem_key    CHAR(64) NOT NULL,
  goal        VARCHAR(1000) NOT NULL,
  state       VARCHAR(12) NOT NULL DEFAULT 'queued',
  iteration   INT UNSIGNED NOT NULL DEFAULT 0,
  budget      TEXT NOT NULL,
  used        TEXT NOT NULL,
  finding     VARCHAR(500) NULL,
  created_at  DATETIME NOT NULL,
  updated_at  DATETIME NOT NULL,
  UNIQUE KEY uq_engrun_idem (owner, idem_key),
  KEY ix_engrun_state (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eng_steps (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  run_id      CHAR(26) NOT NULL,
  step        VARCHAR(12) NOT NULL,
  iteration   INT UNSIGNED NOT NULL DEFAULT 0,
  state       VARCHAR(10) NOT NULL,
  input_hash  CHAR(64) NOT NULL,
  error_code  VARCHAR(40) NULL,
  ms          INT UNSIGNED NOT NULL DEFAULT 0,
  requests    INT UNSIGNED NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL,
  KEY ix_engstep_run (run_id, iteration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eng_drafts (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  run_id      CHAR(26) NOT NULL,
  version     INT UNSIGNED NOT NULL,
  target_kind VARCHAR(10) NOT NULL,
  target_key  VARCHAR(60) NOT NULL,
  config      MEDIUMTEXT NOT NULL,
  config_hash CHAR(64) NOT NULL,
  parent_hash CHAR(64) NULL,
  status      VARCHAR(10) NOT NULL DEFAULT 'draft',
  created_at  DATETIME NOT NULL,
  UNIQUE KEY uq_engdraft (run_id, version),
  KEY ix_engdraft_hash (config_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eng_reports (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  draft_id    BIGINT UNSIGNED NOT NULL,
  config_hash CHAR(64) NOT NULL,
  kind        VARCHAR(10) NOT NULL,
  verdict     VARCHAR(8) NOT NULL,
  metrics     MEDIUMTEXT NOT NULL,
  findings    MEDIUMTEXT NOT NULL,
  report_hash CHAR(64) NOT NULL,
  created_at  DATETIME NOT NULL,
  KEY ix_engrep_draft (draft_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eng_approvals (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  draft_id    BIGINT UNSIGNED NOT NULL,
  config_hash CHAR(64) NOT NULL,
  decision    VARCHAR(10) NOT NULL,
  decided_by  VARCHAR(64) NOT NULL,
  note        VARCHAR(300) NULL,
  decided_at  DATETIME NOT NULL,
  KEY ix_engappr_draft (draft_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
