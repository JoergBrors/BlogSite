# Backup und Restore

Sichere regelmäßig:
- die **Datenbank** (Dump),
- `config/.env` und `config/certs/` (Zugangsdaten, Zertifikate – geschützt aufbewahren),
- den **age-Schlüssel** (verschlüsselt, offline, getrennt vom Rechner).

Nicht kopieren: Verbindungsschlüssel von Agenten und Apps. Nach einer Wiederherstellung auf einem anderen Rechner koppelst du neu. Teste die Wiederherstellung mindestens einmal auf einem anderen System.
