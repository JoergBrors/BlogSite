# Updates

1. Release-Notes und Kompatibilität unter [Downloads](/support/downloads) lesen.
2. Datenbank sichern ([Backup und Restore](/support/backup-und-restore)).
3. Neue Version hochladen. Fehlende Datenbankmigrationen werden beim ersten Aufruf automatisch eingespielt.
4. Agenten-Image aktualisieren: neue Version (mit Digest) in der Compose-Datei eintragen, `docker compose pull && docker compose up -d`. Das Datenvolumen und die Verbindung bleiben erhalten.

Releases haben Prüfsummen (`SHA256SUMS`) und ein Manifest; prüfe sie vor der Installation.
