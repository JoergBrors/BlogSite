# Backup und Restore

Sichere regelmäßig:
- die **Datenbank** (Dump),
- `config/.env` und `config/certs/` (Zugangsdaten, Zertifikate – geschützt aufbewahren),
- den **age-Schlüssel** (verschlüsselt, offline, getrennt vom Rechner).

Nicht kopieren: Verbindungsschlüssel von Agenten und Apps. Nach einer Wiederherstellung auf einem anderen Rechner koppelst du neu. Teste die Wiederherstellung mindestens einmal auf einem anderen System.

## Agent-Datenvolumen
Das Datenvolumen des Agenten enthält `agent.db` (Definitionen, Zeitpläne, Läufe, wartende Übertragungen). Sichere es bei **angehaltenem Container** (`docker compose stop`) durch Kopieren des Volumens; der Agent legt vor jeder Datenbankmigration zusätzlich selbst eine Sicherung an. Nach einer Wiederherstellung startet der Agent mit den gesicherten Zeitplänen; verpasste Läufe holt er nur im Rahmen des Nachholfensters nach, wartende Übertragungen sendet er nach. Der Verbindungsschlüssel im Volumen sollte nicht auf andere Rechner kopiert werden.
