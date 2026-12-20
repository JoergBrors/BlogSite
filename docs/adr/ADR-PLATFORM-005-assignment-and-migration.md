# ADR-PLATFORM-005 – Workload-Zuweisung und Migration
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
1. Eine Zuweisung hat eine **Epoche** (monoton je Workload) und einen Zustand `pending → active → handover → released`. Ergebnisse und Ereignisse nimmt der Server nur von der **aktiven** Epoche an (sonst 409), damit beim Wechsel nie zwei Runtimes ausführen.
2. **Runtime-Wechsel:** Die bisherige Runtime erhält den Workload nicht mehr im Paket, beendet den laufenden Lauf, meldet `released`; erst dann wird die neue Epoche aktiv. „Erzwingen“ ist nur mit ausdrücklicher Admin-Bestätigung möglich.
3. **Migration:** Bestehende Docker-Verbindungen sind Runtimes. Lokale Definitionen übernimmt der Admin nach Prüfung über den Befehl `publish_definition` (nur freigegebene Felder, nie Secrets/Schlüssel/Ergebnisse); die lokale Kopie wird danach zentral verwaltet. Alt-Verbindungen vom Typ Provider werden über einen Assistenten in Workloads umgewandelt und erst nach Bestätigung widerrufen.
4. Historien, Reviews, Zertifikate und historische Migrationen bleiben unverändert.
