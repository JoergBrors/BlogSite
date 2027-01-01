# ADR-CONNECT-022 – Granulare administrative OAuth-Scopes und Regelanträge
Status: vorgeschlagen (2027-01-01). Bezug: ADR-CONNECT-010..012, ADR-CONNECT-020 (Scope-Verwaltung), ADR-CATALOG-024 (Anreicherung), ADR-CATALOG-030 (Engineering, Freigabe im Cockpit).

## Anlass
Ein Administrator mit den Rollen BlogSite.Admin, McpAdmin, SecurityAdmin und WorkloadAdmin erhielt über OAuth nur `articles:read`, `drafts:write` und `engineering:propose`. `catalog:admin` ist bewusst persönlichen Tokens vorbehalten. Über OAuth war damit weder das Prüfen noch das Beantragen einzelner Anreicherungsregeln möglich. Zusätzlich verwarf `catalog_update` beantragte Aktivierungszustände neuer Regeln stillschweigend.

## Entscheidung
1. **Zwei neue, freigabepflichtige Teil-Scopes** statt eines Sammelrechts: `catalog:review` (nur lesende Prüfwerkzeuge: validate, diff, lookup, search, enrichment_validate, enrichment_status) und `enrichment:propose` (Regelanträge). Beide stehen in `Profiles::CLIENT_APPROVED` und `PRIVILEGED`, werden nie ungefragt angeboten und verlangen die Rolle `workload.manage`.
2. **Wirksame Rechte = Rolle des Benutzers ∩ Freigabe des Clients ∩ angeforderter Scope ∩ ausdrückliche Zustimmung.** Die Freigabe je Client steht in `mcp_clients.admin_scopes` (Migration 071) und wird im Cockpit „MCP-Plattform“ gesetzt (Rolle `workload.manage`, Audit `mcp.client.admin_scopes`). Die Zustimmungsseite bietet jeden Scope einzeln an (`extra_engineering`, `extra_admin[]`); ohne Häkchen gibt es ihn nicht. Entzug einer Freigabe widerruft sofort die Tokens mit diesem Scope; auch Refresh und Code-Einlösung prüfen die Freigabe erneut.
3. **`catalog:admin` bleibt persönlich** (`PERSONAL_ONLY`) und schließt die beiden neuen Scopes ein (`Profiles::SCOPE_IMPLIES`); bestehende persönliche Tokens und Clients bleiben kompatibel. Schreibende Werkzeuge (`catalog_update`, `catalog_rollback`, `enrichment_update_profile`, `enrichment_test`) laufen weiter nie über OAuth.
4. **`enrichment_rule_propose`** (Aktionen `optimize`, `activate`, `deactivate`, `rollback`) ändert nichts am Catalog. Es erzeugt einen Engineering-Entwurf mit genau einer geänderten Regel, gebunden an Catalog, `baseVersion` und Konfigurations-Hash, mit Konfigurationsbericht (Aktivierungswirkung als `unknown`, nie als bestanden) und idempotencyKey. Aktivierung gibt nur ein Administrator im Cockpit frei; die Freigabe prüft Hash und Version (`version_conflict`, wenn der Catalog inzwischen geändert wurde) und übernimmt die Aktivierungszustände der Regeln atomar mit der neuen Revision. Ein Antrag schaltet nie den Catalog selbst frei.
5. **`catalog_update`** meldet nicht angewendete Aktivierungswünsche neuer Regeln ausdrücklich (`activationNotApplied`) statt sie zu verwerfen.
6. **Öffentlicher MCP** bleibt unverändert schreibgeschützt; keines der Werkzeuge steht in seiner Allowlist.
7. **Diagnose:** `mcp_diagnose` nennt je fehlendem Scope die nötige App-Rolle und die fehlende Client-Freigabe; Token, Secrets und Hashes erscheinen nicht. Audit (`mcp.rule_propose`, `mcp.client.admin_scopes`) enthält keine Geheimnisse.

## Folgen
- Migration 071 (additiv): `mcp_clients.admin_scopes`, `eng_drafts.base_version`, `eng_drafts.proposal`.
- Bestehende OAuth-Clients haben keine Teil-Scopes, bis ein Administrator sie freigibt. Nichts wird automatisch erweitert.
- Nicht geprüft: echte Anmeldung über Entra ID, ChatGPT/Claude als Clients, Produktivdaten. Getestet ist nur mit synthetischen Daten.
