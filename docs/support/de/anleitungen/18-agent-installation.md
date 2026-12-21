# Agent installieren (Windows und Debian/Ubuntu)

Neben dem Docker-Image ([Docker Desktop](/support/docker-desktop)) gibt es den BlogSite Agent als Installationspaket. Die Pakete enthalten die Laufzeit (Node.js) und keinerlei Zugangsdaten oder Schlüssel; diese entstehen erst beim Koppeln im lokalen Datenordner.

**Download:** [BlogSite Agent 0.1.0 auf GitHub](https://github.com/JoergBrors/BlogSite/releases/tag/agent-v0.1.0) (Vorabversion)

| System | Datei |
|---|---|
| Windows 64 Bit | `blogsite-agent-0.1.0-x64.msi` |
| Debian, Ubuntu (amd64) | `blogsite-agent_0.1.0_amd64.deb` |

## Vor der Installation: Datei prüfen
Neben jeder Datei liegt eine `.sha256`-Datei. Die Prüfsumme muss mit der Datei übereinstimmen.
- Windows (PowerShell): `Get-FileHash .\blogsite-agent-0.1.0-x64.msi -Algorithm SHA256`
- Linux: `sha256sum -c blogsite-agent_0.1.0_amd64.deb.sha256`

## Windows
1. MSI doppelklicken und die Rückfrage nach Administratorrechten bestätigen. **Der Installer ist nicht signiert:** Windows zeigt eine SmartScreen-Warnung („Weitere Informationen“ → „Trotzdem ausführen“). Bitte vorher die Prüfsumme kontrollieren.
2. Der Agent startet automatisch als Aufgabe „BlogSite Agent“ (Konto *Lokaler Dienst*, kein Administrator) und bei jedem Windows-Start.
3. Im Startmenü **BlogSite Agent – Oberfläche öffnen** wählen (fragt nach Administratorrechten, weil der Einrichtungs-Token im Protokoll steht). Die Oberfläche ist nur auf diesem Rechner unter `http://127.0.0.1:8787` erreichbar.
4. In der Oberfläche mit dem Kopplungscode aus BlogSite koppeln (siehe [Connect](/support/connect)), danach in BlogSite bestätigen.

Daten, Konfiguration (`agent.env`) und Protokoll liegen unter `C:\ProgramData\BlogSite Agent` und sind nur für Administratoren und den Agenten zugänglich. Provider-Schlüssel gehören in `agent.env`, nie in BlogSite.

## Debian / Ubuntu
```
sudo apt install ./blogsite-agent_0.1.0_amd64.deb
sudo blogsite-agent-url
```
Der zweite Befehl zeigt die Einrichtungs-Adresse mit Token. Der Dienst `blogsite-agent` läuft gehärtet unter einem eigenen Benutzer; Daten liegen in `/var/lib/blogsite-agent`, die Konfiguration in `/etc/blogsite-agent/agent.env` (nach Änderung `sudo systemctl restart blogsite-agent`).

## Aktualisieren und entfernen
- **Aktualisieren:** neues Paket installieren; Kopplung und Daten bleiben erhalten. Eine automatische Aktualisierung gibt es nicht.
- **Windows entfernen:** unter „Apps“ deinstallieren. Die Daten unter `ProgramData` bleiben erhalten und lassen sich von Hand löschen.
- **Debian entfernen:** `sudo apt remove blogsite-agent` (Daten bleiben) bzw. `sudo apt purge blogsite-agent` (Daten und Benutzer werden gelöscht).

## Grenzen dieser Vorabversion
Nur amd64; Windows-Installer unsigniert; kein Paketrepository und keine Selbstaktualisierung. Getestet sind Installation, Start und Entfernung; ein Windows-Neustart und ein Update über eine neuere Version sind noch nicht geprüft.
