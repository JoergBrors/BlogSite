# BlogSite – verbindliche Entwicklungsregeln

Die Design-ADRs unter [docs/adr](docs/adr/README.md), das [Designsystem](docs/DESIGN-SYSTEM.md) und die [Abnahmekriterien](docs/DESIGN-ACCEPTANCE.md) sind für alle Frontend-Änderungen verbindlich. MUSS-Anforderungen sind abnahmekritisch. Abweichungen erfordern eine neue, ausdrücklich genehmigte ADR. Bei jeder Änderung betroffene ADRs und Tests dokumentieren.

Desktop und Mobile eigenständig optimieren; kurze Mauswege, Tastaturbedienung und Lesbarkeit priorisieren. PHP/MariaDB auf STRATO ohne dauerhaften Prozess; keine privaten Inhalte im Klartext auf dem Host oder im Cache. Keine Live-Deployments ohne ausdrückliche Freigabe.

## Plattform-Grundsätze (MCP/Agenten)
- Discovery, Selection, Validation, Read-only zuerst, Reuse First: vorhandene Bausteine nutzen, nichts doppelt bauen.
- Security by Default: Secrets, private Schlüssel und Klartextentwürfe nie auf STRATO oder in Azure; Agenten/MCP veröffentlichen nie. Einzige dokumentierte Ausnahme: Ergebnisse öffentlicher MCP-Aufträge, solange die Verschlüsselung der Gruppe ausgeschaltet ist (ADR-CONNECT-013, jederzeit wieder einschaltbar).
- Simplicity by Design: kein Dauerprozess auf STRATO, keine eigene Kryptografie, keine schweren SDKs.
- Catalogs: Definitionen sind Daten ohne Zugangsdaten/Code, Import aktiviert nie, Abruf nur am Agent, Klartext-Ergebnisse zentral nur für öffentliche Catalogs ([Catalog-Stand](docs/CATALOG-PLAN.md), ADR-CATALOG-001..011; Anreicherung/SchemaVersion 2: ADR-CATALOG-024, [Stand und Betrieb](docs/CATALOG-ENRICHMENT.md)).
- Details: [MCP-Plattformplan](docs/MCP-PLATFORM-PLAN.md), ADR-CONNECT-010..012, ADR-INFRA-008/009, ADR-PLATFORM-011/012.
