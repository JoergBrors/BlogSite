# ADR-CATALOG-002 – Template-Bibliothek und Quellenprüfung
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Zwölf mitgelieferte Vorlagen liegen als `catalogs/templates/*.catalog.json` im Release (Security Radar, Microsoft Azure, Microsoft 365, Apple & macOS, Identity & Endpoint, Artificial Intelligence, Tech Communities, DevOps & Open Source, Multi-Cloud, Compliance & Datenschutz, Networking & Infrastructure, Developer Technologies). Sie sind nur Angebote: „Übernehmen“ legt einen **deaktivierten** Catalog mit **deaktivierten** Quellen an (`CatalogRepository::templates()` prüft jede Vorlage gegen das Schema).
- **Nur real geprüfte Quellen.** `tools/catalog-templates/check-sources.mjs` ruft jede Kandidaten-URL mit der Parser-Engine des Agents ab; `build.mjs` übernimmt nur Quellen mit Status ok und mindestens einem Eintrag und erzeugt Vorlagen sowie `docs/CATALOG-SOURCES.md` (Status je Quelle, Befund für nicht übernommene, Begründung für bewusst fehlende Quellen). Die Prüfung ist eine Momentaufnahme; BlogSites laufende Prüfung (Health-Check, Schema-Drift, Aktualität) bleibt maßgeblich.
- Das Microsoft-365-Message-Center ist ausschließlich ein privater Catalog (Graph, mandantenspezifisch) und nicht enthalten. Community-Quellen sind als `trust: community` markiert (Hinweise, keine bestätigten Fakten).
- Beim Prüfen gefundene und behobene Fehler: der SSRF-Schutz sperrte das gesamte 192.0.0.0/16 (öffentliche WordPress-Adressen 192.0.78.x); gesperrt sind nun nur 192.0.0.0/24 und 192.0.2.0/24. Der Abruf dekomprimiert gzip/deflate/br mit Ausgabegrenze (manche Server komprimieren ungefragt).

Tests: `CatalogTest::testShippedTemplatesAreValidInactiveAndFree`, `agent/test/gateway.test.mjs`.
