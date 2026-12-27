# ADR-AI-003 – Batch Processing
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Batch nur, wenn der Provider es laut aktueller offizieller Dokumentation und Registry unterstützt; sonst lokaler Queue-Fallback, ausdrücklich ohne Preisnachlass gekennzeichnet. Evidence-Snapshot vor dem Batch; persistente Provider-Batch-IDs, Korrelations-IDs, Idempotenz und Reconciliation – ein Neustart erzeugt nie einen zweiten kostenpflichtigen Batch. Kein automatischer Live-Fallback gegen Budget/Policy.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).

## Umsetzung (Slice G)

Implementiert und mit Mock-Provider getestet: Capability-Registry `agent/src/batch/capabilities.mjs` (echte Provider = `unsupported`, da die aktuelle offizielle Doku in dieser Version nicht geprueft wurde), Ausfuehrungsentscheidung (`batch_only` ohne Unterstuetzung = Fehler `batch_unsupported`, kein stiller Live-Fallback; `batch_preferred`/`adaptive` fallen auf Live innerhalb der Kostengrenzen zurueck), `BatchManager` (SQLite-Tabelle `batches`, Idempotenzschluessel, Evidence-Snapshot, persistente Provider-ID, Zustandsfolge, Reconciliation). NICHT umgesetzt: Anbindung eines echten Provider-Batch-Adapters und lokaler Queue-Fallback; ohne geprueften Provider gibt es keinen Batch-Preisnachlass. Tests: `agent/test/batch.test.mjs`.

## Ergänzung (Bedienung)

„Ausschließlich Batch“ wird in Assistent und Speicherprüfung für Anbieter ohne geprüfte Batch-Unterstützung abgelehnt (`ResearchProfile::BATCH_PROVIDERS`, spiegelt die Capability-Registry des Agents). Der Fehlercode `batch_unsupported` erscheint im Verlauf als Klartext mit Handlungshinweis (`Hints`). Test: `ConfigServiceTest::testBatchOnlyIsRejectedForProvidersWithoutVerifiedBatch`.

## Ergänzung (2026-12-27)
Batch für `openai` (Responses API) ist mit ADR-AI-006 freigeschaltet; die übrigen echten Anbieter bleiben ungeprüft.
