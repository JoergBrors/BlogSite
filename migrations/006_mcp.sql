-- P4: MCP-Server-Registry (ADR-INFRA-005: MCP-Server und Werkzeuge werden ausdrücklich freigegeben, minimale Berechtigungen).
-- Keine Zugangsdaten: Tokens/Schlüssel für MCP-Server bleiben in der externen Runtime.
CREATE TABLE IF NOT EXISTS mcp_servers (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(40) NOT NULL,
  url           VARCHAR(300) NOT NULL,          -- https, Port 443, kein Benutzerinfo, keine IP/lokale Hosts
  description   VARCHAR(200) NOT NULL DEFAULT '',
  allowed_tools TEXT NOT NULL,                  -- JSON-Liste erlaubter Werkzeugnamen (Deny by Default, nie leer)
  enabled       TINYINT(1) NOT NULL DEFAULT 1,
  created_by    VARCHAR(64) NULL,
  created_at    DATETIME NOT NULL,
  updated_at    DATETIME NOT NULL,
  UNIQUE KEY uq_mcp_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
