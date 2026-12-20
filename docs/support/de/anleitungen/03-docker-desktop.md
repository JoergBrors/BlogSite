# Agent mit Docker Desktop betreiben

1. Docker Desktop installieren und starten.
2. Die Compose-Datei aus den [Downloads](/support/downloads) verwenden und `docker compose up -d` ausführen.
3. Den Link mit Zugriffstoken aus `docker logs` öffnen (lokale Oberfläche, nur auf diesem Rechner erreichbar, Port 8787).
4. Koppeln wie unter [Connect](/support/connect) beschrieben.

Der Container läuft als normaler Benutzer, mit schreibgeschütztem Dateisystem und ohne zusätzliche Rechte. Provider-Schlüssel (z. B. `ANTHROPIC_API_KEY`) werden nur als Umgebungsvariablen übergeben und nie gespeichert oder angezeigt. Das Datenvolumen enthält den Verbindungsschlüssel und die Agentendatenbank (`agent.db` mit Definitionen, Zeitplänen, Läufen und wartenden Übertragungen) – sichere es wie ein Passwort und sichere es mit dem Container angehalten (siehe Backup und Restore). Der Container meldet seinen Zustand über `/healthz`.
