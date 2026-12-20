# ADR-PLATFORM-009 – Lokale Vertrauensgrenzen
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
Die Runtime setzt Grenzen durch, die zentrale Konfiguration nicht aufheben kann:
1. **Vertrauensrichtlinie** (`trust`-Konfiguration im Datenvolumen, lokal bearbeitbar): erlaubte Provider-Endpunkte, erlaubte Quellenhosts, MCP-Server/-Tools (bestehende lokale Freigabe im Gateway), Obergrenzen für Kosten, Laufzeit, Parallelität.
2. **Sicherheitskritische Felder** (Provider-Endpunkt, MCP-Ziel, Secret-Zuordnung, neue Quellenhosts, neue Tools) werden nur angewendet, wenn die Richtlinie sie deckt oder sie lokal einmal bestätigt wurden. Sonst Zustand „wartet auf lokale Freigabe“; die letzte gültige Version bleibt aktiv.
3. Keine verteilte Programmlogik, keine Remote-Code-Ausführung, keine pauschalen Netzwerkfreigaben (SSRF-Schutz und DNS-Pinning des Gateways bleiben). MCP-Inhalte und Tool-Ergebnisse sind nicht vertrauenswürdig.
4. Agenten veröffentlichen nie; Review ist Pflicht.
