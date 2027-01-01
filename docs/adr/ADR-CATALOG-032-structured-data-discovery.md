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
