-- ADR-CONNECT-010/011: öffentlicher MCP-Endpunkt, Tokens (nur Hashes), OAuth-Clients/-Codes, Werkzeugfreigaben. Additiv.
CREATE TABLE IF NOT EXISTS mcp_clients (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  client_id     VARCHAR(64) NOT NULL,
  name          VARCHAR(80) NOT NULL,
  redirect_uris TEXT NOT NULL,
  source        ENUM('admin','dcr') NOT NULL DEFAULT 'admin',
  enabled       TINYINT(1) NOT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL,
  UNIQUE KEY uq_mcp_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mcp_tokens (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  token_hash   CHAR(64) NOT NULL,
  kind         ENUM('personal','access','refresh') NOT NULL,
  owner_oid    VARCHAR(64) NOT NULL,
  client_id    VARCHAR(64) NULL,
  scopes       VARCHAR(200) NOT NULL,
  label        VARCHAR(60) NULL,
  family       CHAR(26) NULL,
  expires_at   DATETIME NOT NULL,
  revoked_at   DATETIME NULL,
  used_at      DATETIME NULL,
  last_used_at DATETIME NULL,
  created_at   DATETIME NOT NULL,
  UNIQUE KEY uq_mcp_tok (token_hash),
  KEY ix_mcp_owner (owner_oid, kind),
  KEY ix_mcp_family (family)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mcp_oauth_codes (
  code_hash      CHAR(64) NOT NULL PRIMARY KEY,
  client_id      VARCHAR(64) NOT NULL,
  owner_oid      VARCHAR(64) NOT NULL,
  redirect_uri   VARCHAR(300) NOT NULL,
  code_challenge VARCHAR(64) NOT NULL,
  scopes         VARCHAR(200) NOT NULL,
  expires_at     DATETIME NOT NULL,
  used_at        DATETIME NULL,
  created_at     DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mcp_tool_grants (
  tool    VARCHAR(40) NOT NULL PRIMARY KEY,
  enabled TINYINT(1) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE processing_groups ADD COLUMN IF NOT EXISTS mcp_enabled TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE processing_groups ADD COLUMN IF NOT EXISTS mcp_component VARCHAR(30) NULL;
