# ADR-AGENT-008: Installierbare Pakete (Debian, Windows)

Status: angenommen (Umsetzung lokal, ohne Veröffentlichung)

## Entscheidung
1. Der Agent wird zusätzlich zum Docker-Image als **.deb** (Debian/Ubuntu, systemd) und als **.msi** (Windows) gebaut. Beide bringen die offizielle Node.js-Laufzeit mit; die Prüfsumme wird beim Bau gegen `SHASUMS256.txt` von nodejs.org geprüft.
2. Kein Dauer-Root: Linux läuft als Systembenutzer `blogsite-agent` mit gehärteter Unit (NoNewPrivileges, ProtectSystem=strict, keine Capabilities); Windows läuft als Aufgabe unter LOCAL SERVICE, Datenordner nur für SYSTEM, Administratoren und LOCAL SERVICE.
3. Die Oberfläche bleibt auf 127.0.0.1; der Einrichtungs-Token steht im Dienstprotokoll bzw. in `agent.log` (nur privilegiert lesbar).
4. Keine Zugangsdaten, Schlüssel oder Provider-Secrets im Paket; Schlüssel entstehen beim Koppeln im Datenordner. Provider-Schlüssel werden lokal in `agent.env` eingetragen.
5. Daten überleben Deinstallation/Update (Debian: nur `purge` löscht); Updates sind Paketaktualisierungen, keine Selbstaktualisierung.
6. Der Deploy-Workflow kann die Pakete auf Wunsch (`agent_packages`) einmal bauen und im Webspace unter `/downloads/agent/` bereitstellen (gleiche Freigabe wie der Deploy, ohne Secrets in den Paketen). Eine Veröffentlichung als GitHub-Release bleibt ein manueller Schritt. Pakete werden nicht automatisch veröffentlicht; Veröffentlichung und Signierung erfordern eine ausdrückliche Freigabe.

## Folgen
Offen: Code-Signatur (Windows), Paketrepository, arm64, automatisierter Release-Workflow. Der Docker-Weg bleibt der Referenzweg (ADR-CONNECT-004).
