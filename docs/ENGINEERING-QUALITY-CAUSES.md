# Engineering Quality Engine: Ursachen, Abbruchgründe, Berichte (P0-Bugfix)

Ergänzt ADR-CATALOG-030. Stand: lokal getestet mit synthetischen Fixtures, keine Live-Abrufe.

## Ursachenklassen je Befund (`cause`)
| Ursache | Bedeutung | Urteil |
|---|---|---|
| `config_mapping_missing` | Mapping der Quelle enthält das Feld nicht (z. B. `canonical_url`) – Konfiguration, kein Quelldatenfehler; behebbar per `set_mapping` (bestehendes Mapping wird ergänzt, nie ersetzt) | fail |
| `not_applicable_identifier_source` | Kennungsquelle (CVE/GHSA), die keine eigene URL liefert (NVD, CISA KEV, EPSS) | not_applicable |
| `fixture_missing` | Für die Quelle fehlt der Fixture-Eintrag: nicht geprüft, **kein** Netzwerk- oder Datenfehler | unknown |
| `source_data` | echte Datenqualität der Quelle | fail |
| `runtime` | Laufzeit-/Server-Replay-Stufe fehlgeschlagen (z. B. `persistence`, `enrichment_rejected`) | fail, Beleg mit Stufe, Quelle, Regel, Code, Ablehnungsgrund |

Jeder Befund trägt Beleg: Prüfung, Stufe, Feld, Messwert, Grenzwert, Fehlercode (bereinigt).

## Abbruchgründe (`stopReason`)
`quality_reached`, `no_applicable_fix` (weitere Iterationen brächten nichts), `max_iterations`, `no_usable_source`, `invalid_draft`, `budget_exhausted`, `cancelled_by_owner`, `paused`, `internal_error`.
Quellen werden einzeln bewertet (`sourceSummary`); eine fehlerhafte Quelle blockiert die Bewertung der anderen nicht.

## Berichte und Schritte
- Agent sendet das Schrittprotokoll (Heartbeat und `finish`); der Server speichert es in `eng_steps` (Ersetzungssemantik, max. 200, nur bekannte Schritte).
- Berichtsupload wird geprüft und einmal wiederholt; Fehlschläge stehen im Abschlussbefund.
- Bei `failed`/`exhausted`/`cancelled` ergänzt der Server fehlende Dry-Run-/Quality-Berichte als Platzhalter (`unknown`, Herkunft `server`, simuliert) – nie `pass`.
- Server-Replay liefert bis zu 20 Ablehnungsgründe je Datensatz (`rejectedItems`).
- Bereitschaft: `technicalQuality` (fail/unknown/pass) und `criticalFindings` getrennt vom Freigabestatus.

## Nicht bestätigt
Der genaue serverseitige Ablehnungsgrund des einen abgelehnten Enrichments im Lauf CXDXBZ… ist unbekannt (Agent verwarf ihn; vermutlich `record_not_found`/`rule_unknown`). Live-Tests wurden nicht durchgeführt.
