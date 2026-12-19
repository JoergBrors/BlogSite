# ADR-CONNECT-008 – Migration des Agent-Pools
Status: angenommen (Freigabe 2026-12-19), fortgeschrieben 2026-12-19 · Umsetzung: Code entfernt, Tabellen vorerst erhalten (Löschung nur nach ausdrücklicher Freigabe)

## Bestand
Tabellen `pool_agents`, `pool_members` (Migration 011), Konfiguration verschlüsselt mit `POOL_CONFIG_KEYS`, API `/api/agent/pool/*`, Berechtigung `agent.pool`, Admin `/admin/pool`. Auf dem Live-Server ist Migration 011 noch nicht angewendet (Stand 2026-12-19), also existieren dort keine Pool-Daten.

## Vorgehen
1. **Additiv**: neue `connect_*`-Tabellen (Migration 013); Pool bleibt unverändert lauffähig (Übergangszeitraum).
2. **Kein automatisches Übernehmen** von Schlüsseln oder Zertifikaten. Ein Migrationsassistent listet Pool-Agenten und legt je Eintrag eine **Verbindung im Zustand „Neu koppeln erforderlich“** an; Administratoren sehen einen Hinweis. Provider-Zugangsdaten gehörten nie in den Pool und werden nicht übertragen.
3. **Übergang**: Pool-Menü zeigt „veraltet“; neue Agenten nur noch über Verbindungen. Dauer: bis alle Einträge neu gekoppelt oder verworfen sind (Admin-Entscheidung, Standard 90 Tage).
4. **Rückfall**: Pool-Tabellen und API bleiben bis zur Freigabe des Entfernens unverändert; Rückkehr = Menüpunkt wieder anzeigen. Entfernung erst in einer späteren Migration nach ausdrücklicher Freigabe und Backup.

Verwandt: [ADR-INFRA-006](ADR-INFRA-006-agent-pool.md), [ADR-CONNECT-001](ADR-CONNECT-001-integration-platform.md).

## Fortschreibung: Konsolidierung (kein dauerhafter Parallelbetrieb)
Entscheidung des Auftraggebers: Die Connect-Architektur ist verbindlich; ein dauerhafter Parallelbetrieb des Agent-Pools ist nicht gewünscht.
- **Entfernt (Code):** `src/Pool/`, `agent-pool/`, `templates/pool-admin.php`, Admin-Route `/admin/pool`, API `/api/agent/pool/*`, Berechtigung `agent.pool`, Konfiguration `POOL_CONFIG_KEYS`, `tools/pool-key.php`, Pool-Tests und -Workflows. Neue Pool-Agenten können nicht mehr angelegt werden.
- **Bewusst erhalten, bis zur Freigabe:** Die Tabellen `pool_agents`/`pool_members` (Migration 011, historisch unverändert) und der Übernahme-Assistent unter Admin → Verbindungen. So gehen bestehende Daten nicht verloren; der Assistent legt je Pool-Agent eine Verbindung „Neu koppeln erforderlich“ an. Schlüssel, Zertifikate und die verschlüsselte Pool-Konfiguration werden **nicht** übernommen (Provider-Zugangsdaten waren nie im Pool).
- **Funktionsüberführung:** Die Pool-Konfigurationsauslieferung entfällt. Konfiguration eines Agenten liegt künftig in der deklarativen Agentendefinition (ADR-AGENT-001); Provider-Schlüssel bleiben in der Laufzeit des Agenten.
- **Löschung der Tabellen:** Vorschlag `docs/proposed-migrations/015_drop_agent_pool.sql` (bewusst nicht in `migrations/`, weil der Migrator dort jede Datei automatisch anwendet). Voraussetzungen: Backup mit getesteter Wiederherstellung, „0 Pool-Agenten ohne Verbindung“, ausdrückliche Freigabe.
- **Offen/ungeprüft:** Ob auf der Live-Installation Pool-Daten oder aktive Pool-Clients existieren, ist von hier nicht prüfbar (kein Datenbankzugang). Das zeigt Admin → Verbindungen („n Pool-Agent(en) haben noch keine Verbindung“).
