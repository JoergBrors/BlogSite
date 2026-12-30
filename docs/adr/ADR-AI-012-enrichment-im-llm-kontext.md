# ADR-AI-012 – Anreicherung im LLM-Kontext, Priorisierung, Änderungserkennung

Status: umgesetzt auf Branch `feature/enrichment-e2e`, nicht deployt; wirkt erst mit Agent 0.2.7 · ergänzt ADR-AI-001/002/004/009/011

## Entscheidung
- `lineOf` (legacy) und `compactLine` (compact) tragen denselben Informationsgehalt: zusätzlich zu V1-Anreicherung **Kennungen, Referenzen und Anreicherungsstand** je Regel (`ok seit`, `unbekannt`, letzter Fehlercode). Fremde Inhalte bleiben Daten (HTML entfernt, Längen begrenzt).
- **Auslassungsnachweis**: bei Budgetkürzung nennt der Kontextkopf auch die Zahl ausgelassener angereicherter Einträge; `omitted{records, enriched}` im Ergebnis.
- **Priorisierung ohne KI** (ADR-AI-001) in `rank.mjs`: Profil = gewichtete Signale (KEV, ausgenutzt, CVSS, EPSS getrennt, Hersteller, Aktualität, Vertrauen, Anreicherung). Unbekannte Signale fließen **nicht als 0** ein; `known` zeigt den Anteil bekannter Gewichte, `reasons[]` erklärt. Standardprofil `neutral`, nicht CVE-spezifisch; Aktivierung nur über `research.rankProfile` (aus), Reihenfolge ohne Profil unverändert.
- **Änderungserkennung**: `itemsHash` enthält `enrichmentHash` (ohne Abrufzeitstempel); identische Anreicherung ⇒ `reuse` ohne LLM-Aufruf, neue Anreicherung ⇒ neuer Hash.

## Grenzen
`research.rankProfile` ist agentseitig gelesen, aber noch nicht in `ResearchProfile`/Formular (server-seitig würde das Feld verworfen). Wartezeit auf laufende Anreicherung, Admin-Backfill und Pipeline-Monitoring (geplant als ADR-MONITOR-004/ADR-UX-014) sind in diesem Stand **nicht** umgesetzt.
