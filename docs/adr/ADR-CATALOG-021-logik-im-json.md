# ADR-CATALOG-021 – Catalog-Logik steht im JSON, nicht im Code

Status: angenommen · Ergänzt ADR-CATALOG-016, -019, -020

## Kontext
Der Security-Radar-Catalog enthielt Sonderfälle im Code: Quellenkennungen `cisa-kev` und `epss-top` (Kennzeichen „CISA KEV“, EPSS-Prozentdarstellung) im Kontext-Builder sowie die feste Kennung „CVE“ bei der Anreicherung. Andere Catalogs hätten das nicht nutzen können.

## Entscheidung
1. **`source.display`** (reine Daten, im Catalog-JSON): `badge` (Kennzeichen am Titel), `summary` (Vorlage mit festen Platzhaltern `{summary}`, `{summary:percent}`, `{classification}`, `{classification:percent}`, `{attr:<name>}`), `hideClassification`. Der Server prüft streng (Länge, Zeichen, nur bekannte Platzhalter) und legt die Regeln beim Auswählen an jeden Eintrag; der Kontext-Builder am Agent kennt keine Quellenkennungen mehr.
2. **Anreicherung nach Kennungstyp der Catalog-Lookups:** `KnowledgeQuery::select` sucht nur Kennungen der Typen, für die der Catalog eine aktive Lookup-Quelle hat (`cve`, `ghsa`), nicht fest „CVE“.
3. **Quellenhinweise** (`attribution`, `terms_url`, ADR-CATALOG-020) stammen ebenfalls aus dem JSON.
4. **Übersicht:** `docs/CATALOG-LOOKUPS.md` wird aus den Catalog-JSONs erzeugt (Lookups, Limits, Kennzahlen, Schlüssel, Darstellung, Link-Richtlinien); nichts davon wird von Hand gepflegt.

5. **Priorität und Abbruch bei Fund** (`lookup.priority` 1–100, Standard 50, kleinere Zahl zuerst; `lookup.stopIfFound`): Der Agent führt die Lookups eines Catalogs nach Priorität aus. Ist eine Kennung bei einer Quelle mit `stopIfFound` gefunden (Datensatz vorhanden, im Zwischenspeicher als Erfolg), fragen spätere Quellen desselben Kennungstyps sie nicht mehr ab. Beispiel Security Radar: MSRC (Priorität 30, Stopp bei Fund) – für Microsoft-CVEs entfallen Red Hat und Ubuntu. Nicht gefundene Kennungen laufen weiter durch alle Quellen.

## Was bewusst im Code bleibt (Plattform-Vokabular und Sicherheit)
- Kennungstypen und ihre Muster (`cve`, `ghsa`; `KEY_TYPES`/`KEY_PATTERNS`), Zielfelder der Zuordnung, Platzhalter von `display`: festes, geprüftes Vokabular. Neue Typen brauchen eine Code-Änderung samt Test.
- Zuordnung Host → Schlüsselvariable (`hostauth.mjs`): Sicherheitsgrenze, darf nie ein Catalog bestimmen.
- Allgemeine CVE-Erkennung im Berichtskopf („erkannte CVE-Kennungen“, `cvesOf`).
- SSRF-, Größen- und Ratenlimits.

## Folgen
Andere Catalogs (z. B. Azure-Lifecycle, Apple-Releases) können Kennzeichen und Zahlenformate selbst im JSON festlegen; die Beispiele stehen im Security-Radar-Template. Hilfe/Exports (`ComponentTemplate::help`) beschreiben die Felder.

## Tests
`CatalogTest::testDisplayRulesComeFromCatalogJsonAndKeyTypesFromLookupSources`, `agent/test/research.test.mjs` (Kennzeichen und EPSS aus `display`).
