-- ADR-CONNECT-019: Engineering-Freigabe je OAuth-Client und MCP-Einrichtungsstand. Additiv und idempotent; keine Rechteerweiterung bestehender Clients/Tokens.
ALTER TABLE mcp_clients ADD COLUMN IF NOT EXISTS engineering_approved TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE mcp_clients ADD COLUMN IF NOT EXISTS engineering_approved_by VARCHAR(64) NULL;
ALTER TABLE mcp_clients ADD COLUMN IF NOT EXISTS engineering_approved_at DATETIME NULL;

CREATE TABLE IF NOT EXISTS mcp_settings (
  k          VARCHAR(40) NOT NULL PRIMARY KEY,
  v          VARCHAR(400) NOT NULL,
  updated_by VARCHAR(64) NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
