# ADR-CATALOG-012 – Catalogs als einzige externe Informationsquelle
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Recherchekomponenten beziehen externe Informationen **ausschließlich** über freigegebene Catalogs. Entfallen: `definition.sources`, Websuche (`webSearch`), Recherche-MCP-Tools als Quelle, `@source`-Zeilen, Host-Allowlist je Komponente, `catalogMode` (`combine`/`replace`).
- **Keine Migration** bestehender Komponenten (Entscheidung des Betreibers 2026-12-27): Altfelder werden von API und Agent-Validierung abgelehnt bzw. beim Speichern verworfen; frühere Versionen bleiben unverändert als Historie. Bestehende Komponenten mit Quellen verlieren diese beim nächsten Speichern und benötigen eine Catalog-Zuordnung.
- Legitime redaktionelle MCP-Funktionen und das MCP-Gateway bleiben, dürfen aber die Quellenrichtlinien nicht umgehen (keine Recherche-Quelle ohne Catalog).
- Supersedes: ADR-CATALOG-008 (Modus combine/replace), Quellen-/Websuche-Teile älterer Komponenten-ADRs.

## Umsetzung (Slice B, Stand 2026-12-27)
- PHP: `ConfigService::LEGACY_SOURCE_KEYS` (`sources`, `webSearch`, `catalogMode`): belegte Werte werden abgelehnt, leere verworfen; `stripLegacy()` beim Duplizieren und bei Empfängerrotation; Formular ignoriert `sources`/`sources_pick`/`web_search`. Komponente `research`: mindestens ein Catalog, keine Werkzeuge als Quelle. Offene Ausnahme: Monitor-Komponenten (`rss`, `web-monitor`, `api-monitor`, `crawler`) beobachten weiterhin genau eine konfigurierte URL (`monitor.url`); sie sind keine Recherchequelle und werden gesondert entschieden.
- Agent: `definition.mjs` verwirft `webSearch`/`catalogMode` und `sources` bei `research` (alte zentrale Definitionen bleiben ladbar), verlangt Catalogs; `localdef.mjs` erzeugt keine `@source`-Zeilen/Allowlist/Websuche mehr. Runner: `@source`-Zeilen werden ignoriert, Provider-Websuche ist aus (`web_search` wirkungslos). Lokale Agent-Definitionen des alten Crawlers/Monitors behalten `sources` (Ausnahme wie oben).
- Keine Migration bestehender Komponenten (Entscheidung des Betreibers): Definitionsversionen bleiben als Historie; Recherchen mit Altquellen brauchen eine Catalog-Zuordnung.
Tests: `ConfigServiceTest::testLegacySourceFieldsAreRejectedOrStripped`, `::testResearchNeedsCatalogAndNoToolsAsSource`, `agent/test/catalog.test.mjs`, `runner/test/adapters.test.mjs`.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).

## Ergänzung

Ausnahme auf ausdrücklichen Wunsch des Betreibers: begrenzte, je Komponente einzuschaltende KI-Websuche mit OpenAI, siehe ADR-RESEARCH-007. Catalogs bleiben die Grundlage.
