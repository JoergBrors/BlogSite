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

## Nachtrag: Document Classification Regression
- **Diagnose je Dokument** (Gate `documents_classified`): fehlende Felder (docType/class/season), Konflikte (mehrere Jahre/Klassen, Eltern-Abweichung), verwendete Quelle je Feld (url, title, heading, caption, text, parent) und ignorierte Angaben (Upload-Ordner, Kurzjahr außerhalb des Bereichs). Das Gate bleibt FAIL, solange Pflichtfelder fehlen.
- **Quellen:** `classify.from` (Priorität für Typ/Klasse: die erste Quelle mit Treffer entscheidet), `classify.seasonFrom` (Saison: alle Jahresangaben der gewählten Quellen; mehrere verschiedene ⇒ Saison unbekannt + Konflikt), neue Quelle `text` (PDF-/Seitentext, erste 4000 Zeichen).
- **Zweistellige Jahre:** `classify.shortYears {century, min, max}` (nur mit `season`, Spanne ≤ 20 Jahre, nur Textquellen, gültiges Datum tt.mm.jj). Ohne Konfiguration nie geraten.
- **Eltern-Übernahme:** `classify.inherit` übernimmt Felder nur von einem im selben Lauf vorliegenden, über `parentUrl` eindeutig verknüpften Dokument; abweichende eigene Werte bleiben (`parent_conflict`). Im Worker (Einzelablage je Dokument) gilt die Übernahme nicht; dort zählen die eigenen Signale.
- **Datumsarten:** Veröffentlichungs- und Upload-Datum sind nie Saison; die Saison stammt nur aus den konfigurierten Quellen, die Gültigkeit ist ein eigenes Konzept.
- **Anforderungen je Dokumenttyp:** `classify.requirements[docType] {require, notApplicable{feld: Begründung 8–160 Zeichen}, seasonMode required|not_applicable|cross_season|unknown_validity}`. Bei `unknown_validity` (z. B. Reglement) wird keine Saison erfunden; das Gate `documents_validity_known` bleibt UNKNOWN und zählt nie als PASS; die Reglement-Freshness-Warnung bleibt bestehen.
- Gleiche Schlüssel-Konstanten für Validator und Schema-Verzeichnis (Drift-Test); `agent/src/catalog/structured-schemas.json` neu erzeugt.
- **Nicht nachgewiesen:** tatsächliche Texte der drei GMM-Dokumente (Tests mit synthetischen Fixtures); Live-Lauf in DEV steht aus. Eine Anzeige der Klassifizierungsdiagnose in der Catalog-UI ist nicht umgesetzt; die UI erhält die neuen Felder beim Speichern der Link-Richtlinie.

## Nachtrag: Classification Precedence & Evidence
- **Rangfolge statt Vereinigung:** Je Feld werden alle Kandidaten (Wert, Quelle, Rang, Kontext) erfasst; die Rangfolge entscheidet. Rang −2 `classify.urlRules` (exakte Pfade vor Präfix, längerer Präfix zuerst), Rang −1 `seasonPattern` (nur Adresspfad), danach die Gruppen aus `from` (Typ/Klasse) bzw. `seasonFrom` (Saison). Verschachtelte Listen bilden einen gemeinsamen Rang. Die erste Gruppe mit Treffer entscheidet; niedrigere Gruppen bestätigen (`confirmed`) oder werden mit Begründung verworfen (`overruled`) und überstimmen nie.
- **Echte Konflikte bleiben:** Verschiedene Werte im GLEICHEN Rang ⇒ Feld unbekannt, Konflikt `equal_rank`, Gate `documents_classified` FAIL. Dokumenttyp: vorher `docTypePriority` (deterministisch, höchste Priorität zuerst), Klasse: `multiClass`; ohne beides wird nie geraten.
- **Saisonquellen:** url, title, heading, caption, parent (belegtes Eltern-Dokument, schlägt Fließtext, nie Titel/Adresse), textPattern (`seasonTextPattern`), text. Die Adresse ist autoritativ; Upload-Ordner sind nie Saison.
- **Kontext von Jahreszahlen** (`classify.textContext`): Schlüsselwörter im eigenen Satz vor dem Jahr (Fenster 10–80 Zeichen; Jahreslisten erben den Kontext ihres Kopfes) stufen es als historisch, Veröffentlichung oder Gültigkeit ein ⇒ nie Saison, als ignorierter Kandidat mit Begründung ausgewiesen.
- **Engine ohne Fachlogik:** Die Engine enthält keine GMM-spezifischen Begriffe (Test `P12`); alle Regeln stehen im Catalog.
- **Evidence:** Der Dry-Run-Bericht trägt `metrics.evidence.classification` (je Dokument ausgewählter Wert, alle Kandidaten, Konflikte, ignorierte Angaben, Pflicht/nicht anwendbar mit Begründung, auch bei Erfolg) und `factSamples` (bis zu 3 Fakten je Typ mit vollständigen Feldwerten und Provenance). Abruf seitenweise über das MCP-Werkzeug `engineering_evidence` (`section=classification|facts`, `offset/limit ≤ 20`, Filter `url`, `status`). Ganze Objekte je Seite; zu große Einträge werden durch eine gültige Zusammenfassung ersetzt.
- **Keine Kürzung mitten im JSON:** Belege in Befunden werden als gültiges JSON gespeichert (höchstens 1500 Bytes je Beleg, sonst strukturierte Zusammenfassung `_truncated` mit Schlüsselliste und Hinweis). `quality_report_get` liefert die große Evidence nicht mehr mit, sondern nur `evidenceAvailable`.
- **Nicht nachgewiesen:** tatsächliche Seiten/Texte der GMM-Dokumente; Live-Lauf in DEV steht aus. Die Catalog-UI zeigt die Evidence nicht an (nur Abruf über MCP); sie erhält die neuen Felder beim Speichern der Link-Richtlinie.
