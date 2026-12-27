# ADR-CATALOG-016: Lookup-Quellen (Anreicherung per Kennung), Verweise und Vorschau

Status: angenommen (2026-12-27) · ergänzt ADR-CATALOG-003/004/011/015 · Stufe: implementiert; Abruf-Prüfung der Vorlagen mit echten öffentlichen GET-Abrufen, Agent- und Server-Logik nur mit simulierten Antworten getestet, Oberfläche per Render-Prüfung (kein Browser)

## Problem
Listenquellen liefern Titel und Datum, aber oft keine Kennzahlen. Die KI-Berichte zeigten „Unbekannt“ für CVSS/EPSS/KEV. Eine Einzelabfrage je Kennung (z. B. CVE-2027-20601) war im Catalog nicht beschreibbar.

## Entscheidung
- **Lookup-Quelle** (`source.lookup`, Typ `json`): reine Daten, kein Code. Felder: `keyType` (fester Kennungstyp `cve` oder `ghsa`, **kein** freier regulärer Ausdruck), `batch` (1–50 Kennungen je Abruf), `maxPerRun` (1–100), `minIntervalMs` (0–60000), `cacheDays` (1–30), optional `sample` (Beispielkennung für Prüfung und Vorschau).
- **Adresse:** https, genau ein Platzhalter `{key}` im Pfad oder in der Abfrage, nie im Hostnamen; `{key}` ist die einzige Variable. Der Agent ersetzt ihn nur durch eine Kennung, die exakt zum Typ passt (`encodeURIComponent`, Mehrfachkennungen mit Komma). Normale Quellen dürfen keinen Platzhalter enthalten. Abruf über das SSRF-geschützte Gateway wie jede Quelle.
- **Ablauf am Agent** (`agent/src/catalog/lookup.mjs`, `worker.mjs`): Nach den Listenquellen eines Catalogs werden Kennungen aus `external_id`, Titel, Zusammenfassung und Kennzahlen der Datensätze gesammelt (neueste zuerst), je Lauf höchstens `maxPerRun` abgerufen, mit Pause zwischen den Abrufen. Zwischenspeicher je Kennung: Erfolge `cacheDays`, Fehlschläge einen Tag; bei Limit (HTTP 429/403) bricht der Lauf ab. Antworten mit einem Einzelobjekt zählen als ein Eintrag. Die Datensätze werden mit `classification: lookup` über den bestehenden Weg hochgeladen (nur öffentliche Catalogs).
- **Kennzahlen und Verweise:** neue Zielfelder der Feldzuordnung: `attr:<name>` (bis zu 8 Kennzahlen je Datensatz, z. B. `attr:cvss`, `attr:epss`; gespeichert in `attributes`) und `references` (Pfad der Form `liste[].feld` → `evidence`, nur https, bis 10). Regel `detectLinks: true` erkennt zusätzlich https-Adressen im Text der Zusammenfassung. Gefundene Adressen sind **Deep-Link-Kandidaten**: abgerufen werden sie weiterhin nur, wenn die Link-Richtlinie des Catalogs (ADR-CATALOG-015) den Host ausdrücklich freigibt.
- **Auswahl für Recherchen:** `KnowledgeQuery::select` nimmt Lookup-Datensätze nicht als eigene Einträge, sondern ordnet sie über die Kennung dem Haupteintrag zu (`enrich`); der Kontext zeigt „Anreicherung: CVE-… nvd-detail: cvss=9.8, severity=CRITICAL | … epss-lookup: epss=… – Beschreibung“. Haupteinträge zeigen ihre eigenen Kennzahlen.
- **Vorschau und Fehlersuche** (Reiter Regeln): Testkennung eingeben, der Agent ruft die Quelle einmalig auf und meldet die **abgerufene Adresse**, Antwortzeit, Fehlercode mit Hinweistext (`invalid_key`, `http_404`, `empty`, `schema`, `rate_limited` …), übernommene Einträge, Kennzahlen und erkannte Verweise. „Felder erkennen“ liefert die Feldpfade der Antwort. Der Health-Check prüft Lookup-Quellen mit der Beispielkennung. Nichts wird gespeichert oder hochgeladen.
- **Vorlagen** (Security Radar, jeweils mit echtem GET geprüft): `nvd-detail` (CVSS, Schweregrad, Vektor, CWE, Verweise), `epss-lookup` (50 Kennungen je Abruf), `cveorg-record` (offizielle Beschreibung, Produkte, Verweise), `redhat-cve`, `ubuntu-cve`, `msrc-cve` (ausgenutzt?, Einstufung, CVSS). NVD ohne Schlüssel: etwa 5 Abrufe je 30 Sekunden → Pause 7 s, höchstens 10 je Lauf. Ein API-Schlüssel wäre ein Geheimnis und gehört nie in den Catalog.

## Bedarfsprüfung der übrigen Catalogs
| Catalog | Bedarf | Befund |
|---|---|---|
| Security Radar | hoch | umgesetzt (CVE); GitHub-Advisories liefern jetzt `attr:cve`, damit auch sie angereichert werden |
| Security Community | mittel | Meldungen nennen CVE im Text → werden über die Kennungs-Suche miterfasst |
| CERT-Bund (in Security Radar) | mittel | Feed ohne CVE; Deep Link auf die Meldungsseite mit Link-Richtlinie (Host `wid.cert-bund.de`) liefert CVE-Fakten |
| Microsoft 365 / Azure | gering | Meldungen ohne Kennzahlen; Deep Links reichen |
| Apple, AI, Tech-Communities, Compliance | kein | Texte statt Kennungen; Deep Links genügen |
| weitere Kennungstypen (CWE, MC-Nummern, USN) | später | `keyType` ist erweiterbar (neues festes Muster am Agent und im Schema) |

## Sicherheit
Keine frei wählbaren Ausdrücke, keine Skripte, Platzhalter nur als Kennung mit Typprüfung, SSRF-Gateway und Host-Prüfung bei Weiterleitungen, Limits je Lauf, Antwortgröße begrenzt, Inhalte bleiben unvertrauenswürdige Daten.

## Tests
`agent/test/lookup.test.mjs` (Kennungen, Adresse, Pausen/Obergrenze/Zwischenspeicher, Batch, Verweise, Vorschau, Health-Check, Worker), `agent/test/research.test.mjs` (Kontext), `tests/Unit/CatalogTest.php` (Schema streng, Anreicherung in der Auswahl, Testkennung in der Probe, Vorlagen gültig). Offen: Test mit der Oberfläche im Browser, Lookup-Quellen mit Anmeldung.
