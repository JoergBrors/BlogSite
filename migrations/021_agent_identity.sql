-- ADR-IAM-011..014: eigenständige Agent-Benutzer (Passwort + E-Mail-Code), additiv. Die Tabelle runtime_users (Entra-Zuordnungen) bleibt unverändert;
-- Bestehende Zuordnungen werden nicht automatisch zu Konten (Administratoren übernehmen oder laden neu ein).
CREATE TABLE IF NOT EXISTS agent_users (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email            VARCHAR(190) NOT NULL,
  display_name     VARCHAR(80) NOT NULL,
  lang             CHAR(2) NOT NULL DEFAULT 'de',
  password_hash    VARCHAR(255) NULL,
  status           ENUM('invited','active','locked') NOT NULL DEFAULT 'invited',
  session_version  INT UNSIGNED NOT NULL DEFAULT 1,
  failed_count     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until     DATETIME NULL,
  last_login_at    DATETIME NULL,
  password_changed_at DATETIME NULL,
  created_by       VARCHAR(64) NULL,
  created_at       DATETIME NOT NULL,
  UNIQUE KEY uq_agent_user_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agent_user_runtimes (
  user_id       INT UNSIGNED NOT NULL,
  connection_id INT UNSIGNED NOT NULL,
  role          ENUM('runtime_admin','workload_admin','operator','provider_admin','mcp_admin','security_admin','auditor','viewer') NOT NULL,
  created_at    DATETIME NOT NULL,
  PRIMARY KEY (user_id, connection_id),
  CONSTRAINT fk_aur_user FOREIGN KEY (user_id) REFERENCES agent_users (id) ON DELETE CASCADE,
  CONSTRAINT fk_aur_conn FOREIGN KEY (connection_id) REFERENCES connect_connections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Einmal-Token für Einladung und Passwort-Zurücksetzen (nur der Hash wird gespeichert).
CREATE TABLE IF NOT EXISTS agent_tokens (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NOT NULL,
  purpose     ENUM('invite','reset') NOT NULL,
  token_hash  CHAR(64) NOT NULL,
  expires_at  DATETIME NOT NULL,
  used_at     DATETIME NULL,
  UNIQUE KEY uq_agent_token (token_hash),
  CONSTRAINT fk_agt_user FOREIGN KEY (user_id) REFERENCES agent_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Anmeldevorgang einer Runtime: Passwortstufe, E-Mail-Code, Autorisierungscode (alles nur als Hash), PKCE-Challenge, Bindung an Runtime.
CREATE TABLE IF NOT EXISTS agent_auth_requests (
  id              CHAR(32) NOT NULL PRIMARY KEY,
  connection_id   INT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NULL,
  redirect_uri    VARCHAR(120) NOT NULL,
  state_value     VARCHAR(128) NOT NULL,
  challenge       CHAR(43) NOT NULL,
  stage           ENUM('started','code_sent','issued','used') NOT NULL DEFAULT 'started',
  code_hash       CHAR(64) NULL,
  code_sent_at    DATETIME NULL,
  code_expires_at DATETIME NULL,
  code_attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  auth_code_hash  CHAR(64) NULL,
  auth_expires_at DATETIME NULL,
  expires_at      DATETIME NOT NULL,
  created_at      DATETIME NOT NULL,
  KEY ix_aar_auth (auth_code_hash),
  CONSTRAINT fk_aar_conn FOREIGN KEY (connection_id) REFERENCES connect_connections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
