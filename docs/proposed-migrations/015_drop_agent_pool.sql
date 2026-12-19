-- VORSCHLAG – NICHT in migrations/ ablegen, bevor die Löschung ausdrücklich freigegeben ist (der Migrator wendet jede Datei in migrations/ automatisch an!).
-- Entfernt den alten Agent-Pool (ADR-INFRA-006, abgelöst durch BlogSite Connect, ADR-CONNECT-008).
--
-- Voraussetzungen (alle erfüllt und dokumentiert, sonst nicht ausführen):
--  1. Backup erstellt (tools/backup.php) und Wiederherstellung getestet.
--  2. Admin → Verbindungen zeigt „0 Pool-Agenten ohne Verbindung“ (alle übernommen/neu gekoppelt oder bewusst verworfen).
--  3. Kein aktiver Client ruft mehr /api/agent/pool/* auf (diese Endpunkte sind seit der Konsolidierung entfernt).
--  4. Ausdrückliche Freigabe des Auftraggebers für die destruktive Migration.
--
-- Danach auch connect_connections.legacy_pool_agent_id und den Index uq_connect_legacy_pool entfernen (Verweise ins Leere).
ALTER TABLE connect_connections DROP INDEX IF EXISTS uq_connect_legacy_pool;
ALTER TABLE connect_connections DROP COLUMN IF EXISTS legacy_pool_agent_id;
DROP TABLE IF EXISTS pool_members;
DROP TABLE IF EXISTS pool_agents;
