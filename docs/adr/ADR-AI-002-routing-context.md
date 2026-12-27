# ADR-AI-002 – Modell-Routing und Context Builder
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Routing aus einer konfigurierbaren Provider-Capability-Registry (keine festen Preise/Fähigkeiten im Code). Context Builder wählt Fakten mit Belegen, entfernt Redundanz, schätzt Tokens, beachtet Kontextlimit und Budget; strukturierte Daten werden nicht zu Fließtext aufgebläht.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).

## Umsetzung (Slice F)

Context Builder `agent/src/research/context.mjs` (Zeichenbudget, Tokenzahl nur Schaetzung). Nicht umgesetzt: modellbezogenes Routing (keine Preise/Modellstufen im Code; folgt mit der Capability-Registry in Slice G) und serverseitige Budget-Reservierung; es gelten weiter `maxCostEur`/`maxCostEurPerDay` am Agent.

## Ergänzung (2026-12-27): Kennungen und Quellenmischung
- Der Kontext nennt je Eintrag die CVE-Kennungen (aus `external_id`, Titel, Zusammenfassung) und markiert Einträge der Quelle `cisa-kev` als „aktiv ausgenutzt“; der Kopf zählt die erkannten Kennungen. Vorher fehlte `external_id` im Kontext, die KI sah die Kennungen der CISA-KEV- und MSRC-Einträge nie.
- `KnowledgeQuery::select` mischt die Quellen im Wechsel, damit eine große Quelle die übrigen nicht verdrängt.
- Tests: `agent/test/research.test.mjs`, `tests/Unit/KnowledgeSelectMixTest.php`.

## Ergänzung (2026-12-27): EPSS lesbar
Quelle `epss-top`: `published_at` aus `date`, Perzentil in `classification`; der Kontext zeigt „EPSS (Wahrscheinlichkeit der Ausnutzung in 30 Tagen): 97,3 %, Perzentil 99,8 %“. `cvelist-*`: `published_at` aus `dateUpdated`.
- Die Abfrage holt je Quelle die jüngsten Einträge (bis 30), nicht pauschal die jüngsten 100 des Catalogs; sonst verdrängte CERT-Bund (200 Einträge) KEV, MSRC und GitHub schon in der SQL-Abfrage (am Dev-Catalog: 0 statt 60 CVE-Nennungen im Kontext).
