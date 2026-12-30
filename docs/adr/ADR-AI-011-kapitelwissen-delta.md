# ADR-AI-011 – Kapitelwissen und Delta im Aktualisierungsmodus
Status: angenommen (Entscheidungen zu den offenen Fragen am 2026-12-30), Stufe 1 lokal umgesetzt, nicht freigegeben/deployt, Standard `off`. Bezug: ADR-AI-008 (Token-Budget, Kapitel), ADR-AI-009 (Kompaktform), ADR-AI-010 (Messung), ADR-AGENT-005 (lokaler Speicher), ADR-AI-004 (Kosten).

## Problem
Echtes Protokoll (Commvault, standard, Batch, 2026-12-30): Von 5944 gemessenen Eingabe-Token entfallen rund 4200 (≈ 70 %) auf den bisherigen Artikel (16.713 Zeichen), den der Aktualisierungsmodus bei jedem Lauf komplett mitschickt. Die Ausgabe (5851 Token bei Limit 8000) wächst mit dem Artikel, weil er jedes Mal vollständig neu geschrieben wird. Beides begrenzt Kosten, Laufzeit und die erreichbare Artikelgröße.

## Entscheidung (Entwurf)
### Stufe 1 – Kapitelwissen und Delta (Standard aus)
1. Der Agent zerlegt den fertigen Artikel nach Überschriften in Kapitel und speichert je Kapitel: ID, Titel, Text, Hash, extrahierte Kennungen (CVE, Versionen, Produktnamen, Daten; Muster aus `catalog/lookup.mjs` wiederverwenden).
2. Beim Update werden neue oder geänderte Einträge deterministisch (ohne KI) über Kennungen und Stichwörter den Kapiteln zugeordnet. Betroffene Kapitel gehen vollständig ins Modell, Einleitung und Fazit immer, alle übrigen nur als Ein-Zeilen-Index (Titel, Kernaussage).
3. Das Modell gibt nur die betroffenen Kapitel mit fester ID zurück; der Agent setzt sie in den gespeicherten Artikel ein und baut den Gesamttext. Die Ausgabe wächst so mit der Änderung, nicht mit dem Artikel.
4. Absicherung: Bei fehlendem Kapitel, kaputter Struktur, geänderten IDs/Reihenfolge oder verlorenen Kennungen fällt der Lauf auf das bisherige Vollupdate zurück. Ein Vollupdate gibt es außerdem bei Änderung von Modell, Prompt oder Einstellung (Version im Hash), bei `period`/manuell und in einem festen Takt (Vorschlag: jeder 10. Lauf, offen).
5. Einstellung `research.contextDelta: off|auto`, Standard `off` (bisheriges Verhalten byte-identisch). Whitelist in `ResearchProfile.php`, `ResearchAdminTools::PATCHABLE`, Formularen, `definition.mjs`/`orchestrator.mjs`.
6. Messung vor Aktivierung: Debug-Ereignisse (Kapitelanzahl, betroffene Kapitel, gesparte Zeichen), Bench-Fixture mit zweitem Lauf und 10 % neuen Einträgen; Einsparungen werden bis zu echten Läufen ausdrücklich als Schätzung ausgewiesen.

### Stufe 2 – Vektoren (nur bei Bedarf, nicht Teil dieser Entscheidung)
Embeddings je Kapitel mit lokaler Ähnlichkeitssuche (`research.retrieval: off|embeddings`) nur, wenn Messwerte zeigen, dass die Kennungsauswahl zu viele Kapitel verfehlt oder eine Wissensbasis mit vielen Artikeln entsteht. Erfordert eine eigene ADR zu Datenschutz (Inhalt geht an den Embedding-Anbieter), Kosten/Laufzeit der Embeddings und lokaler Speicherung. Für einen einzelnen Artikel wird kein Vorteil gegenüber Stufe 1 erwartet.

## Datenschutz und Grenzen
- Alles bleibt auf dem Agent; nichts davon auf STRATO oder in Azure, keine Veröffentlichung durch den Agent.
- Der bisherige Artikeltext liegt heute schon im Klartext in der lokalen `meta`-Tabelle (bis 200 KB). Offene Entscheidung: Kapitelstand ebenfalls im Klartext (wie heute) oder verschlüsselt; Abgleich mit ADR-AGENT-005 nötig.
- Keine neuen npm-Pakete, keine eigene Kryptografie.
- Teil-Updates können Einleitung/Fazit veralten lassen; deshalb werden beide immer mitgeschickt und im Takt ein Vollupdate erzwungen.

