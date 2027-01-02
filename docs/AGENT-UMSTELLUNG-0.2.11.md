# Umstellung der Runtime „Testdocker“ auf Agent 0.2.11

Anleitung für den Betreiber (DEV). Bezug: `docs/AGENT-ROLLOUT.md` (Abschnitt 0.2.11), OP-3 in `docs/OFFENE-PUNKTE-REENRICHMENT.md`. Die Anleitung geht von einem Agent aus, der mit `agent/docker-compose.yml` läuft; wie „Testdocker“ tatsächlich gestartet wird, ist nicht nachgewiesen und vorab zu klären.

**Image (fest, nicht `latest`):**
`ghcr.io/joergbrors/blogsite-agent:0.2.11@sha256:3b6f1371e9163bf770407ef40e39cea0ad820d7660e5a0d96e30d49d8128fe67`

Geprüft bei der Veröffentlichung (Lauf 53230793566): Provenance (SLSA v1, `main` bei `dd18c0d`), Cosign-Signatur, sauberer Start (`healthy`), `AGENT_BUILD_COMMIT=dd18c0d138648fc9522cba79ad251e819065264d`.

## 0. Vorher klären
- `docker ps` auf dem Rechner der Runtime: Container, Image und Volumen unter `/data` notieren (im Compose-Beispiel `agent-data`).
- **Das Volumen nie löschen.** Dort liegen Schlüssel, Kopplung und Zustand; ein neues Volumen erzwingt eine neue Kopplung (Connection-ID 3994 ginge verloren).
- Läuft der Agent nicht in Docker, sondern aus dem Quellstand: `git pull` auf `main` (ab `4a796cf`) und Agent neu starten. Den Build-Commit liefert dort nur `AGENT_BUILD_COMMIT` bzw. `build-info.json`.

## 1. Image laden
`docker pull` mit der Angabe oben (Digest-Form); optional mit `docker image inspect` den Digest gegenprüfen.

## 2. Container ersetzen (Volumen behalten)
- **Compose:** `AGENT_IMAGE` auf den Wert oben setzen, `docker compose up -d`.
- **`docker run`:** alten Container stoppen und entfernen (`docker rm`, nicht `docker volume rm`); neuen mit demselben `-v <Volumenname>:/data` und denselben Umgebungsvariablen (Profil, Name, Port) starten.
- Bei korrektem Volumen startet der Agent gekoppelt, es erscheint kein neuer Einrichtungslink.
- Die Runtime „Testdocker“ nicht mit Testbefehlen belasten.

## 3. Prüfen
- `docker logs`: „BlogSite Agent 0.2.11, Profil connect“, keine Fehler, kein neuer Einrichtungslink.
- `docker exec <Container> printenv AGENT_BUILD_COMMIT` = `dd18c0d138648fc9522cba79ad251e819065264d`.
- Cockpit, Runtimes, „Testdocker“: Version **0.2.11**, Build-Commit **dd18c0d…**, erreichbar, `pdf.text` Version 2 READY. Die Meldung kann bis zum nächsten Takt dauern.

## 4. Rückweg
Vorheriges Image wieder eintragen und den Container neu erstellen; das Volumen bleibt unverändert.

## 5. Danach
Reenrichment-Lauf nach `docs/REENRICHMENT-LAUF-CHECKLISTE.md` (Antrag 4007). Offener Punkt OP-1: Der Dokument-Cache im Agent kann Fakten (46) verhindern; ein Lauf belegt das erst.
