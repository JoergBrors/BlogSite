# Abnahmebericht – Verlustfreier Artikelabruf (ADR-PUBLIC-013)

Stand: lokal, Branch `feat/findings-and-article-content` (nicht deployt). Nur PASS zählt als bestanden; simulierte und reale Läufe stehen getrennt.

## Umfang (umgesetzt)
M1 zentraler `ArticleContentService` · M2 verlustfreies Markdown, getrennte Hashes · M3 Public MCP (6 Lesewerkzeuge) und Public REST (`/version`, `/content`, `/outline`, `/section/{id}`, `/sources`, `/media`) · M4 Revisions- und Konfliktschutz (`expectedVersion`, `expectedContentHash`, `idempotencyKey`, erneute Prüfung bei der Freigabe) · M5 Inhaltsverzeichnis und Abschnittsabruf · M6 ETag/Last-Modified/304, Versions-/Hash-Abfrage ohne Inhalt · OpenAPI 1.2.0, MCP-Schemas, ADR, Tests.
**Nicht umgesetzt:** M7 `article_get_delta` und öffentliche Versionshistorie (bewusst aus, ADR-PUBLIC-013 Nr. 8). Persistente Vorberechnung von Hashes/Inhaltsverzeichnissen bei der Veröffentlichung (Berechnung beim Lesen, 1–3 ms).

## Ergebnisse (lokal, SIMULIERT gegen die Dev-Datenbank mit synthetischen `tst-`-Artikeln)
| Schnittstelle | Prüfung | Ergebnis |
|---|---|---|
| Public MCP | nur Lesewerkzeuge, keine Schreib-/Revisions-/Freigabewerkzeuge; Entwurf/Testdaten nicht abrufbar; Größenlimit im Schema; Hash = REST-Hash | PASS (PHPUnit `ArticleContentServiceTest`, E2E `article-content.mjs`) |
| Public REST | Rekonstruktion über alle Seiten = SHA-256 des Markdown; Bytes/Codepoints getrennt; Outline/Section-Hash; ETag + HTTP 304; manipulierter Cursor 400; Versionswechsel 409; Rückzug während Paginierung 404 | PASS (E2E, 14 Prüfungen) |
| Geschützter MCP | gleiche Hashes wie Public REST; `revision_base_required`, `revision_base_incomplete`, `version_conflict` | PASS (PHPUnit); Freigabe-Prüfung `PlainReview::assertRevisionBase` |
| Unicode | Emoji (4 Byte), kombinierendes Zeichen, CRLF, Umlaute, Codeblock mit „#“ | PASS |
| Gesamt | PHPUnit 975+ (alle), Gruppe `article-content` 27 bestanden | PASS |

## Messwerte (lokal, Artikel 48.743 Codepoints / 54.903 Bytes, 22 Abschnitte; keine Tokenmessung)
| Abruf | JSON-Größe | Laufzeit |
|---|---|---|
| `version` | 755 B | 2,3 ms |
| `outline` | 4.715 B | 1,4 ms |
| ein Abschnitt | 4.048 B | 2,1 ms |
| vollständig (2 Seiten à ≤ 40.000) | 50.000 B | 3,2 ms |
Ein Abschnitt plus Inhaltsverzeichnis überträgt ≈ 18 % der Vollabrufgröße (Einsparung ≈ 82 % der Inhaltszeichen; reale Token-Einsparung modell- und inhaltsabhängig und **nicht gemessen**). Datenbankabfragen je Abruf: 2–4 einfache SELECTs (Artikel, aktuelle Version, ggf. Quellen/Medien).

## Nicht geprüft / BLOCKED
- **Dev-Cloud-Instanz: BLOCKED** (keine bereitgestellte Instanz/kein Zugang); keine realen End-to-End-Läufe gegen einen echten MCP-Client (ChatGPT/Claude), nur lokaler Transport.
- Cache-Invalidierung öffentlicher Proxys/CDN (nicht vorhanden/zugesichert; `max-age=60`), HTTP-Kompression auf STRATO (hostabhängig), Lasttests.
- Atomare Versionsprüfung bei Einreichung/Freigabe in **einer** Datenbanktransaktion: Prüfung erfolgt unmittelbar vor der Veröffentlichung, nicht in derselben Transaktion (Restfenster im Millisekundenbereich; die menschliche Freigabe bleibt die Kontrolle).
- Abschnittsbezogene Änderungsvorschläge (optional) nicht umgesetzt.
