# ADR-CATALOG-029 – Enrichment Ende-zu-Ende: Identität, Queue, Ergebniserhalt

Status: umgesetzt auf Branch `feature/enrichment-e2e` (Stand 2026-12-30), **nicht deployt**; Agent-Anteil wirkt erst mit Agent 0.2.7 · ergänzt ADR-CATALOG-017/024, ADR-AGENT-005

## Problem
Befunde im Bestand: HTTP 304 oder ein Fehler ersetzte die Datenbasis am Agent; ein Neustart verlor sie; der Server löste Enrichment-Ergebnisse nur über `external_id` auf (gleiche Kennung in mehreren Quellen kollidierte); ein späteres Fehlerergebnis überschrieb den letzten Erfolg; `stored/rejected` wurden am Agent nicht ausgewertet.

## Entscheidung
- **Identität** eines Datensatzes ist `catalog + source + external_id` (Agent: `recordKey = source|external_id`). Ohne `source` (alter Agent) nimmt der Server nur eindeutige Treffer an, sonst Ablehnung `ambiguous`.
- **Lokale Datenbasis** je Quelle in einer eigenen SQLite-Datei `catalogs-local.db` im Datenverzeichnis des Agents (nicht in `agent.db`, damit Sicherung/Migration der Agent-DB unberührt bleiben; `PRAGMA user_version`-Migration mit Sicherung, 0600). 304 und Fehler ersetzen sie nie; Definitionswechsel (Hash) verwirft sie. Private Catalogs bleiben ausschließlich lokal und werden nie hochgeladen (ADR-AGENT-005 #9 betrifft Ergebnisse von Läufen; die lokale Datenbasis enthält öffentliche Quellendaten bzw. private Daten ausschließlich auf dem Betreiber-Host, ohne Zugangsdaten).
- **Persistente Queue und Ausgang** (`enrich_queue`, `enrich_outbox`): Zustände, Backoff, Wiederaufnahme von `running` nach Neustart, faire Auswahl, Obergrenze `MAX_DUE_RECORDS`. Nur öffentliche Catalogs haben einen Ausgang; verzögert/übersprungen bleibt lokal.
- **Ergebniserhalt**: der letzte `ok` wird nie von `failed/skipped/deferred` ersetzt (nur `attempt_*`, `attempts`); `withdrawn` ist ausdrücklich. Identifier/Referenzen tragen die Herkunftsregel (mehrere Regeln, Löschen nur je Regel). Kanonischer Inhalts-Hash (ohne Zeitstempel) ⇒ `catalog_records.enrichment_hash/enriched_at` ändern sich nur bei echter Änderung; kurzer Verlauf (`catalog_enrichment_history`, 90 Tage).
- **Quittung**: Antwort `{stored, rejected, reasons, acks[{k,s,r}]}`; der Agent entfernt nur bestätigte Ergebnisse, klassifiziert Ablehnungen (dauerhaft ⇒ verwerfen, vorübergehend ⇒ Wiederholung), Ablauf nach 7 Tagen. Alte Server ohne `acks` bleiben kompatibel (Zähler-Fallback).
- **Rollout**: Server zuerst (Migration 063 additiv, `App::autoMigrate`), danach Agent 0.2.7. Alter Agent + neuer Server: Adapter, Mehrdeutigkeit sichtbar. Rollback: Spalten bleiben ungenutzt; lokale Agent-Tabellen sind additiv.
- Unverändert bindend: Allowlist/SSRF-Prüfung (ADR-CATALOG-024), Agenten veröffentlichen nie.

## Folgen / Grenzen
Nur mit synthetischen Daten und Mock-Providern getestet (`tests/Unit/EnrichmentE2ETest.php`, `agent/test/enrich-e2e.test.mjs`); keine produktiven Catalogs, Provider oder Modelle geprüft.
