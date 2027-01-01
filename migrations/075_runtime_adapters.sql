-- Adapter-Übersicht der Runtime (ADR-PLATFORM-013): kompakte, begrenzte Meldung des Agents; nur lesend für MCP/Cockpit. Additiv und idempotent; alte Agents lassen die Spalten leer.
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS adapters_json TEXT NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS adapters_at DATETIME NULL;
