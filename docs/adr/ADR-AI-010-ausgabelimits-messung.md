# ADR-AI-010 – Ausgabelimits, Batch-Wiederholung und gemessene Token je Komponente
Status: vorgeschlagen (2026-12-30). Bezug: ADR-AI-004 (Kosten unbekannt bleiben unbekannt), ADR-AI-006 (OpenAI-Batch), ADR-AI-008 (Token-Budget), ADR-AGENT-009 (Betriebsprotokoll).

## Anlass
Ein echtes Agent-Protokoll (Komponente Commvault, Tiefe standard, Batch) zeigte: Ausgabe nach 4096 Token abgeschnitten (`max_output_tokens`), Lauf endete als `invalid_output`. Der Batch-Pfad kannte keine Wiederholungsleiter. Gemessene Eingabe 6340 Token gegen geschätzte 1357; die Ursache des Unterschieds ist noch nicht belegt.

## Entscheidung
1. **Ausgabelimits** (`OUTPUT_LIMITS` in `agent/src/runtime.mjs`): quick 3000, standard 8000, detail 12000, deep 16000 (vorher 2048/4096/8192/12000). Das sind begründete Startwerte; sie sind mit Protokolldaten zu prüfen (`agent/bench/log-report.mjs`).
2. **Batch-Wiederholung:** Ein abgeschnittener Batch-Lauf darf genau einmal mit der nächsten Stufe der Leiter (ADR-AI-008) neu eingereicht werden (`resubmit: true`, eigener Idempotenzschlüssel `<basis>:a<n>`, eigenes 24-h-Fenster). Ohne `resubmit` bleibt es bei einem Versuch.
3. **Gemessene Token je Komponente:** Der Agent meldet `tokens_in`, `tokens_out`, `out_limit` (Ganzzahlen, sonst NULL); Migration 061 speichert sie in `ai_usage`. Die Komponentendetailseite zeigt Panel „Token-Größe“: zuletzt, Maximum, Wachstum (Mittel der neueren gegen die ältere Hälfte der letzten 30 Läufe, ab 4 Läufen), Limit-Nutzung, Warnung ab 90 %. Der Modus `batch` wird serverseitig angenommen (zuvor wurden Batch-Läufe nicht in `ai_usage` verbucht).
4. **Debug-Ereignisse** (nur Zahlen/Kennungen, nie Inhalte): `llm.input` (Zeichen je Bestandteil, Token-Schätzung, Leiter, Reserve, Kontextfenster), `llm.attempt` (zusätzlich Reasoning-, Cache-Token, Abschlussgrund), `research.items` (Anzahl, Größenverteilung, Vorgängerartikel), `run.sys` (Speicher, Metriken), `batch.state`/`batch.after`.
5. **Keine Dateiübergabe an den Anbieter** (OpenAI `input_file`, Anthropic Files API): Dateiinhalt wird als Eingabe-Token abgerechnet, spart also nichts; bei PDFs kommen Seitenbilder hinzu. Dazu läge Inhalt beim Anbieter länger als nötig (Datenschutzregeln), die Files-API ist Beta, und es wäre Code je Anbieter. Hebel stattdessen: Prompt-Cache (statischer Teil zuerst, bereits so geordnet) und Verkleinerung des gemessenen Overheads. Der OpenAI-Batch ist bereits eine JSONL-Datei. Quellen: developers.openai.com/api/docs/guides/file-inputs, docs.anthropic.com/en/docs/build-with-claude/files.

## Grenzen
Nur Mock-Tests, kein echter Anbieterlauf. Fehlgeschlagene Läufe erreichen `ai_usage` nicht (nur das Agent-Protokoll). Kosten ohne Preisangabe bleiben unbekannt. Ein Limit je Komponente (Override) ist nicht gebaut.

## Tests
Runner: `usageDetail`, Batch-Wiederholung. Agent: Batch-Resubmit, `log-report` je Komponente. PHP: `AgentPushTest` (Speicherung, `tokenStats`). e2e: `tests/e2e/token-panel.mjs`.
