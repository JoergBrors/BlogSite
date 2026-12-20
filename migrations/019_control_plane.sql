-- Control Plane (ADR-PLATFORM-001..010): zentral gewuenschte Konfiguration (Desired State). Nur additiv.
-- Keine Secrets: Providerprofile enthalten nur den NAMEN einer lokalen Secret-Referenz.
CREATE TABLE IF NOT EXISTS workloads (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  workload_key    VARCHAR(27) NOT NULL,
  kind            VARCHAR(20) NOT NULL,
  name            VARCHAR(80) NOT NULL,
  enabled         TINYINT(1) NOT NULL DEFAULT 1,
  current_version INT UNSIGNED NOT NULL DEFAULT 1,
  created_by      VARCHAR(64) NULL,
  created_at      DATETIME NOT NULL,
  UNIQUE KEY uq_workload_key (workload_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS workload_versions (
  workload_id INT UNSIGNED NOT NULL,
  version_no  INT UNSIGNED NOT NULL,
  definition  TEXT NOT NULL,
  checksum    CHAR(64) NOT NULL,
  created_by  VARCHAR(64) NULL,
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (workload_id, version_no),
  CONSTRAINT fk_wv_workload FOREIGN KEY (workload_id) REFERENCES workloads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS workload_assignments (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  workload_id   INT UNSIGNED NOT NULL,
  connection_id INT UNSIGNED NOT NULL,
  epoch         INT UNSIGNED NOT NULL,
  state         ENUM('pending','active','handover','released') NOT NULL,
  created_at    DATETIME NOT NULL,
  changed_at    DATETIME NOT NULL,
  KEY ix_wa_conn (connection_id, state),
  KEY ix_wa_workload (workload_id, state),
  CONSTRAINT fk_wa_workload FOREIGN KEY (workload_id) REFERENCES workloads(id) ON DELETE CASCADE,
  CONSTRAINT fk_wa_conn FOREIGN KEY (connection_id) REFERENCES connect_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS provider_profiles (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(40) NOT NULL,
  provider   VARCHAR(30) NOT NULL,
  model      VARCHAR(80) NULL,
  endpoints  TEXT NOT NULL,
  secret_ref VARCHAR(40) NULL,
  max_cost_eur DECIMAL(8,2) NULL,
  enabled    TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_provider_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS runtime_desired (
  connection_id INT UNSIGNED NOT NULL PRIMARY KEY,
  version       INT UNSIGNED NOT NULL,
  checksum      CHAR(64) NOT NULL,
  updated_at    DATETIME NOT NULL,
  CONSTRAINT fk_rd_conn FOREIGN KEY (connection_id) REFERENCES connect_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS runtime_users (
  connection_id INT UNSIGNED NOT NULL,
  oid           VARCHAR(64) NOT NULL,
  role          VARCHAR(20) NOT NULL,
  created_by    VARCHAR(64) NULL,
  created_at    DATETIME NOT NULL,
  PRIMARY KEY (connection_id, oid),
  CONSTRAINT fk_ru_conn FOREIGN KEY (connection_id) REFERENCES connect_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS applied_version INT UNSIGNED NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS applied_checksum CHAR(64) NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS config_state VARCHAR(24) NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS config_error VARCHAR(40) NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS capabilities TEXT NULL;
