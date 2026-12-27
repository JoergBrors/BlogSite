# ADR-AI-006: OpenAI-Batch auf Basis der Responses API

Status: angenommen (2026-12-27) · ergänzt ADR-AI-003 · Stufe: implementiert, nur mit simulierten Antworten getestet (kein echter OpenAI-Aufruf)

## Entscheidung
- **Provider** `agent/src/batch/openai.mjs`: nur `fetch`, kein SDK. Ablauf nach OpenAI-Dokumentation: JSONL-Zeile `{custom_id, method:"POST", url:"/v1/responses", body}` → `POST /v1/files` (purpose `batch`) → `POST /v1/batches` (`endpoint:/v1/responses`, `completion_window:24h`) → `GET /v1/batches/{id}` → Ergebnis aus `output_file_id`. Der Anfragekörper ist derselbe wie live (`store:false`).
- **Capability:** `openai` gilt als Batch-fähig; andere echte Anbieter weiterhin nicht. Der Server spiegelt das (`ResearchProfile::BATCH_PROVIDERS`).
- **Ablauf je Lauf** (`agent/src/batch/exchange.mjs`): Idempotenzschlüssel `<Komponente>:<run_key>`. Erster Aufruf reicht ein und wirft `batch_pending`; jeder weitere fragt ab. Der Scheduler plant den Lauf neu (`retry_wait`), **ohne einen Versuch zu verbrauchen** (erste Stunde alle 5 Minuten, danach alle 20). Nach einem Agent-Neustart wird über die Tabelle `batches` weitergemacht; es wird nie doppelt eingereicht.
- **Ausschlüsse:** KI-Websuche und eigene Gateways (Chat-Format) laufen nicht im Batch. `batch_preferred/adaptive` fallen dann auf live zurück, `batch_only` meldet `batch_unsupported`; `batch_only` zusammen mit Websuche wird bereits beim Speichern abgelehnt.
- **Fehler:** kurzzeitiger Fehler vor dem Einreichen → Batch verworfen, Lauf wiederholbar; abgelehnt/fehlgeschlagen/abgelaufen → fester Fehlercode mit Hinweis `batch_failed`/`batch_expired`.
- **Kosten:** Preise aus der Konfiguration × Faktor 0,5 (laut OpenAI-Dokumentation 50 % Rabatt); fehlen Preise oder Token, bleiben die Kosten unbekannt (nie 0).
- **Datenschutz:** Schlüssel nur aus Providerprofil/Umgebung, nie gespeichert oder protokolliert; `batches.snapshot` enthält nur Modellname und Zeit; Ergebnistext liegt nur in der lokalen Agent-Datenbank.

## Tests
`agent/test/batch-openai.test.mjs` (Einreichen, Abfrage, Neustart, Adapter, Fehlerfälle), `agent/test/batch.test.mjs`, `tests/Unit/ConfigServiceTest.php`. Ein echter OpenAI-Batch wurde nicht ausgeführt.
