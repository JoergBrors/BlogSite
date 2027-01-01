-- Runtime Health Protocol V2 (ADR-CONNECT-021): zusätzliche, begrenzte Laufzeitangaben je Verbindung. Additiv und idempotent; alte Agents lassen die Spalten leer.
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS protocol_version SMALLINT UNSIGNED NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS build VARCHAR(40) NULL;
-- Hinweis: connect_runtime.capabilities (Migration 019) bleibt die Steuerungsmeldung der Konfiguration; die gemeldeten Befehls-Fähigkeiten stehen getrennt in runtime_caps.
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS runtime_caps VARCHAR(600) NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS health_json TEXT NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS health_rev CHAR(16) NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS health_at DATETIME NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS agent_time_utc DATETIME NULL;
ALTER TABLE connect_runtime ADD COLUMN IF NOT EXISTS clock_skew_s INT NULL;
