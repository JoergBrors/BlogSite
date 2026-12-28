# ADR-PUBLIC-009: Bereichswahl bei der Freigabe, Verschieben, MCP-Vorschlag

Status: angenommen (ausdrücklich vom Betreiber beauftragt); ergänzt ADR-PUBLIC-001

## Entscheidung
- „Persönlicher Blog“ ist der bestehende Bereich `outside`; „Technischer Blog“ ist `blog`. Bezeichnungen in der Redaktion: Technischer Blog, KI-Recherche, Persönlicher Blog (Outside).
- MCP: `article_create_draft` hat das optionale Feld `area` (`blog` | `outside`) als **Vorschlag**; es wird im Auftrag mitgeführt. Der Mensch entscheidet bei der Freigabe; veröffentlicht wird nie automatisch.
- Freigabe von MCP-Ergebnissen: Auswahlfeld „Bereich“ (Technischer Blog, KI-Recherche, Persönlicher Blog), vorbelegt aus Vorschlag bzw. Komponenteneinstellung. „Als Entwurf übernehmen“ behält den vorgeschlagenen Bereich.
- Verschieben: In der Artikelliste (Rolle Publisher) je Artikel „Verschieben nach …“. Es ändert nur `articles.kind` (kein neuer Versionseintrag, Inhalt unverändert), wird im Audit protokolliert (`article.move`), die alte Adresse antwortet mit 301 auf den neuen Bereich. Wiederherstellen einer Version behält den aktuellen Bereich; das Bearbeiten nutzt ohnehin den aktuellen Bereich.

## Tests
`tests/Unit/PlainReviewTest.php`, `PublishingTest.php` (bestehend, unverändert grün); Sichtprüfung der Formulare.
