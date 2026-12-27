# ADR-RESEARCH-003 – Research Wizard und UX
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Schritte: Typ → Catalogs (Datensatzzahl, Aktualität, Health) → Ziel/Analyseprofil → Zeitraum → Tiefe → Kosten/Ausführung → Ergebnisform → Vorschau/Testlauf mit Budget. Expertenmodus nur mit Auswahl aus Provider-Profilen; keine Freitext-Modellnamen, URLs oder MCP-Tool-Namen. Designsystem und Abnahme unverändert verbindlich (Tastatur, Mobile).

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).

## Umsetzung (Slice E)

Wizard/Expertenform mit Auswahlwerten (`ResearchProfile`), Agent-Orchestrator `agent/src/research/orchestrator.mjs`: Auswahl über API-Op `select`, Änderungserkennung per Inhalts-Hash, Wiederverwendung des letzten Berichts, `no_ai` als regelbasierter Bericht (ai_generated: false); KI nur bei Neuem. Batch/Kostenschätzung folgen (Slices F/G). Tests: `agent/test/research.test.mjs`, `ResearchProfileTest`.

## Ergaenzung: Testlauf-Vorschau

`ResearchPreview` (POST `/admin/komponenten/vorschau`, nur lesend, keine KI, nichts gespeichert) zeigt Eintraege/Fakten/Belege im Zeitraum, erwartetes Ergebnis (keins/regelbasiert/KI), geschaetzte Token (Schaetzung) und Kosten nur aus gemessenen frueheren KI-Laeufen; ohne solche Laeufe „nicht verfuegbar“ (keine Preise im Code, keine Hochrechnung). Tests: `ResearchPreviewTest`. Korrigiert: Agent las API-Felder `url`/`evidence` falsch (`canonical_url`/`evidence_count`).

## Ergänzung: Warnung bei dünner Datenbasis

`ResearchProfile::lowWarning` meldet im Testlauf (Vorschau) und im Kontext für das Modell, wenn ein fester Zeitraum weniger Einträge enthält als sinnvoll (Schwelle je Tiefe: 3/5/8/10). Bei „seit dem letzten Lauf“ gibt es keine Warnung, dort ist wenig Neues normal. Das Modell wird angewiesen, auf die dünne Datenlage hinzuweisen und nichts zu ergänzen.
