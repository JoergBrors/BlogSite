-- P4: Agenten-Registry und Jobverwaltung (ADR-INFRA-005). Zeiten in UTC. Keine Prompts, Antworten oder Zugangsdaten im Klartext:
-- Definitionen enthalten nur neutrale Verweise (instructions_ref); Ergebnisse liegen ausschließlich als age-Ciphertext vor.
CREATE TABLE IF NOT EXISTS agents (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  agent_key       VARCHAR(40) NOT NULL,
  enabled         TINYINT(1) NOT NULL DEFAULT 1,
  current_version INT UNSIGNED NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL,
  UNIQUE KEY uq_agent_key (agent_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS agent_versions (
  agent_id   INT UNSIGNED NOT NULL,
  version_no INT UNSIGNED NOT NULL,
  definition TEXT NOT NULL,                  -- validiertes JSON (AgentDefinition), max. 8 KB
  created_by VARCHAR(64) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (agent_id, version_no),
  CONSTRAINT fk_av_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS agent_jobs (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  agent_id         INT UNSIGNED NOT NULL,
  config_version   INT UNSIGNED NOT NULL,
  idempotency_key  CHAR(64) NOT NULL,        -- SHA-256 über Agent, Konfigurationsversion und Zeitfenster (bzw. Zufall bei manuell)
  trigger_kind     ENUM('schedule','manual') NOT NULL,
  window_utc       DATETIME NULL,
  state            ENUM('queued','leased','running','retry_wait','succeeded','failed','cancelled') NOT NULL DEFAULT 'queued',
  attempts         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts     TINYINT UNSIGNED NOT NULL DEFAULT 3,
  available_at     DATETIME NOT NULL,
  fence            BIGINT UNSIGNED NOT NULL DEFAULT 0,   -- Fencing-Token, steigt bei jedem Claim
  lease_until      DATETIME NULL,
  worker_oid       VARCHAR(64) NULL,
  started_at       DATETIME NULL,
  finished_at      DATETIME NULL,
  error_code       VARCHAR(40) NULL,                      -- neutraler Code, kein Freitext
  provider_run_id  VARCHAR(80) NULL,
  cost_cents       INT UNSIGNED NULL,                     -- NULL = unbekannt (nicht null Kosten)
  created_at       DATETIME NOT NULL,
  UNIQUE KEY uq_job_idem (idempotency_key),
  KEY ix_jobs_claim (state, available_at),
  KEY ix_jobs_agent (agent_id, created_at),
  CONSTRAINT fk_job_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS agent_results (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_id        BIGINT UNSIGNED NOT NULL,
  agent_id      INT UNSIGNED NOT NULL,
  ciphertext    MEDIUMBLOB NOT NULL,         -- age-verschlüsselt außerhalb von STRATO; PHP entschlüsselt nie
  cipher_sha256 CHAR(64) NOT NULL,
  created_at    DATETIME NOT NULL,
  UNIQUE KEY uq_result_job (job_id),
  KEY ix_result_agent (agent_id, created_at),
  CONSTRAINT fk_res_job FOREIGN KEY (job_id) REFERENCES agent_jobs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
