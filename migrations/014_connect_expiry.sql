-- Phase 8: Ablaufwarnungen (60/30/7 Tage) laufen über notification_log (je Verbindung, Zertifikat und Stufe höchstens eine Nachricht); keine Schemaänderung nötig.
-- Index für die Pool-Übernahme (ADR-CONNECT-008): je Pool-Agent höchstens eine Verbindung, wiederholbar.
CREATE UNIQUE INDEX IF NOT EXISTS uq_connect_legacy_pool ON connect_connections (legacy_pool_agent_id);
