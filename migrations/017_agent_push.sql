-- Autonome Agenten (ADR-CONNECT-009, ADR-AGENT-003..007). Nur additiv: bestehende Agenten, Jobs, Ergebnisse und Prüfaufgaben bleiben unverändert.
-- Gepushte Agenten erscheinen als Spiegel im Register (nicht führend); Läufe, Ergebnisse und Prüfaufgaben nutzen die vorhandenen Tabellen.
ALTER TABLE agents ADD COLUMN IF NOT EXISTS connection_id INT UNSIGNED NULL;
ALTER TABLE agents ADD COLUMN IF NOT EXISTS local_key VARCHAR(30) NULL;
ALTER TABLE agents ADD UNIQUE INDEX IF NOT EXISTS uq_agent_conn_local (connection_id, local_key);

CREATE TABLE IF NOT EXISTS connect_runtime (
  connection_id     INT UNSIGNED NOT NULL PRIMARY KEY,
  reported_at       DATETIME NOT NULL,
  agent_version     VARCHAR(40) NULL,
  scheduler_state   VARCHAR(20) NOT NULL,
  outbox_pending    INT UNSIGNED NOT NULL DEFAULT 0,
  outbox_failed     INT UNSIGNED NOT NULL DEFAULT 0,
  grant_valid_until DATETIME NULL,
  CONSTRAINT fk_rt_conn FOREIGN KEY (connection_id) REFERENCES connect_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS connect_agent_status (
  agent_id           INT UNSIGNED NOT NULL PRIMARY KEY,
  connection_id      INT UNSIGNED NOT NULL,
  reported_at        DATETIME NOT NULL,
  paused             TINYINT(1) NOT NULL DEFAULT 0,
  schedule_kind      VARCHAR(12) NOT NULL,
  provider           VARCHAR(30) NULL,
  next_run_at        DATETIME NULL,
  last_started_at    DATETIME NULL,
  last_success_at    DATETIME NULL,
  last_error_code    VARCHAR(40) NULL,
  running_count      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  pending_transfers  INT UNSIGNED NOT NULL DEFAULT 0,
  KEY ix_cas_conn (connection_id),
  CONSTRAINT fk_cas_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS connect_commands (
  id            CHAR(26) NOT NULL PRIMARY KEY,
  connection_id INT UNSIGNED NOT NULL,
  agent_key     VARCHAR(30) NULL,                 -- NULL = verbindungsweit
  kind          VARCHAR(24) NOT NULL,
  params        VARCHAR(1024) NOT NULL DEFAULT '{}',
  status        ENUM('pending','delivered','acknowledged','expired') NOT NULL DEFAULT 'pending',
  expires_at    DATETIME NOT NULL,
  created_by    VARCHAR(64) NOT NULL,
  created_at    DATETIME NOT NULL,
  delivered_at  DATETIME NULL,
  acked_at      DATETIME NULL,
  result_code   VARCHAR(40) NULL,
  result_data   VARCHAR(2048) NULL,
  KEY ix_cmd_conn (connection_id, status, expires_at),
  CONSTRAINT fk_cmd_conn FOREIGN KEY (connection_id) REFERENCES connect_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Bestehende Verbindungen mit Job-Abruf erhalten die neue Funktion „Synchronisieren“ (kein neuer Scope für fremde Typen).
UPDATE connect_connections SET scopes = CONCAT(scopes, ',agent.sync') WHERE FIND_IN_SET('agent.claim', scopes) AND NOT FIND_IN_SET('agent.sync', scopes);
