# ADR-CATALOG-033 – Reenrichment nach Aktivierung (Plan, Antrag, Freigabe)

Status: angenommen (DEV) · Bezug: ADR-CATALOG-031 (M2), ADR-CATALOG-024, ADR-CONNECT-022

## Kontext
Nach der Aktivierung eines Catalogs lagen Fakten und Dokumente nur im Engineering-Rollback-Sink. Die reguläre Datenbank hatte keine Fakten, alte Dokumente und keine nachgewiesenen Auswertungsstände (`evaluated_config_hash` leer). Reenrichment-Läufe waren nur mit dem persönlichen Admin-Token (`catalog:admin`) möglich; OAuth-Clients scheiterten mit SCOPE_MISSING.

## Entscheidung
1. **Plan lesen (`enrichment_plan_read`, Scope `catalog:review`)**: rein lesend, ohne Agent und ohne Abruf. Liefert aktive Version, `planHash` (Fingerabdruck aus Regeln, Link-Richtlinie und Faktenschemas), Ergebnisse mit/ohne Nachweis, Fakten, Dokumente innerhalb/außerhalb des Scopes, letzte Läufe, offene Anträge und ein Urteil `CURRENT | STALE | NOT_APPLICABLE` mit Gründen. **Fehlender Nachweis gilt als veraltet, nie als aktuell** (ADR-AI-004: Unbekanntes bleibt unbekannt). Adapterversionen sind nur am Agent bekannt und werden nicht geraten.
2. **Lauf beantragen (`enrichment_run_propose`, Scope `enrichment:propose`)**: bindet Catalog, aktive Version, `planHash`, Modus, Scope (strikte Muster), Limit (höchstens 500) und Begründung; idempotent über `idempotencyKey`; startet nichts. Der Antrag ist ein Eintrag in `enrichment_proposals` (Art `run`).
3. **Freigabe im Cockpit** (Recht `workload.manage`): `EnrichmentMaster::decide` prüft Version und `planHash` erneut. Hat sich der Catalog geändert, startet nichts. Erst dann beauftragt `EnrichmentRuns::request` den Lauf (Befehl `enrichment.run` am Agent); der Lauf trägt `proposal_id`, `catalog_version`, `plan_hash`.
4. **Kein neuer und kein erweiterter OAuth-Scope.** Administrative Läufe (`enrichment_request_run`) bleiben `catalog:admin` und nur mit persönlichem Token.
5. **Regulär persistieren**: der Lauf nutzt denselben Worker-Pfad wie der reguläre Betrieb (Ergebnisse über Outbox und Quittung, Dokumente, Fakten). Der Agent meldet seinen Lauf erst **nach** der Übertragung mit bestätigten Zählern (`stored`, `docsPersisted`, `docsPersistFailed`, `factsInserted`, `factsUpdated`).
6. **Scope-Abgleich ohne Löschen**: nach einem echten, abgeschlossenen Lauf markiert der Server Dokumente, die die aktuelle Link-Richtlinie nicht mehr zulässt, als `out_of_scope` (`technical_documents.scope_state`). Revisionen, Abschnitte und Fakten bleiben erhalten. Wieder zulässige Dokumente werden zurückgesetzt. Ein Plan (Dry Run) markiert nichts.
7. **Nach der Aktivierung** liefert `EngineeringActivator::approve` zusätzlich `reenrichment` (Urteil, `planHash`, Gründe je Catalog); das Cockpit weist bei `STALE` hin. Der Catalog-Reiter Anreicherung zeigt den Reenrichment-Stand (Zähler, Gründe, letzte Läufe).

## Migration
081 (additiv, idempotent): `enrichment_runs.proposal_id/catalog_version/plan_hash`, `technical_documents.scope_state/scope_checked_at`. Rollback: Spalten bleiben ungenutzt, alter Code ignoriert sie.

## Sicherheit
Antrag ändert und startet nichts; Freigabe nur durch Administratoren; Bindung an Version und Fingerabdruck verhindert Freigabe veralteter Anträge; kein Abruf durch den Server; keine Veröffentlichung, keine automatische Aktivierung.

## Grenzen
Die Bewertung „alle 11 Dokumente und 46 Fakten entsprechen der Engineering-Referenz“ ist erst mit einem Live-Lauf am Agent belegbar (nicht Teil dieses Stands; Tests sind synthetisch).
