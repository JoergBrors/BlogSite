# ADR-PLATFORM-011 – Typabhängige Komponenten und Discovery
Status: vorgeschlagen (2026-12-21); ergänzt ADR-PLATFORM-007

## Entscheidung
- Komponententypen (KI-Recherche, Declarative Agent, MCP-Redaktionsworker, MCP-Workflow, RSS-/Atom-Monitor, Webseiten-/API-Monitor, Crawler, Custom) zeigen nur relevante Felder; Validierung serverseitig typabhängig.
- Wiederverwendbare Integrationen (Provider, MCP-Server, Feeds, Azure) per Auswahl.
- Discovery (Feeds, Modelle, MCP-Tools) läuft auf der Runtime mit SSRF-Schutz; Tests sind getrennt in kostenlose Auth-Tests und bestätigungspflichtige Modelltests.
- Secret-Referenzen: Name wie `GOOGLE_API_KEY` (wörtlich als Umgebungsvariable) oder Altschema (`BLOGSITE_SECRET_<REF>`); nie der Schlüssel selbst.
