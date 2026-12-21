-- ADR-CONNECT-012: Aufträge (MCP und intern) mit Zustandsmaschine und Idempotenz. Nutzdaten sind ausdrücklich öffentliche Eingaben; additiv.
CREATE TABLE IF NOT EXISTS mcp_jobs (
  id              CHAR(26) NOT NULL PRIMARY KEY,
  idempotency_key VARCHAR(80) NULL,
  group_id        INT UNSIGNED NOT NULL,
  operation       VARCHAR(40) NOT NULL,
  component       VARCHAR(30) NULL,
  payload         TEXT NOT NULL,
  state           ENUM('registered','enqueued','claimed','running','result_received','done','failed','poison') NOT NULL DEFAULT 'registered',
  send_attempts   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  next_send_at    DATETIME NULL,
  claimed_by      INT UNSIGNED NULL,
  code            VARCHAR(40) NULL,
  created_by      VARCHAR(64) NOT NULL,
  expires_at      DATETIME NOT NULL,
  created_at      DATETIME NOT NULL,
  enqueued_at     DATETIME NULL,
  claimed_at      DATETIME NULL,
  finished_at     DATETIME NULL,
  UNIQUE KEY uq_job_idem (idempotency_key),
  KEY ix_job_state (state, next_send_at),
  CONSTRAINT fk_job_group FOREIGN KEY (group_id) REFERENCES processing_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
