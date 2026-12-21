-- ADR-INFRA-008/009: Azure-Verbindungen, Runtime-Identitäten, Verarbeitungsgruppen und Queues. Rein additiv, keine Secrets.
CREATE TABLE IF NOT EXISTS azure_connections (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(40) NOT NULL,
  tenant_id        CHAR(36) NOT NULL,
  subscription_id  CHAR(36) NULL,
  resource_group   VARCHAR(90) NULL,
  storage_account  VARCHAR(24) NOT NULL,
  sender_client_id CHAR(36) NULL,
  enabled          TINYINT(1) NOT NULL DEFAULT 1,
  last_test_at     DATETIME NULL,
  last_test_json   VARCHAR(2048) NULL,
  created_at       DATETIME NOT NULL,
  UNIQUE KEY uq_azure_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS azure_identities (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  azure_id        INT UNSIGNED NOT NULL,
  connection_id   INT UNSIGNED NOT NULL,
  client_id       CHAR(36) NULL,
  cert_thumbprint CHAR(64) NULL,
  cert_not_after  DATETIME NULL,
  status          ENUM('planned','cert_reported','active','revoked') NOT NULL DEFAULT 'planned',
  last_auth_at    DATETIME NULL,
  last_poll_at    DATETIME NULL,
  created_at      DATETIME NOT NULL,
  UNIQUE KEY uq_azid (azure_id, connection_id),
  CONSTRAINT fk_azid_az FOREIGN KEY (azure_id) REFERENCES azure_connections(id) ON DELETE CASCADE,
  CONSTRAINT fk_azid_conn FOREIGN KEY (connection_id) REFERENCES connect_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS processing_groups (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(40) NOT NULL,
  description VARCHAR(200) NULL,
  azure_id    INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL,
  UNIQUE KEY uq_pg_name (name),
  CONSTRAINT fk_pg_az FOREIGN KEY (azure_id) REFERENCES azure_connections(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_runtimes (
  group_id      INT UNSIGNED NOT NULL,
  connection_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (group_id, connection_id),
  CONSTRAINT fk_gr_g FOREIGN KEY (group_id) REFERENCES processing_groups(id) ON DELETE CASCADE,
  CONSTRAINT fk_gr_c FOREIGN KEY (connection_id) REFERENCES connect_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS queues (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  group_id   INT UNSIGNED NOT NULL,
  queue_name VARCHAR(63) NOT NULL,
  purpose    ENUM('jobs','poison') NOT NULL DEFAULT 'jobs',
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_queue (group_id, purpose),
  CONSTRAINT fk_q_g FOREIGN KEY (group_id) REFERENCES processing_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
