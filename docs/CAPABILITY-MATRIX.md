# Capability-Gesamtmatrix

Stand: Commit `780d6039ef1276c9b6898db054bcd8a833c4e74c`, Arbeitsbaum `clean`, Fixture-Version `436a174358c6c06d`. **Nur PASS zählt als bestanden. FAIL, SKIP, BLOCKED, MANUAL, READY, STALE und NOT_RUN werden getrennt ausgewiesen.** Ergebnisse, die nicht zu diesem Stand gehören, stehen als STALE.

## Zusammenfassung

- Capabilities: **82** · Implementierung: implemented 78, not_implemented 1, partial 1, planned 2
- Verifikation (aus Gruppenergebnissen): PASS 67, BLOCKED 14, NOT_RUN 1
- Nachweisarten (Capabilities mit …): Unit/Integration 82, Replay 14, Browser 0, Live 0
- Findings: 40 (offen 6, behoben 31)

## Testgruppen

| Gruppe | Status | PASS | FAIL | SKIP | BLOCKED | Lauf-ID | Hinweis |
|---|---|---|---|---|---|---|---|
| Discovery Coverage (`discovery`) | PASS | 24 | 0 | 0 | 0 | 33c9ee1a |  |
| HTML Fetch (`html`) | PASS | 34 | 0 | 0 | 0 | 33c9ee1a |  |
| HTTP Fetch (`http`) | PASS | 37 | 0 | 0 | 0 | 33c9ee1a |  |
| Source Parser (`parser`) | PASS | 34 | 0 | 0 | 0 | 33c9ee1a |  |
| JSON Mapping (`mapping`) | PASS | 41 | 0 | 0 | 0 | 33c9ee1a |  |
| Enrichment Provider (`provider`) | PASS | 115 | 0 | 0 | 0 | 33c9ee1a |  |
| Deep Link Fetch (`deeplink`) | PASS | 20 | 0 | 0 | 0 | 33c9ee1a |  |
| Master Profiles (`master`) | PASS | 30 | 0 | 0 | 0 | 33c9ee1a |  |
| Knowledge Store (`knowledge`) | PASS | 54 | 0 | 0 | 0 | 33c9ee1a |  |
| MCP Full Coverage (`mcp`) | PASS | 23 | 0 | 0 | 0 | 33c9ee1a |  |
| LLM Payload (`llm`) | PASS | 104 | 0 | 0 | 0 | 33c9ee1a |  |
| Security Regression (`security`) | PASS | 41 | 0 | 0 | 0 | 33c9ee1a |  |
| Migration (`migration`) | PASS | 16 | 0 | 0 | 0 | 33c9ee1a |  |
| Fault Injection (`faults`) | PASS | 25 | 0 | 0 | 0 | 33c9ee1a |  |
| Production Replay (`replay`) | BLOCKED | 527 | 0 | 0 | 5 | 33c9ee1a | node tools/capabilities/run-chains.mjs: 5 Prüfungen blockiert (Voraussetzung fehlt, zählen nicht als bestanden) |
| Testauswertung (Selbsttest) (`evaluation`) | PASS | 17 | 0 | 0 | 0 | 33c9ee1a |  |
| Local E2E (`e2e`) | NOT_RUN | – | – | – | – | – |  |
| Cloud/Staging E2E (`cloud`) | BLOCKED | 0 | 0 | 0 | 1 | 33c9ee1a | node tools/capabilities/staging-readiness.mjs: Voraussetzung fehlt |
| Full Regression (`full`) | PASS | 1445 | 0 | 0 | 0 | 33c9ee1a |  |

Hinweis: „Full Regression“ und „Production Replay“ überlappen thematische Gruppen; ihre Zähler dürfen **nicht** mit den Gruppenzählern addiert werden.

## Regelketten (Replay)

| Kette | Status | PASS | FAIL | blockierte Prüfungen |
|---|---|---|---|---|
| A Security Intelligence | PASS | 390 | 0 | 5 |
| D Commvault | PASS | 61 | 0 | 0 |
| E Apple | PASS | 76 | 0 | 0 |

## Capabilities

