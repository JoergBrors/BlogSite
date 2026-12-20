# ADR-UX-001 – Administration Design System 2.0
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Das bestehende BlogSite Design System (Tokens, Hell/Dunkel/System, WCAG 2.2 AA als Ziel) wird um ein Administration Design System erweitert, nicht ersetzt. Neue Tokens: `--ok`, `--warn`, `--bad` (+ `-soft`); Rohfarben nur in `tokens.css` (Token-Lint).
2. Alle administrativen Seiten verwenden die Shell **Management Center**: einklappbare Sidebar (Gruppen Betrieb, Agentenplattform, Redaktion, Sicherheit, System), Breadcrumbs, Seitenkopf mit Aktionen. Menüpunkte erscheinen nur bei vorhandenem Recht; die serverseitige Prüfung bleibt unabhängig davon verbindlich.
3. Bausteine (`public/assets/css/admin.css`): Karten, Kennzahlenkarten (anklickbar), Statusanzeigen (Farbe + Symbol + Text), Tabs, Tabellen, Hinweisboxen, Leere Zustände, Balken-/Verlaufsdiagramme mit tabellarischer Alternative.
4. Zustand der Oberfläche (eingeklappt, Design) liegt nur im Browser (`localStorage`, Auswahlwerte). Kein Nachladen externer Ressourcen; CSP `script-src 'self'; style-src 'self'` (keine Inline-Stile).
5. Mobil (<1024 px): Sidebar als einblendbares Menü (Escape schließt), einspaltig. Animationen dezent und mit `prefers-reduced-motion` abschaltbar. Glas-Effekte nur in der Navigation, Inhalte deckend.
6. Die lokale Agentenoberfläche übernimmt dieselben Tokens und Bedienkonzepte (ADR-UX-002).
