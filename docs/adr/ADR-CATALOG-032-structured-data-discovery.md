# ADR-CATALOG-032 – Capability Discovery für strukturierte Daten

Status: angenommen (nur DEV, keine Aktivierung, keine PROD-Änderung)

## Entscheidung
- `catalog_capabilities` (`detail=full` oder `section=structured_data`) liefert JSON-Schemas und gültige minimale/vollständige Beispiele für factSchemas, HTML-/PDF-Tabellenextraktion, Selektor, Spaltenmapping, linkPolicy (inkl. `classify`, `prefer`), `expectations`, Quell-/Fakten-Freshness, Datentypen, Normalisierung und Provenance.
- Die Schemas werden aus denselben Schlüssel-Konstanten erzeugt, die die Validatoren (`FactSchemas`, `CatalogSchema`) verwenden (`StructuredDataSchemas`). Ein Drift-Test erzwingt Übereinstimmung; alle Beispiele laufen durch die echten Validatoren.
- Nicht unterstützte Schlüssel werden auf jeder Ebene ausdrücklich abgelehnt (Catalog, factSchema, Feld, extract, select, Spalte, validity, freshness, linkPolicy, prefer, classify, expectations). Nichts wird still ignoriert.
- `application/pdf` ist über `CatalogSchema::LINK_CONTENT_TYPES` als Deep-Link-Content-Type ausgewiesen, getrennt von den Anreicherungs-Content-Types.
- `expectations` (erwartete Faktenzahlen je Typ, Dokumentabdeckung je Klasse/DocType/Content-Type/Saison) werden als Quality Gates `expectations_facts`/`expectations_documents` ausgewertet; ohne Ausführungsnachweis `unknown`, nie PASS.
- Die Catalog-UI überschreibt bei der Link-Richtlinie nur ihre eigenen Felder; `prefer`, `classify` und Budgets bleiben erhalten.
- `agent/src/catalog/structured-schemas.json` wird mit `php tools/export-structured-schemas.php` erzeugt; ein Test prüft die Aktualität.

## Tests
`tests/Unit/StructuredDataSchemasTest.php`, `agent/test/expectations.test.mjs`, GMM-Referenz-Catalog in `DocumentRegressionTest`/`GmmComponentTemplateTest`/`gmm-regression.test.mjs`.

## Einschränkungen
Keine Live-Abrufe der GMM-Seiten; PDF-Tabellen best effort. Laufzeitprüfung „unsupported config“ im Agent nutzt die JSON nur für Content-Types; die strikte Ablehnung erfolgt serverseitig beim Validieren/Import.

## Nachtrag: Structured Data Regression (P0/P1)
- **Spaltenmapping:** `position` (ab 1, nach Auflösung von colspan/rowspan), `join` + `separator` (Mehrspalten-Zusammenführung in ein string-Feld), `transform` (trim, collapse_space, lower, upper, replace, strip_prefix, strip_suffix, extract; feste Reihenfolge, kein Code, Muster ≤ 80 Zeichen). Leere Kopfzellen („#“) passen nie auf Namen; dafür gibt es `position`.
- **Selektor-Alternativen:** `headerHasAny`, `headingAny`, `minColumns` neben `headerHas` (alle) und `heading`.
- **Feldfehler:** verworfene Zeilen tragen `fields[{field, code, expected, sample}]` (Beispielwert ≤ 40 Zeichen); das Gate `facts_rows_valid` weist Feldfehler-Zähler und bis zu 10 Stichproben aus.
- **Dokumente:** Medien und fremde Dateitypen (Bilder, Video, Archive, Skripte, Office) werden vor dem HTTP-Abruf mit `media_excluded` ausgeschlossen (PHP `LinkPolicy::MEDIA_EXTENSIONS` = Agent, Paritätstest); PDF nur bei erlaubtem Typ. `classify.from` (url, title, heading, caption), `classify.multiClass` (klassenübergreifend), Saison nur bei eindeutigem Jahr (Upload-Ordner zählen nie, mehrere Jahre ⇒ unbekannt) oder per `seasonPattern`.
- **Report:** Gates `runtime_compatible` (Agent-Version gegen die von der Discovery geforderte Mindestversion; Build-Commit oder „unbekannt“) und `lifecycle_hashes` (Link-Richtlinien-Hash, Faktenschema-Hash, Adapter-Versionen); Expectations geben alle Einzelwerte aus.
- **Runtime:** Agent 0.2.9; Build-Commit über `--build-arg BUILD_COMMIT=$(git rev-parse HEAD)` bzw. `AGENT_BUILD_COMMIT`. Ohne Angabe bleibt er ausdrücklich unbekannt.
- Die GMM-Referenz nutzt Positionen 1–6 und Join für den vollständigen Fahrernamen; die Expectations (36/10, PDF ≥ 1) wurden nicht reduziert.
- Nicht nachgewiesen: Live-Abruf der GMM-Seiten und die tatsächlich eingesetzte Runtime (0.2.9 muss noch bereitgestellt werden).
