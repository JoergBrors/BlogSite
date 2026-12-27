# ADR-CATALOG-006 – Import, Export und Versionierung
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- **Formate:** JSON ist das verbindliche Austauschformat (`.catalog.json`, `schemaVersion: 1`; Bundle `{"schemaVersion":1,"catalogs":[…]}`, höchstens 30). Zusätzlich OPML (nur Feeds, https) und CSV (`url,name,typ,vertrauen`; mit Schutz gegen Formel-Injektion beim Export). YAML und Marketplace/GitHub-Sync sind nicht Teil dieser Stufe.
- **Ablauf:** Datei oder eingefügter Text → **Vorschau** (nichts wird gespeichert; Änderungsvergleich, Warnungen) → Import. Modi: *Neu installieren*, *Als Kopie anlegen*, *Bestehenden aktualisieren* (Quellen mit gleicher ID behalten ihren Aktiv-Status, Neues startet deaktiviert, Wegfallendes wird angezeigt) und *Neue Quellen übernehmen* (Merge: nur unbekannte Adressen, Bestehendes bleibt unverändert). Jede Speicherung ist eine neue, rückholbare Version (Tab „Versionen“).
- **Sicherheit (verbindlich):** Ein Import aktiviert nie etwas – Catalog und alle Quellen sind danach deaktiviert. Zugangsdaten, Skript-/Befehlsfelder und unbekannte Verarbeitungsbausteine lehnt das Schema ab (`CatalogSchema`); MCP-Berechtigungen sind kein Teil eines Catalogs. OPML mit DOCTYPE/ENTITY wird abgelehnt (kein XXE, `LIBXML_NONET`), Größe ≤ 300 KB, höchstens 50 Quellen je OPML/CSV. Alle Aktionen laufen mit CSRF, Rollenprüfung, Rate-Limit und Audit (`catalog.import`, `catalog.export`, `catalog.exportall`).
- **Export:** je Catalog als JSON, OPML oder CSV sowie alle Catalogs als Bundle; Definitionen enthalten konstruktionsbedingt keine Zugangsdaten. Reservierte Catalog-IDs: `export`, `import`, `bundle`.

Code: `src/Catalog/CatalogImport.php`, `CatalogRoutes.php`, `templates/catalog-import.php`. Tests: `tests/Unit/CatalogImportTest.php`.
