# Deep-Link-Pipeline: Ursachen, Fix und Nachweis (P0, GMM 600)

Stand 2027-01-01. Grundlage ist die Code-Analyse; die beiden Läufe (DEV `1E5MMYJW…`, PROD `JMW09FTC…`) konnte ich nicht einsehen. Ein Live-Dry-Run wurde **nicht** ausgeführt.

## Befund (im Code bestätigt)
1. **Engineering-Dry-Run hatte keine Deep-Link-Stufe.** `linkPolicy` kam zwar mit dem Entwurf am Agent an (`def.linkPolicy`), wurde aber nur vom produktiven `CatalogWorker` gelesen. Ein Dry-Run rief nie `fetchReference` auf; es gab keine Stufe, keine Metrik und kein Quality-Gate. Darum: 7 Datensätze, 7 Enrichment-Requests, Quality PASS, aber null Dokumentnachweis.
2. **Referenzen der Anreicherung erreichten die Deep-Link-Pipeline nie.** Der Worker nahm nur `canonical_url` und `evidence` des Datensatzes; die per `references=true` extrahierten Links blieben in der Anreicherung.
3. **Kandidatenwahl falsch herum.** `slice(0, maxLinks)` lief vor der Host-/Pfadprüfung; unzulässige Links (Seitenrahmen, fremde Hosts) verbrauchten die Grenze, zulässige blieben übrig.
4. **Cache ohne Konfigurationsbezug.** Abrufstatus je URL (7 Tage OK, 1 Tag Fehler) galt unabhängig von der Link-Richtlinie; eine geänderte Richtlinie rief nichts neu ab.
5. **Kein Replay/MCP-Nachweis für Dokumente.** Der isolierte Server-Replay kannte nur Datensätze und Anreicherung.
6. **Zwei Prüfregeln.** Server (`op document`) und Agent prüften Host/Pfad getrennt implementiert.

## Änderungen
- `agent/src/catalog/deeplink.mjs`: `normalizeLink` (https, ohne Fragment/Tracking), `policyCheck` (Host exakt, Pfad als Präfix; SSRF-Regeln unverändert), `selectLinks` (erst filtern, dann `maxLinks`), `linkPolicyHash`; `fetchReference` reicht `observe`/`gate` durch (Budget und Transportmetriken des Dry-Runs) und meldet `fixture_missing`.
- **Dry-Run-Stufe `deeplinks`** (nach `enrichment`): Kandidaten aus `canonical_url`, Belegen **und** extrahierten Referenzen; Budget `maxDocs=20` und Request-Limit. Metriken: Kandidaten, zulässig, angefordert, ok, fehlgeschlagen je Code, übersprungen je Grund, Bytes, je Dokument (URL, Code, Typ, Bytes, ms, Hash, Abschnitte, aus Referenz ja/nein), Cache (im Dry-Run leer). Ohne zulässigen Link oder ohne ein abgerufenes Dokument: `failed`.
- **Server-Replay** (`EngineeringReplay::documents`): gleiche Richtlinienprüfung (`LinkPolicy::check`, auch für `op document`), Speicherung (`storeDocument`), Wissenslücken für Fehler, Abruf über das echte MCP-Werkzeug `knowledge_get_document`, alles im Rollback.
- **Quality-Gate `deeplink_documents`** (kritisch): pass nur mit abgerufenen, gespeicherten und über MCP lesbaren Dokumenten; ohne Replay `unknown`; Richtlinie aktiv ohne belegtes Dokument `fail`; Richtlinie aus: `not_applicable`.
- **Worker:** Referenzen der Anreicherung werden Kandidaten (bis 500 Datensätze × 10 Referenzen im Zustand), Abrufstatus trägt den Richtlinien-Hash (Änderung ⇒ Neuabruf), Messwerte in `out.deeplinks`.

## Grenzen (ehrlich)
- Die **Volltextsuche** (`knowledge_search_documents`) ist im zurückgerollten Replay nicht belegbar (InnoDB-FULLTEXT sieht nur festgeschriebene Zeilen). Ausgewiesen als `not_verifiable_in_rollback`; belegt sind gespeicherte Abschnitte und `knowledge_get_document`.
- Reenrichment bei geänderter Anreicherungskonfiguration: unverändert über den bestehenden Konfigurationshash je Regel.
- Pfadpräfix bleibt strikt (`/docs` trifft nicht `/docs-alt`-Varianten ohne eigenen Eintrag; keine Ausweitung der Allowlist).
- PDF und andere Typen bleiben nicht unterstützt.

## Tests (ohne KI, ohne Netz)
`agent/test/deeplink-pipeline.test.mjs` (GMM-Muster: Normalisierung, Richtlinie, Kandidatenwahl, Hash, Dry-Run-Stufe, Gate, SSRF, Worker mit Referenzen, Cache-Invalidierung), `EngineeringReplayTest` (Dokumente, Rollback, Richtlinie), `LinkPolicyTest`. **Nicht ausgeführt:** Live-Dry-Run GMM 600 (DEV/PROD), echter MCP-Abruf gegen Produktionsdaten. Kein PASS für Deep-Link-Funktionsprüfungen ohne diesen Ausführungsnachweis.

## Erweiterungen (ADR-CATALOG-031, M3)
Alle neuen Felder sind optional; alte Richtlinien bleiben gültig und behalten ihren Richtlinien-Hash (keine Invalidierung gespeicherter Abrufe).

| Feld | Bedeutung |
|---|---|
| `exactPaths` | Exakte Pfade (Schrägstrich am Ende egal), zusätzlich zu den Präfixen in `paths`. Sind `paths` und `exactPaths` leer, gelten alle Pfade (wie bisher). |
| `exclude` | Pfad-Präfixe, die nie abgerufen werden; **gewinnt immer** (Code `excluded`). |
| `types` | zusätzlich `pdf` (eigener Minimal-Parser, siehe unten). |
| `maxDepth` | 1 (Standard) oder 2: Bei 2 werden zulässige Folge-Links einer abgerufenen HTML-Seite einmal weiterverfolgt (nie tiefer). |
| `maxRequests` | Abrufe je Zyklus (1–100, Standard 20). |
| `maxTotalBytes` | Gesamtbytes je Zyklus (100 KB–20 MB). |
| `maxRunSeconds` | Laufzeit je Zyklus (5–300 s). |

Kandidaten aus HTML (`extractHtmlLinks`): relative Adressen werden gegen `<base href>` bzw. die Seitenadresse aufgelöst; Tracking-Parameter und Fragmente entfallen; Links im Inhalt und PDF-Links zählen vor Navigation/Fußbereich. Jede Weiterleitung wird weiterhin gegen die Hostliste geprüft, SSRF-Schutz und Robots-Regeln gelten unverändert.

**PDF** (`types` enthält `pdf`): Der Agent liest Text-PDFs mit dem eigenen Parser (`agent/src/catalog/adapters/pdf.mjs`, nur `node:zlib`). Gescannte PDFs ⇒ `not_extractable`, verschlüsselte ⇒ `encrypted`, zu groß ⇒ `too_large`, Objektströme (PDF ≥ 1.5 komprimiert) ⇒ `pdf_unsupported`; es wird nie Text erfunden und kein OCR ausgeführt. Skripte, Aktionen und eingebettete Adressen werden weder ausgeführt noch verfolgt. Die Seiten werden als Abschnitte („Seite n“) abgelegt; höchstens 40 Abschnitte je Dokument.
