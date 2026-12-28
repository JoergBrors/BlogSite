# ADR-PUBLIC-001 – Outside: dritter Veröffentlichungsbereich

Status: angenommen (Slice 2 der Public-Experience-Planung)

## Entscheidung
- `articles.kind` bleibt das führende Feld und wird um `outside` erweitert (Migration 047, additiv, kein UPDATE). URL-/Frontmatter-Namen: `blog`, `recherche`, `outside`. Die Zuordnung steht zentral in `Editorial\Areas`; unbekannte Werte werden im Frontmatter abgelehnt, nicht still zu „blog“.
- Outside ist **persönlich, aber öffentlich**: veröffentlichte Beiträge sind für Suchmaschinen und KI zugänglich; Vertrauliches gehört nicht hierher (Hinweis im Editor). Private Entwürfe bleiben unter der bestehenden Verschlüsselungsrichtlinie.
- Trennung: Hauptsuche, Listen (`/blog`, `/recherche`), Startseitenregale, Themenzähler und Offline-Index enthalten **nie** Outside (`ArticleRepository::search` ohne `kind` schließt es aus, `all` hebt das für die spätere öffentliche Auslieferung auf). In Outside gibt es ausschließlich Outside.
- Kontext ausschließlich per **URL**: `/suche?context=outside` (Whitelist; `bereich=` bleibt als Alias), kein Cookie, kein Referer, keine Session. Das Suchfenster trägt den Kontext als verstecktes Feld; ein Link führt zurück zur Gesamtsuche.
- Navigation: Footer-Link und sekundärer Link in der Desktop-Navigation (Reader-Shell). Kein fünfter Tab, keine dritte Startseitenkachel. Warmer Akzent über Tokens (`--outside`, `--outside-soft`) auf `body[data-area="outside"]`.
- Redaktion: Bereichsauswahl im Editor (mit Hinweis zur Öffentlichkeit), Author-App, Frontmatter `area: outside`. Änderungen am Bereich ändern das Manifest und damit die Freigabe (bestehender Mechanismus).

## Tests
`tests/Unit/OutsideTest.php` (Zuordnung, Validierung, Suche/Themen ohne Outside, Outside-Kontext, `all`), Render-Prüfung am Testserver.

## Grenzen
Offline-Suche findet Outside nicht (Index enthält nur technische Inhalte). Feeds, Sitemap, API und MCP folgen in Slice 3/4.
