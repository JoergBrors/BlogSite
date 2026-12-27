# ADR-RESEARCH-005: Recherche-Ergebnis als fortlaufend aktualisierter Artikel

Status: angenommen (Erweiterung von ADR-RESEARCH-002/003)

## Entscheidung
- Recherche-Profil erhält zwei Schalter: `asResearch` (Freigabe-Vorbelegung „KI-Recherche“ statt Blog) und `update` (Artikel fortlaufend aktualisieren).
- Veröffentlicht wird weiterhin nur manuell (Freigabe, Rolle Publisher). Agenten veröffentlichen nie.
- `update`: Der Agent hält den zuletzt erzeugten Text als lokalen Arbeitsstand (SQLite `meta`, wie bisher für Wiederverwendung). Beim nächsten Lauf wird er als untrusted Datenblock `artikel:` zusammen mit nur den neuen Einträgen übergeben; das Modell gibt den vollständigen aktualisierten Artikel aus. Der Server nimmt den Slug aus dem Komponentenschlüssel und überarbeitet den bereits veröffentlichten Artikel (bestehender Revise-Pfad) statt einen neuen anzulegen.
- Keine providerseitige Session: Eine Sitzung/Konversationsspeicherung beim Anbieter ist nicht geprüft und würde Inhalte beim Anbieter vorhalten. Die Kostenersparnis entsteht durch Änderungserkennung, `since_last` und den kleineren Kontext.

## Tests
`agent/test/research.test.mjs` (Aktualisierungsmodus), `tests/Unit/ResearchProfileTest.php`.
