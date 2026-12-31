-- Einrichtungsstand und Rückbau-Information der MCP-Profile brauchen mehr als 400 Zeichen. Idempotent.
ALTER TABLE mcp_settings MODIFY v TEXT NOT NULL;
