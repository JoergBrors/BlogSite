# ADR-AGENT-009 – Betriebsprotokoll des Agents
Status: vorgeschlagen (2026-12-29). Bezug: ADR-UX-006 (nur technische Zahlen), ADR-AGENT-005 (keine Klartext-Ergebnisse lokal), ADR-AGENT-008 (Pakete), ADR-AI-008/009.

## Kontext
Ohne Messwerte je Laufschritt lässt sich nicht belegen, wo Zeit und Token verloren gehen (z. B. warum eine Recherche abgeschnitten wird). `agent.log` (Windows) wird bei jedem Start überschrieben, Debian nutzt das Journal; es gibt keine auswertbaren Dateien.

## Entscheidung
- **Standard aus.** Einschalten über `agent.env`: `AGENT_LOG=info|debug`, `AGENT_LOG_DIR` (Standard `<Datenverzeichnis>/logs`), `AGENT_LOG_KEEP_DAYS` (1–3, fest auf 3 begrenzt), `AGENT_LOG_MAX_MB` je Tag (Standard 50). Änderungen wirken nach Neustart.
- **Inhaltsfrei:** JSON Lines (`agent-JJJJ-MM-TT.log`); geschrieben werden nur Zahlen, Wahrheitswerte und kurze Kennungen (`[A-Za-z0-9_:.-]`, ≤ 40 Zeichen, nicht schlüsselartig). Alles andere (Texte, Prompts, Adressen, Objekte) wird verworfen. Die Laufkennung wird als 8-stelliger Hash geschrieben.
- **Aufbewahrung:** höchstens 3 Kalendertage (UTC, heute + 2). Beim Start und täglich (Agent-Zyklus, kein eigener Prozess) werden frühere Tage gzip-komprimiert (Original danach gelöscht) und ältere Dateien samt verwaister Temp-Dateien gelöscht. Fremde Dateien im Ordner bleiben unberührt.
- **Robust:** Schreibfehler pausieren das Protokoll eine Minute, stoppen den Agenten nie. Tagesgrenze: eine Schlussmeldung `log.capped`, danach keine Zeilen bis zum Folgetag.
- **stdout unverändert** (`agent.log`/Journal/Docker-Logs), damit die Einrichtungs-Adresse weiter gefunden wird; Messereignisse gehen nur in die eigene Datei.
- **Messpunkte:** `run.start/run.end`, `research.plan`, `research.context`, `llm.run`, `chapters.call`; Ebene debug: `llm.attempt` (über den `trace`-Haken des Runners) und `catalog.source`. Auswertung: `agent/bench/log-report.mjs`.
- Status (an/aus, Ebene, Dateien, Größe) steht in der Diagnose (`logging`); kein Download.

## Grenzen
Unter Windows wird `agent.log` (stdout-Umleitung) nicht rotiert; es bleibt klein, weil Messereignisse nicht dorthin gehen. Bestehende `agent.env` werden bei Updates nicht verändert; die Variablen sind dort von Hand zu ergänzen.
