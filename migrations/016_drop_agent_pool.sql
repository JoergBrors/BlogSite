-- DESTRUKTIV (vom Auftraggeber ausdrücklich freigegeben): entfernt den alten Agent-Pool (ADR-INFRA-006, abgelöst durch BlogSite Connect, ADR-CONNECT-008).
-- Der Migrator wendet diese Datei beim ersten Request nach dem Deploy automatisch an. VOR DEM DEPLOY: Backup (tools/backup.php) und prüfen,
-- dass keine Pool-Agenten mehr gebraucht werden (der Übernahme-Assistent ist entfernt; Verbindungen aus dem Pool wurden neu gekoppelt oder verworfen).
-- Entfernt außerdem connect_connections.legacy_pool_agent_id samt Index.
ALTER TABLE connect_connections DROP INDEX IF EXISTS uq_connect_legacy_pool;
ALTER TABLE connect_connections DROP COLUMN IF EXISTS legacy_pool_agent_id;
DROP TABLE IF EXISTS pool_members;
DROP TABLE IF EXISTS pool_agents;
