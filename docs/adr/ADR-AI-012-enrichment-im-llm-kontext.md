# ADR-AI-012 – Anreicherung im LLM-Kontext, Priorisierung, Änderungserkennung

Status: umgesetzt auf Branch `feature/enrichment-e2e`, nicht deployt; wirkt erst mit Agent 0.2.7 · ergänzt ADR-AI-001/002/004/009/011

## Entscheidung
- `lineOf` (legacy) und `compactLine` (compact) tragen denselben Informationsgehalt: zusätzlich zu V1-Anreicherung **Kennungen, Referenzen und Anreicherungsstand** je Regel (`ok seit`, `unbekannt`, letzter Fehlercode). Fremde Inhalte bleiben Daten (HTML entfernt, Längen begrenzt).
- **Auslassungsnachweis**: bei Budgetkürzung nennt der Kontextkopf auch die Zahl ausgelassener angereicherter Einträge; `omitted{records, enriched}` im Ergebnis.
- **Priorisierung ohne KI** (ADR-AI-001) in `rank.mjs`: Profil = gewichtete Signale (KEV, ausgenutzt, CVSS, EPSS getrennt, Hersteller, Aktualität, Vertrauen, Anreicherung). Unbekannte Signale fließen **nicht als 0** ein; `known` zeigt den Anteil bekannter Gewichte, `reasons[]` erklärt. Standardprofil `neutral`, nicht CVE-spezifisch; Aktivierung nur über `research.rankProfile` (aus), Reihenfolge ohne Profil unverändert.
- **Änderungserkennung**: `itemsHash` enthält `enrichmentHash` (ohne Abrufzeitstempel); identische Anreicherung ⇒ `reuse` ohne LLM-Aufruf, neue Anreicherung ⇒ neuer Hash.

- **Wartezeit**: `research.enrichWaitSeconds` (0–120, Standard 0) lässt den Lauf höchstens so lange auf offene Anreicherung der Catalogs warten (`enrichPending`, nur Zähler; Protokoll `research.enrich.wait`); danach startet er und vermerkt im Kontextkopf „Anreicherung noch nicht abgeschlossen (n offen)“. Später eintreffende Ergebnisse ändern `enrichmentHash` und führen zu einem Folgelauf.
- `research.rankProfile` (`''|neutral|security`) ist in `ResearchProfile`, Formularen, MCP-Patch und Agent-Definition verdrahtet.

## Grenzen
Der Snapshot-Zeitpunkt der Auswahl ist der Planzeitpunkt (`plan.now`); eine eigene Snapshot-Kennung des Servers gibt es nicht. Pipeline-Monitoring (ADR-MONITOR-004) und die Kompatibilitätsmatrix sind nicht umgesetzt.

## Kennungsabdeckung im kompakten Kontext (2027-01-02)
Der kompakte Kontext enthält bei ausreichendem Zeichenbudget einen begrenzten Index validierter Kennungen aus den Eingabedatensätzen. Details können weiterhin ausgelassen sein; die Zahl ausgelassener Kennungen und Detaildatensätze wird explizit ausgewiesen. Der Engineering-Report vergleicht die vollständige Stichprobe gegen den tatsächlichen Text und weist Rücklese-, Detail- und Kennungsabdeckung getrennt aus; die 100-%-Schwelle bleibt unverändert. Regression: `agent/test/context-enrichment.test.mjs`.
