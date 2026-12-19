# Konsolidierung BlogSite Connect (Entwurf)

## Inhalt
- Agent-Pool entfernt (Code, Menü, API, Scope `agent.pool`, Werkzeuge, CI); Verbindungs-Diagnoseseite und Funktionsbearbeitung; Pool-Tabellen werden durch Migration 016 gelöscht.
- Author App überträgt verschlüsselte Entwürfe über Connect (`author.submit`, Eigentümer-Zuordnung, restriktives CORS, Migration 015).
- Support-Downloads nur bei kompatiblem Release-Manifest (Image-Digest, Plattformen, Compose); Deploy kann ein streng geprüftes Manifest ins Paket legen (`release_version`).
- MCP-Gateway an die Job-Verarbeitung angebunden, DNS-Pinning, ausdrücklich freigegebene lokale Ziele.
- Runner/Agent: Adapter Google Gemini und Azure AI Foundry; grafischer Agenten-Editor; Crawler-Profil.
- Wizard-Schritt 12 (Connect, Release, Support, Rechtliches); Anleitung „Provider-Zugangsdaten“.

## Test
Siehe `docs/ACCEPTANCE-CONNECT-CONSOLIDATION.md` (je Kriterium implementiert/getestet/produktiv verifiziert, inklusive Lücken).

## Risiken und Freigaben
- Migration 015 ist additiv (zwei Spalten).
- **Migration 016 ist destruktiv** (löscht `pool_agents`, `pool_members`, `legacy_pool_agent_id`; vom Auftraggeber freigegeben). Sie läuft beim ersten Request nach dem Deploy automatisch: **vorher Backup** (`tools/backup.php`). Der Pool-Übernahme-Assistent ist entfernt.
- Nach dem Merge ist ein Deploy nötig (ausdrückliche Freigabe in `strato-production`).
- Release-Workflows, Azure-Bereitstellung und Container-Pairing gegen echten HTTPS-Server sind ungeprüft.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
