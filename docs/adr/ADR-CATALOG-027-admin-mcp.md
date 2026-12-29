# ADR-CATALOG-027 – Admin-MCP für Catalogs und Anreicherung

Status: angenommen (Entscheidung des Betreibers), ergänzt ADR-CATALOG-024..026.

## Werkzeuge (Scope `catalog:admin`, standardmäßig ausgeschaltet)
`catalog_validate`, `catalog_diff`, `catalog_update`, `catalog_rollback`, `catalog_lookup`, `catalog_search`, `enrichment_validate`, `enrichment_update_profile`, `enrichment_test`, `enrichment_status`. Die bisherigen Werkzeuge bleiben unverändert.

## Feste Regeln (im Code, nicht konfigurierbar)
1. **Zentrale Profile sind über MCP unveränderlich.** `enrichment_update_profile` legt ausschließlich ein neues Profil mit neuer ID an; eine bestehende (eingebaute oder eigene) ID wird abgelehnt. Änderungen an einer bestehenden Regel gehören in die Definition des Catalogs (`catalog_update`). `catalog_update`/`catalog_rollback` schreiben nie in `enrichment_profiles`; Verweise `profile` müssen auf bestehende Version zeigen.
2. **Schreibend nur mit persönlichem Token** eines Administrators (Rolle `workload.manage` beim Ausstellen); OAuth-Clients erhalten `catalog:admin` nie.
3. **Versionskontrolle:** `catalog_update`/`catalog_rollback` verlangen `baseVersion`; bei Abweichung Konflikt. Jede Änderung ist eine neue Catalog-Version (Rollback möglich).
4. **Audit:** jeder Aufruf wie bisher (`mcp.call`) plus je Schreibaktion `mcp.write.<werkzeug>` mit Catalog/Profil und Version.
5. **Keine Aktivierung:** neue Quellen und Regeln starten deaktiviert, der Aktivstatus bestehender bleibt; der Server ruft nie fremde Adressen ab (`enrichment_test` löst einen Probe-Lauf am Agent aus, Ergebnis über `enrichment_status`).
6. `catalog_lookup`/`catalog_search` lesen nur gespeicherte Daten öffentlicher Catalogs.

## Grenzen
`enrichment_test` braucht eine aktive Runtime; es gibt keinen Diff-Viewer außer dem Textvergleich; private Catalogs sind für Lookup/Suche ausgeschlossen, für Validate/Diff/Update aber als Admin erreichbar.
