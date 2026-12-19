# ADR-CONNECT-008 – Migration des Agent-Pools
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: umgesetzt in Phase 8 (Details in docs/CONNECT-PLAN.md)

## Bestand
Tabellen `pool_agents`, `pool_members` (Migration 011), Konfiguration verschlüsselt mit `POOL_CONFIG_KEYS`, API `/api/agent/pool/*`, Berechtigung `agent.pool`, Admin `/admin/pool`. Auf dem Live-Server ist Migration 011 noch nicht angewendet (Stand 2026-12-19), also existieren dort keine Pool-Daten.

## Vorgehen
1. **Additiv**: neue `connect_*`-Tabellen (Migration 013); Pool bleibt unverändert lauffähig (Übergangszeitraum).
2. **Kein automatisches Übernehmen** von Schlüsseln oder Zertifikaten. Ein Migrationsassistent listet Pool-Agenten und legt je Eintrag eine **Verbindung im Zustand „Neu koppeln erforderlich“** an; Administratoren sehen einen Hinweis. Provider-Zugangsdaten gehörten nie in den Pool und werden nicht übertragen.
3. **Übergang**: Pool-Menü zeigt „veraltet“; neue Agenten nur noch über Verbindungen. Dauer: bis alle Einträge neu gekoppelt oder verworfen sind (Admin-Entscheidung, Standard 90 Tage).
4. **Rückfall**: Pool-Tabellen und API bleiben bis zur Freigabe des Entfernens unverändert; Rückkehr = Menüpunkt wieder anzeigen. Entfernung erst in einer späteren Migration nach ausdrücklicher Freigabe und Backup.

Verwandt: [ADR-INFRA-006](ADR-INFRA-006-agent-pool.md), [ADR-CONNECT-001](ADR-CONNECT-001-integration-platform.md).
