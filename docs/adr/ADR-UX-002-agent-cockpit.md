# ADR-UX-002 – Agent Cockpit
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Zentral: Das **Cockpit** (`/admin`) ist die Betriebsübersicht mit anklickbaren Kennzahlen (Runtimes online/offline, aktive/fehlerhafte Komponenten, laufende/fehlgeschlagene Jobs, Prüfaufgaben, Übertragungen, Konfigurationsabweichungen, Zertifikatsablauf, Kosten) und einer Liste „Aufmerksamkeit erforderlich“. Es zeigt ausschließlich gemeldete Daten; Unbekanntes wird als „nicht verfügbar“ angezeigt, nie als erfundene Null.
2. Lokal: Das **Agent Cockpit** der Runtime (Übersicht, Monitoring, Komponenten, Zeitpläne, Jobs, Historie, Übertragungen, Provider, MCP, Benutzer, Zertifikate, Diagnose, Einstellungen) nutzt dieselbe Shell, Statusfarben und Formulare. Es wird weiter vom Agenten selbst ausgeliefert und funktioniert ohne externe Ressourcen.
3. Zentral verwaltete Einstellungen sind gekennzeichnet und lokal schreibgeschützt; lokale Sicherheitsrichtlinien, Secrets und Recovery bleiben lokal.
