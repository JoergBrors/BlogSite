# ADR-AGENT-005 – Persistente lokale Job-Verwaltung
Status: vorgeschlagen (2026-12-20)

## Entscheidung
1. **Speicher:** SQLite über das in Node ≥ 22.13 enthaltene `node:sqlite` (keine Fremdabhängigkeit, keine nativen Module im Image, AMD64/ARM64 identisch). Datei `/data/agent.db`, `journal_mode=WAL`, `synchronous=FULL`, `foreign_keys=ON`. Begründung gegen `better-sqlite3`: natives Modul, zusätzliche Lieferkette. Risiko: `node:sqlite` ist als „Release Candidate/experimentell“ gekennzeichnet; das Image fixiert die Node-Version über Digest (ADR-RELEASE-003), und ein Test beim Start prüft die Verfügbarkeit.
2. **Einzige führende Konfiguration:** Definitionen und Versionen liegen in SQLite. `definitions.json` wird beim ersten Start **einmalig importiert** und dann in `definitions.json.migrated` umbenannt (Rückfall möglich, keine Konfiguration geht verloren); danach schreibt nichts mehr nach `definitions.json`.
3. **Tabellen:** `meta`, `agents` (Schlüssel, aktiv/pausiert, aktuelle Version), `agent_versions` (Definition JSON, UTC-Zeit), `schedule_state` (nächstes Fenster, letztes Fenster), `runs` (Lauf-Identität, Fenster/Trigger, Status, Versuche, Zeiten, Fehlercode, Kosten, Übertragungsstatus), `outbox` (Art, Nutzlast, Status, Versuche, nächster Versuch, Empfangsbestätigung), `commands` (empfangene Befehle, Status), `grant_state` (Ausführungsfreigabe). Ereignisse (Lauf begonnen/fehlgeschlagen/abgebrochen) werden in `runs` geführt und über `outbox` übertragen; eine eigene Ereignistabelle gibt es nicht.
4. **Migrationen:** `PRAGMA user_version`, fortlaufende, in Transaktionen angewendete Schritte; ein Start mit neuerer Datenbankversion als Programm bricht ab (kein stilles Downgrade). Vor einer Migration entsteht eine Sicherung (`agent.db.bak-<version>`).
5. **Lauf-Identität** (`run_key`): SHA-256 über `agent_key`, `config_version` und entweder das UTC-Zeitfenster (geplant) oder eine einmalige Auslöser-ID (manuell/Befehl). Unique-Constraint auf `(agent_key, run_key)`; ein zweiter Versuch, dasselbe Fenster anzulegen, ist wirkungslos.
6. **Zustände:** `scheduled → running → succeeded | failed | cancelled`; Sonderzustand `interrupted` für beim Start gefundene `running`-Läufe. Alle Übergänge in einer Transaktion mit Prüfung des Vorzustands (compare-and-set).
7. **Wiederherstellung:** Beim Start werden `running`-Läufe ohne lebenden Prozess zu `interrupted`; innerhalb von `max_attempts` wird neu versucht (Versuchszähler bleibt), sonst `failed`. Ergebnisse in der Outbox bleiben unberührt.
8. **Sicherung/Wiederherstellung:** `node:sqlite` `backup()` erzeugt eine konsistente Kopie im Betrieb; Wiederherstellung = Datei zurückkopieren bei gestopptem Container. Schlüssel/Zertifikat (`/data/…`) werden getrennt gesichert (ADR-CONNECT-006).
9. In der Datenbank liegen **keine** Provider-Zugangsdaten, keine privaten age-Schlüssel und keine Klartext-Ergebnisse.

Verwandt: [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md), [ADR-AGENT-004](ADR-AGENT-004-push-and-outbox.md), [ADR-RELEASE-003](ADR-RELEASE-003-supply-chain.md).

**Fortschreibung (Control Plane):** Die lokale Datenbank speichert zusätzlich die zuletzt angewendete zentrale Konfiguration (`origin`, `central_version`, wartende lokale Freigaben). Zentral verwaltete Workloads sind lokal schreibgeschützt (ADR-PLATFORM-003/-004). Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).
