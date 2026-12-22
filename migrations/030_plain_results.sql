-- ADR-CONNECT-013: Ergebnisse öffentlicher MCP-Aufträge optional unverschlüsselt (Standard: ohne Verschlüsselung, abschaltbar je Gruppe). Additiv.
ALTER TABLE processing_groups ADD COLUMN IF NOT EXISTS mcp_plain TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE agent_results ADD COLUMN IF NOT EXISTS is_plain TINYINT(1) NOT NULL DEFAULT 0;
