# Installierbare Pakete des BlogSite Agents

Erzeugt ein Debian-Paket und einen Windows-Installer (ADR-AGENT-008). Es wird nichts veröffentlicht; die Dateien landen in `out/agent-packages/` (nicht im Git).

```
node packaging/agent/build.mjs deb     # blogsite-agent_<version>_amd64.deb   (benötigt Docker)
node packaging/agent/build.mjs msi     # blogsite-agent-<version>-x64.msi     (benötigt das dotnet-Tool "wix" 5.x; Pfad per WIX_TOOL)
node packaging/agent/build.mjs all
```

Beide Pakete enthalten die offizielle Node.js-Laufzeit (Version in `build.mjs`, Prüfsumme gegen `SHASUMS256.txt` von nodejs.org), den Agenten und den Runner mit Produktionsabhängigkeiten. Zu jedem Paket entsteht eine `.sha256`-Datei.

## Debian / Ubuntu

```
sudo apt install ./blogsite-agent_0.1.1_amd64.deb
sudo blogsite-agent-url          # Einrichtungs-Adresse mit Token (nur lokal, 127.0.0.1:8787)
```
- Dienst `blogsite-agent` (systemd, gehärtet), Benutzer `blogsite-agent`, Daten `/var/lib/blogsite-agent` (0700), Konfiguration `/etc/blogsite-agent/agent.env` (0640).
- Deinstallieren: `sudo apt remove blogsite-agent` (Daten bleiben), `sudo apt purge blogsite-agent` (Daten und Benutzer werden gelöscht).

## Windows

`blogsite-agent-<version>-x64.msi` doppelklicken bzw. `msiexec /i … /qn` (Administratorrechte).
- Installation nach `C:\Program Files\BlogSite Agent`; Aufgabe „BlogSite Agent“ (Start mit Windows, Konto LOCAL SERVICE, kein Administrator).
- Daten, Konfiguration (`agent.env`) und Protokoll liegen unter `C:\ProgramData\BlogSite Agent` und sind nur für Administratoren und den Agenten zugänglich.
- Startmenü „BlogSite Agent – Oberfläche öffnen“ öffnet die Einrichtungsoberfläche (fragt nach Administratorrechten, weil das Protokoll den Token enthält).
- Deinstallieren über „Apps“; die Daten unter `ProgramData` bleiben erhalten und können von Hand gelöscht werden.

## Auslieferung über den Deploy
`deploy-strato` hat die Option `agent_packages`. Ist sie gesetzt, baut der Workflow beide Pakete einmal (Ubuntu-Runner, WiX, Docker), legt sie mit Prüfsummen nach `public/downloads/agent/` und lädt sie mit dem Release per SFTP hoch (nur nach Freigabe in `strato-production`; beim Dry-Run wird gebaut, aber nichts übertragen). Die Support-Seite „Agent installieren“ verlinkt dorthin.

## Grenzen (ehrlich)

- Der Windows-Installer ist **nicht signiert** (SmartScreen warnt). Ein Signaturzertifikat ist nicht vorhanden.
- Pakete sind nicht über ein Repository (apt/winget) verteilt; Verteilung und Veröffentlichung nur nach ausdrücklicher Freigabe.
- Debian-Paket nur amd64 (arm64 möglich: `buildDeb('arm64')`, ungetestet).