| Capability | Implementierung | Verifikation | Nachweis | offene Findings |
|---|---|---|---|---|
| source.type.rss | implemented | PASS | unit_integration | – |
| source.type.atom | implemented | PASS | unit_integration | – |
| source.type.json | implemented | PASS | unit_integration | F-02 |
| source.type.csv | implemented | PASS | unit_integration | – |
| source.type.html | not_implemented | PASS | unit_integration | – |
| source.type.opml | partial | PASS | unit_integration | – |
| enrichment.provider.article_url | implemented | BLOCKED | unit_integration, replay | F-14 |
| enrichment.provider.reference_url | implemented | PASS | unit_integration | – |
| enrichment.provider.json_api | implemented | PASS | unit_integration | – |
| enrichment.provider.legacy_lookup | implemented | BLOCKED | unit_integration, replay | F-13 |
| enrichment.profile.apple-updates | implemented | BLOCKED | unit_integration, replay | – |
| enrichment.profile.article-reader | implemented | PASS | unit_integration | – |
| enrichment.profile.cve-intelligence | implemented | PASS | unit_integration | – |
| enrichment.profile.generic-json-api | implemented | PASS | unit_integration | – |
| enrichment.profile.legal-research | planned | PASS | unit_integration | – |
| enrichment.profile.microsoft-cloud | implemented | PASS | unit_integration | – |
| enrichment.profile.research-papers | planned | PASS | unit_integration | – |
| enrichment.profile.threat-research | implemented | PASS | unit_integration | – |
| lookup.keytype.cve | implemented | BLOCKED | unit_integration, replay | F-12 |
| lookup.keytype.ghsa | implemented | PASS | unit_integration | – |
| lookup.keytype.adv | implemented | PASS | unit_integration | – |
| filter.op.contains | implemented | PASS | unit_integration | – |
| filter.op.not_contains | implemented | PASS | unit_integration | – |
| filter.op.equals | implemented | PASS | unit_integration | – |
| filter.op.word | implemented | PASS | unit_integration | – |
| deeplink.type.html | implemented | PASS | unit_integration | – |
| deeplink.type.json | implemented | PASS | unit_integration | – |
| deeplink.type.text | implemented | PASS | unit_integration | – |
| deeplink.type.markdown | implemented | PASS | unit_integration | – |
| mcp.tool.article_search | implemented | PASS | unit_integration | – |
| mcp.tool.article_get_public | implemented | PASS | unit_integration | – |
| mcp.tool.article_list_topics | implemented | PASS | unit_integration | – |
| mcp.tool.job_get_status | implemented | PASS | unit_integration | – |
| mcp.tool.job_get_result | implemented | PASS | unit_integration | – |
| mcp.tool.article_create_draft | implemented | PASS | unit_integration | – |
| mcp.tool.article_list_categories | implemented | PASS | unit_integration | – |
| mcp.tool.article_request_revision | implemented | PASS | unit_integration | – |
| mcp.tool.article_request_review | implemented | PASS | unit_integration | – |
| mcp.tool.media_upload | implemented | PASS | unit_integration | – |
| mcp.tool.media_upload_file | implemented | PASS | unit_integration | – |
| mcp.tool.media_probe_file | implemented | PASS | unit_integration | – |
| mcp.tool.media_select | implemented | PASS | unit_integration | – |
| mcp.tool.media_probe_widget | implemented | PASS | unit_integration | – |
| mcp.tool.media_upload_widget | implemented | PASS | unit_integration | – |
| mcp.tool.media_list | implemented | PASS | unit_integration | – |
| mcp.tool.article_set_cover_image | implemented | PASS | unit_integration | – |
| mcp.tool.article_attach_media | implemented | PASS | unit_integration | – |
| mcp.tool.research_list_components | implemented | BLOCKED | unit_integration, replay | – |
| mcp.tool.research_get_knowledge | implemented | BLOCKED | unit_integration, replay | – |
| mcp.tool.knowledge_get_item | implemented | BLOCKED | unit_integration, replay | – |
| mcp.tool.knowledge_search_documents | implemented | PASS | unit_integration | – |
| mcp.tool.knowledge_get_document | implemented | PASS | unit_integration | – |
| mcp.tool.research_request_run | implemented | PASS | unit_integration | – |
| mcp.tool.enrichment_list_profiles | implemented | BLOCKED | unit_integration, replay | – |
| mcp.tool.enrichment_get_profile | implemented | BLOCKED | unit_integration, replay | – |
| mcp.tool.catalog_list | implemented | BLOCKED | unit_integration, replay | F-01 |
| mcp.tool.catalog_get | implemented | BLOCKED | unit_integration, replay | – |
| mcp.tool.enrichment_propose_profile | implemented | PASS | unit_integration | – |
| mcp.tool.catalog_propose_change | implemented | PASS | unit_integration | – |
| mcp.tool.catalog_validate | implemented | PASS | unit_integration | – |
| mcp.tool.catalog_diff | implemented | PASS | unit_integration | – |
| mcp.tool.catalog_update | implemented | PASS | unit_integration | – |
| mcp.tool.catalog_rollback | implemented | PASS | unit_integration | – |
| mcp.tool.catalog_lookup | implemented | PASS | unit_integration | – |
| mcp.tool.catalog_search | implemented | PASS | unit_integration | – |
| mcp.tool.enrichment_validate | implemented | PASS | unit_integration | – |
| mcp.tool.enrichment_update_profile | implemented | PASS | unit_integration | – |
| mcp.tool.enrichment_test | implemented | PASS | unit_integration | – |
| mcp.tool.enrichment_status | implemented | PASS | unit_integration | – |
| mcp.tool.research_admin_list_articles | implemented | PASS | unit_integration | – |
| mcp.tool.research_admin_get_article | implemented | PASS | unit_integration | – |
| mcp.tool.research_admin_get_component | implemented | PASS | unit_integration | – |
| mcp.tool.research_admin_update_component | implemented | PASS | unit_integration | – |
| mcp.tool.job_cancel | implemented | PASS | unit_integration | – |
| llm.adapter.anthropic | implemented | BLOCKED | unit_integration, replay | – |
| llm.adapter.azure | implemented | PASS | unit_integration | – |
| llm.adapter.direct | implemented | PASS | unit_integration | – |
| llm.adapter.google | implemented | PASS | unit_integration | – |
| llm.adapter.mock | implemented | PASS | unit_integration | – |
| llm.adapter.openai | implemented | BLOCKED | unit_integration, replay | – |
| platform.migrations | implemented | BLOCKED | unit_integration, replay | F-16 |
| platform.admin.templates | implemented | NOT_RUN | unit_integration | – |
