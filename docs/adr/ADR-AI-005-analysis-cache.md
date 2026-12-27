# ADR-AI-005 – Analysis Cache und Wiederverwendung
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Analysen/Belege werden über Hashes (Quelle, Belege, Regeln, Catalog-, Prompt-Version, Ziel, Modell, Policy) wiederverwendet, sofern Datenklasse, Berechtigung und Aktualität passen; veraltete oder unzulässig klassifizierte Ergebnisse nie.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).

## Umsetzung (Slice F)

Analyse-Cache agentlokal: Inhalts-Hash der ausgewaehlten Eintraege (`doneHash`) -> Wiederverwendung des letzten Berichts ohne KI (Modus `reuse`). Noch nicht in den Hash einbezogen: Prompt-/Modellversion; zentrale `processing_cache`-Tabelle entfaellt vorerst.
