# ADR-UX-009: Versionsverlauf, Vergleich und Wiederherstellung als neue Version

Status: angenommen (auf Nutzerwunsch)

Ergänzung: Artikel lassen sich archivieren (Reiter „Artikel“ → Archiv, Zurückholen); nur Rolle Veröffentlichen, Versionen bleiben erhalten.

## Entscheidung
- Im Reiter „Artikel“ und im Reiter „Veröffentlichen“ sind Version, Ansicht einer alten Fassung und der Verlauf erreichbar (`/workspace/artikel/ID/versionen`, `?v=N`).
- Der Zeilenvergleich (`/workspace/artikel/ID/vergleich?von=&nach=`) nutzt `Editorial\LineDiff` (Präfix/Suffix, LCS, Kontext 3, Größenlimit mit Ersetzungsdarstellung), ohne Abhängigkeit.
- **Wiederherstellung ersetzt nichts**: `Publishing::restoreVersion` legt eine neue Version (`MAX+1`) mit dem Inhalt und der Prüfsumme der alten an und speichert `article_versions.restored_from` (Migration 033, additiv). Anzeige „v4 · Wiederherstellung von v2“. Frühere Versionen bleiben unverändert. Gleicher Inhalt wie der aktuelle Stand wird abgelehnt.
- Rechte: Ansicht/Vergleich für Autoren-Rollen (`draft.create`), Wiederherstellen nur `publish` (keine neue Freigabe nötig, da identische Prüfsumme).

## Tests
`LineDiffTest`, `PublishingTest::testOlderPublicVersionCanBeRestoredWithoutNewApproval`.
