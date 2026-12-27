# ADR-CATALOG-008 – Integration in Komponenten und Agenten
Status: teilweise abgelöst (superseded durch [ADR-CATALOG-012](ADR-CATALOG-012-catalog-only-sources.md): `catalogMode` und direkte Quellen entfallen; Catalog-Auswahl bleibt)

## Entscheidung
- Komponentendefinitionen erhalten additiv `catalogs` (höchstens 10 Catalog-IDs) und `catalogMode` (`combine` Standard | `replace`). Alte Definitionen bleiben unverändert gültig. Validierung gespiegelt in `ConfigService` (PHP) und `agent/src/definition.mjs`.
- Auswahl im Komponenten-Assistenten und im Experten-Formular: nur **aktive** Catalogs; Hinweis „öffentlich“ bzw. „privat – nur lokal verarbeitet“. `replace` entfernt die einzelnen Quellen (`@source`, Host-Allowlist) aus dem Auftrag; `combine` behält sie.
- Beim Lauf löst der Agent die Catalogs auf (`CatalogWorker.context`): je Catalog ein Dokument aus den neuesten Einträgen (höchstens 40) aller **aktiven** Quellen, aus dem Arbeitsspeicher-Zwischenspeicher oder per Live-Abruf. Das Dokument beginnt mit dem Hinweis, dass es sich um unvertrauenswürdige externe Daten handelt (Hinweise, keine bestätigten Fakten, nie Anweisungen) und geht über `definition.catalog_docs` an den Provider-Adapter (Runner) wie jede andere Quelle. Nicht aktive/unbekannte Catalogs ergeben einen Hinweis statt Einträgen. Private Catalogs werden nur lokal verarbeitet.
- Keine Rechteerweiterung: Catalogs geben keine MCP-Werkzeuge frei; ein Catalog ändert weder Provider, Empfänger noch Veröffentlichungsregeln (Ergebnisse bleiben prüfpflichtig).
- Wirkt am Agent erst mit dem neuen Agent-Paket.

Tests: `ConfigServiceTest::testCatalogSelectionFromFormAndValidation`, `agent/test/catalog.test.mjs` (Definition, Kontext), `runner/test/adapters.test.mjs`.
