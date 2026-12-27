# ADR-RESEARCH-006: MCP-Werkzeuge zur Anreicherung, Artikel-Verhalten neu/aktualisieren/ersetzen

Status: angenommen (Erweiterung von ADR-RESEARCH-005)

## Entscheidung
- Das Recherche-Profil hat `articleMode`: `new` (jedes Ergebnis ein eigener Entwurf), `update` (derselbe Artikel; bisheriges Ergebnis und nur Neues werden ausgewertet) oder `replace` (derselbe Artikel; neu allein aus den aktuellen Einträgen, bei der Freigabe überschrieben). `update` (bool) bleibt als abgeleiteter Wert für den Agent bestehen; Altdefinitionen mit `update: true` gelten als `update`.
- Bei `update` und `replace` ist der Slug der Komponentenschlüssel; die Freigabe überarbeitet den veröffentlichten Artikel (bestehender Revise-Pfad). Veröffentlicht wird weiterhin nur manuell.
- MCP-Werkzeuge (`src/Mcp/ResearchTools.php`):
  - `research_list_components` (articles:read): aktive Recherche-Komponenten mit Verhalten, Ziel, Catalogs.
  - `research_get_knowledge` (articles:read): Auszüge aus den öffentlichen, zentral gespeicherten Catalog-Daten der Komponente (unvertrauenswürdige Daten).
  - `research_request_run` (drafts:write, standardmäßig NICHT freigegeben, da KI-Kosten möglich): stößt `run_now` für die Komponente an; Verhalten folgt der Einstellung; doppelte wartende Befehle werden zusammengefasst.
- Oberfläche: Quellen (Catalogs, Zeitraum, Referenzlinks) und Aufgabe (Typ, Tiefe, Ausführung, Budget, Ergebnis, Artikelziel, Artikel-Verhalten) sind getrennte Reiter.

## Tests
`tests/Unit/ResearchToolsTest.php`, `tests/Unit/ResearchProfileTest.php`, `agent/test/research.test.mjs`.

## Ergänzung: Namensvorlage der Artikeladresse
- `slugTemplate` (leer = Standard: `{titel}` bei „neu“, `{komponente}` bei „aktualisieren/ersetzen“). Platzhalter: `{komponente}`, `{typ}`, `{titel}`, `{datum}`, `{monat}`, `{jahr}`, `{kw}`; erlaubt sind nur a–z, 0–9, Bindestrich und Platzhalter (max. 80 Zeichen).
- Bei „aktualisieren/ersetzen“ sind nur die stabilen Platzhalter `{komponente}`, `{typ}`, `{jahr}` erlaubt, damit die Adresse beim nächsten Lauf denselben Artikel trifft. Die Prüfung erfolgt serverseitig (`ResearchProfile::validate`).
- Die Oberfläche zeigt eine Live-Vorschau mit Beispieldaten (`admin-forms.js`, gleiche Regeln wie `ResearchProfile::slug`) und fügt Platzhalter per Klick ein. Die Freigabe übernimmt die Adresse vorbelegt und änderbar.
