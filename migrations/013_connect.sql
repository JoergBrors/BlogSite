-- BlogSite Connect (ADR-CONNECT-001..008): zertifikatsbasierte technische Verbindungen.
-- Es werden nur ÖFFENTLICHE Zertifikate gespeichert; private Schlüssel existieren nie auf dem Server.
CREATE TABLE IF NOT EXISTS connect_connections (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(80)  NOT NULL,
  type          VARCHAR(30)  NOT NULL,
  status        ENUM('pairing','pending','active','disabled','revoked') NOT NULL DEFAULT 'pairing',
  scopes        VARCHAR(300) NOT NULL DEFAULT '',
  version       VARCHAR(40)  NULL,
  last_seen_at  DATETIME     NULL,
  last_error    VARCHAR(200) NULL,
  created_by    VARCHAR(64)  NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at    DATETIME     NULL,
  legacy_pool_agent_id INT UNSIGNED NULL,
  KEY ix_connect_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS connect_pairing (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  connection_id INT UNSIGNED NOT NULL,
  code_hash     CHAR(64)     NOT NULL,
  expires_at    DATETIME     NOT NULL,
  used_at       DATETIME     NULL,
  UNIQUE KEY uq_pairing_hash (code_hash),
  CONSTRAINT fk_pairing_conn FOREIGN KEY (connection_id) REFERENCES connect_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS connect_certs (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  connection_id INT UNSIGNED NOT NULL,
  fingerprint   CHAR(64)     NOT NULL,
  cert_pem      TEXT         NOT NULL,
  not_after     DATETIME     NOT NULL,
  status        ENUM('current','next','retired') NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_certs_fp (fingerprint),
  KEY ix_certs_conn (connection_id, status),
  CONSTRAINT fk_certs_conn FOREIGN KEY (connection_id) REFERENCES connect_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS connect_nonces (
  connection_id INT UNSIGNED NOT NULL,
  nonce         VARCHAR(64)  NOT NULL,
  expires_at    DATETIME     NOT NULL,
  PRIMARY KEY (connection_id, nonce),
  KEY ix_nonces_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
