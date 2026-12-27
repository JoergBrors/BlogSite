# Catalog Management Center – Stand

| Slice | Inhalt | ADR | implementiert | automatisiert getestet | im Browser geprüft | produktiv |
|---|---|---|---|---|---|---|
| M11 | Registry, Versionen, Ergebnisse, Historie, Aufbewahrung | 001, 011 | ja | ja | nein | nein |
| M12 | Center-UI | 010 | ja | Render-Tests | nein | nein |
| M13 | Agent-Engine/Adapter | 003 | ja | ja | – | nein (Agent 0.1.3) |
| M14 | Rule Builder | 004 | ja | ja | nein | nein (Agent 0.1.3) |
| M15 | Health-Check | 005 | ja | ja | nein | nein (Agent 0.1.3) |
| M16 | 12 Vorlagen, Quellenprüfung | 002 | ja | ja (56 Quellen real abgerufen) | – | nein |
| M17 | Komponenten-Integration | 008 | ja | ja | nein | nein |
| M18 | Import/Export | 006 | ja | ja | nein | nein |

Sicherheit: ADR-CATALOG-007. Abgrenzung (M19–M21 offen): ADR-CATALOG-009. Quellen: [CATALOG-SOURCES.md](CATALOG-SOURCES.md).
Stand: lokal committed auf `feature/mcp-platform`, nicht gepusht/deployt.
