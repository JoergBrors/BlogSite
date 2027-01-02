# Checkliste: Reenrichment-Lauf in DEV (GMM 600)

Nur DEV. Catalog `blogsite.german-moto-masters-600-v2`. Jeder Punkt hat einen Beleg (Wert oder Screenshot); ohne Beleg gilt er als **nicht geprüft**, nie als bestanden. Bezug: ADR-CATALOG-033 (Plan, Antrag, Freigabe), ADR-CATALOG-034 (PDF-Textqualität).

## 0. Voraussetzungen
- [ ] Server auf `main` ab `0444dec` (Cockpit: Wissensbestand, Reiter Dokumente, Spalte „Textqualität“ vorhanden; Catalog, Reiter Anreicherung, Block „Reenrichment-Stand“ vorhanden).
- [ ] Runtime „Testdocker“ läuft mit Image `blogsite-agent:dev-0444dec` (Datenvolumen `/data` unverändert). Beleg: Cockpit, Runtimes zeigt Version **0.2.10** und Build-Commit **0444dec…**. Bei 0.2.9 läuft der alte PDF-Adapter: ein Lauf beweist dann nichts zur PDF-Qualität.
- [ ] Aktive Catalog-Version notiert: ______ (Entwurf 5197 freigegeben).

## 1. Ausgangsstand (vor dem Lauf)
Catalog, Reiter Anreicherung, Block „Reenrichment-Stand“, oder MCP `enrichment_plan_read` (Scope `catalog:review`):
- [ ] Plan-Hash: ______________ (16 Zeichen)
- [ ] Urteil: CURRENT / **STALE** / NOT_APPLICABLE (erwartet STALE, solange Auswertungsstände fehlen)
- [ ] Ergebnisse ohne Nachweis: ____ von ____
- [ ] Aktuelle Fakten: ____ (Ziel: 46)
- [ ] Dokumente im Scope / außerhalb: ____ / ____ · eingeschränkte Textqualität: ____

## 2. Lauf beantragen und freigeben
- [ ] MCP `enrichment_run_propose`: `key`, `baseVersion` = aktive Version, `planHash` aus Schritt 1, `mode` `stale_only`, `limit` z. B. 100, `reason` (5–200 Zeichen). Antwort: `proposalId`, `status pending`. **Es läuft noch nichts.**
  (Mit persönlichem Token geht auch `enrichment_request_run` direkt, ohne Freigabe.)
- [ ] Cockpit, Anreicherung, Vorschläge: Antrag ansehen (Art `run`, Version, Plan-Hash, Modus), dann freigeben. Änderte sich der Catalog dazwischen, startet nichts; Antrag ablehnen und neu stellen.
- [ ] Lauf-ID notiert: ______________

## 3. Ergebnis des Laufs
MCP `enrichment_run_status` / `enrichment_run_report` (Scope `catalog:admin`, persönliches Token):
- [ ] Zustand `completed` (nicht `queued`, `failed`, `expired`)
- [ ] Zähler: `selected` ____ · `processed` ____ · `ok` ____ · `failed` ____ · `requests` ____ · `cacheHits` ____
- [ ] Nach Übertragung bestätigt: `stored` ____ · `docsPersisted` ____ · `docsPersistFailed` ____ (erwartet 0) · `factsInserted` ____ · `factsUpdated` ____
- [ ] `binding`: Antrags-ID, Version und Plan-Hash entsprechen dem Antrag.

## 4. Nachweise im regulären Speicher
- [ ] **Fakten:** Wissensbestand, Reiter Fakten: aktuelle Fakten ____ (Ziel 46, vollständige Feldwerte, keine Duplikate).
- [ ] **Dokumente:** Reiter Dokumente: Anzahl ____ (Ziel 11 laut Engineering-Referenz); nicht mehr zulässige alte Dokumente stehen als außerhalb des Scopes, sind aber **nicht gelöscht** (Historie).
- [ ] **Reglement 2027 (PDF):** Zeile notiert: Extraktion ____ · Index ____ · Textqualität ____ · Ursachen ____ · unzuverlässige Seiten ____ · Revision ____ · Adapterversion ____ (erwartet `2`).
  - Ziel: Textqualität **gut**. Bei „eingeschränkt“ oder „unzuverlässig“ ist der Befund selbst das Ergebnis (Ursache z. B. `cid_without_tounicode`); dann Dokument-ID und Ursache melden, nichts schönreden.
- [ ] Reglement-Warnung (Gültigkeit UNKNOWN, Frische WARN) ist weiter sichtbar, nicht stillschweigend „bestanden“.
- [ ] Reenrichment-Stand nach dem Lauf: Urteil ____ · Ergebnisse ohne Nachweis ____ (erwartet 0 für die verarbeiteten Paare).

## 5. Warm-Lauf und selektive Neuauswertung
- [ ] Zweiter Antrag `stale_only` unmittelbar danach: `selected` ≈ 0, wenige `requests`, Fakten weiter 46 (keine Duplikate), Dokumente unverändert.
- [ ] Optional: kleine Regeländerung im Catalog (neue Version), dann Plan lesen: nur die betroffene Regel erscheint als veraltet, nicht alle Paare.

## 6. Nicht Teil dieser Checkliste
Kein Produktiv-Catalog, keine Veröffentlichung von Artikeln, keine automatische Aktivierung, keine bezahlten KI-Aufrufe. Der Lauf ruft nur die freigegebenen GMM-Quellen des Catalogs mit den Limits der Link-Richtlinie ab.

## Rückmeldung
Schick die ausgefüllten Werte (Text oder Screenshots). Bewertet wird: **belegt**, **nicht belegt** oder **offen**; ein fehlender Wert zählt nie als bestanden.