## Entschieden
1. Kapitelstand: **kein eigener Speicher.** Die Kapitel werden bei jedem Lauf aus dem bisherigen Artikel im lokalen Arbeitsstand abgeleitet (Klartext wie heute, ADR-AGENT-005 unverändert).
2. Takt: jeder **10. Lauf** ist ein Vollupdate (9 Teil-Updates, dann voll); der Zähler und die Version (Anweisungsversion, Anbieter, Modell, Tiefe, Kontextform) liegen im Arbeitsstand der Komponente.
3. Mindestgröße: **8000 Zeichen** Artikel.

## Tests (geplant)
Zerlegen/Zusammensetzen verlustfrei (Golden), Zuordnung per Kennungen, Erhalt der Kennungen, Zustandsverwurf bei Versionswechsel, Rückfall bei kaputter Ausgabe, `off` = byte-identischer Kontext, PHP-Validierung von `contextDelta`.

## Umsetzung (Stufe 1)
- `agent/src/research/knowledge.mjs`: `splitArticle`/`joinArticle` (H2-Kapitel, Codeblöcke respektiert, Hinweisblock wird abgetrennt), `assignItems` (Kennung 5 Punkte, Stichwörter 1, Titeltreffer 2; Treffer ab 2 Punkten), `decideDelta`, `planDelta`, `mergeDelta`, `finishDelta`.
- Teil-Ansicht: Kopf (Frontmatter, Titel, Einleitung) und Schlusskapitel immer vollständig, betroffene Kapitel vollständig, übrige als Ein-Zeilen-Index. Antwortformat `=== KAPITEL <id> ===`; nur diese Kapitel, feste IDs, keine neuen/gelöschten Kapitel.
- Rückfall auf **genau ein** Vollupdate (nie eine Schleife), wenn: kein oder zu wenig Gliederung (< 3 Kapitel), mehr als 30 % der Einträge ohne Kapitel, mehr als 60 % der Kapitel betroffen, Antwortformat/Kapitel-IDs falsch, Kapitel zu kurz (< 40 %) oder **CVE-Kennungen verloren gehen**. Kosten beider Aufrufe werden addiert; ist eine Zahl unbekannt, bleibt der Betrag unbekannt.
- Kein Delta bei `research.period` ≠ `since_last`, bei kapitelweiser Erzeugung, ohne bisherigen Artikel, bei geänderter Version.
- Einstellung `research.contextDelta: off|auto` (Standard `off`; `ResearchProfile.php`, `ResearchAdminTools::PATCHABLE`, Formulare, `definition.mjs`). `off` verhält sich unverändert.
- Debug: `research.delta` (Entscheidung, Grund, Kapitelzahl, gesendete Kapitel, geschätzte gesparte Zeichen), `research.delta.merge`, `research.delta.fallback` (Info).
- Betrieb (Agent ab 0.2.7): `agent.start` (Info, Version); `research.plan` nennt bei `mode:reuse` den Grund (`keine_neuen_eintraege` oder `gleicher_hash`) sowie die aktive `contextFormat`/`contextDelta` der Definition. Ein `reuse`-Lauf geht nie durch den Delta-Pfad.
- Messung: `agent/bench/delta-bench.mjs` (synthetisch, Schätzung: Eingabe der Teil-Ansicht −78 % bei ~17.000 und −88 % bei ~50.000 Zeichen Artikel mit ~10 % neuen Einträgen).

## Grenzen
Die Einsparung ist bis zu echten Läufen eine **Schätzung** auf synthetischen Daten; es wurde kein echter Modelllauf gemacht. Neue Themen ohne passendes Kapitel landen im Schlusskapitel oder lösen ein Vollupdate aus. Die Zuordnung ist stichwortbasiert (Stufe 2 mit Vektoren bleibt eine spätere, eigene Entscheidung). Release (Agent 0.2.6) und Deploy je mit eigener Freigabe.
