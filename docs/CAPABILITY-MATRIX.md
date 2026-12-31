# Capability-Gesamtmatrix

Stand: Commit `793a7e0fca6a1baef0aa79f4b19b87c694a84223`, Arbeitsbaum `dirty:ea37abf259cdd011`, Fixture-Version `436a174358c6c06d`. **Nur PASS zählt als bestanden. FAIL, SKIP, BLOCKED, MANUAL, READY, STALE und NOT_RUN werden getrennt ausgewiesen.** Ergebnisse, die nicht zu diesem Stand gehören, stehen als STALE.

## Zusammenfassung

- Capabilities: **100** · Implementierung: implemented 96, not_implemented 1, partial 1, planned 2
- Verifikation (aus Gruppenergebnissen): STALE 99, NOT_RUN 1
- Nachweisarten (Capabilities mit …): Unit/Integration 100, Replay 14, Browser 0, Live 0
- Findings: 40 (offen 6, behoben 31)

## Testgruppen

| Gruppe | Status | PASS | FAIL | SKIP | BLOCKED | Lauf-ID | Hinweis |
|---|---|---|---|---|---|---|---|
| Discovery Coverage (`discovery`) | STALE (war PASS) | 24 | 0 | 0 | 0 | 33c9ee1a |  |
| HTML Fetch (`html`) | STALE (war PASS) | 34 | 0 | 0 | 0 | 33c9ee1a |  |
| HTTP Fetch (`http`) | STALE (war PASS) | 37 | 0 | 0 | 0 | 33c9ee1a |  |
| Source Parser (`parser`) | STALE (war PASS) | 34 | 0 | 0 | 0 | 33c9ee1a |  |
| JSON Mapping (`mapping`) | STALE (war PASS) | 41 | 0 | 0 | 0 | 33c9ee1a |  |
| Enrichment Provider (`provider`) | STALE (war PASS) | 115 | 0 | 0 | 0 | 33c9ee1a |  |
| Deep Link Fetch (`deeplink`) | STALE (war PASS) | 20 | 0 | 0 | 0 | 33c9ee1a |  |
| Master Profiles (`master`) | STALE (war PASS) | 30 | 0 | 0 | 0 | 33c9ee1a |  |
| Knowledge Store (`knowledge`) | STALE (war PASS) | 54 | 0 | 0 | 0 | 33c9ee1a |  |
| MCP Full Coverage (`mcp`) | STALE (war PASS) | 23 | 0 | 0 | 0 | 33c9ee1a |  |
| LLM Payload (`llm`) | STALE (war PASS) | 104 | 0 | 0 | 0 | 33c9ee1a |  |
| Security Regression (`security`) | STALE (war PASS) | 41 | 0 | 0 | 0 | 33c9ee1a |  |
| Migration (`migration`) | STALE (war PASS) | 16 | 0 | 0 | 0 | 33c9ee1a |  |
| Fault Injection (`faults`) | STALE (war PASS) | 25 | 0 | 0 | 0 | 33c9ee1a |  |
| Production Replay (`replay`) | STALE (war BLOCKED) | 527 | 0 | 0 | 5 | 33c9ee1a | node tools/capabilities/run-chains.mjs: 5 Prüfungen blockiert (Voraussetzung fehlt, zählen nicht als bestanden) |
| Autonomous Catalog Engineering (`engineering`) | STALE (war PASS) | 110 | 0 | 0 | 0 | 3d6f4b18 |  |
| Engineering E2E (lokaler MCP-Transport, Cockpit-Browser) (`engineering-e2e`) | STALE (war PASS) | 41 | 0 | 0 | 0 | 3d6f4b18 |  |
| Testauswertung (Selbsttest) (`evaluation`) | STALE (war PASS) | 17 | 0 | 0 | 0 | 33c9ee1a |  |
| Local E2E (`e2e`) | NOT_RUN | – | – | – | – | – |  |
| Cloud/Staging E2E (`cloud`) | STALE (war BLOCKED) | 0 | 0 | 0 | 1 | 33c9ee1a | node tools/capabilities/staging-readiness.mjs: Voraussetzung fehlt |
| Full Regression (`full`) | STALE (war PASS) | 1445 | 0 | 0 | 0 | 33c9ee1a |  |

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
| source.type.rss | implemented | STALE | unit_integration | – |
| source.type.atom | implemented | STALE | unit_integration | – |
| source.type.json | implemented | STALE | unit_integration | F-02 |
| source.type.csv | implemented | STALE | unit_integration | – |
| source.type.html | not_implemented | STALE | unit_integration | – |
| source.type.opml | partial | STALE | unit_integration | – |
| enrichment.provider.article_url | implemented | STALE | unit_integration, replay | F-14 |
| enrichment.provider.reference_url | implemented | STALE | unit_integration | – |
| enrichment.provider.json_api | implemented | STALE | unit_integration | – |
| enrichment.provider.legacy_lookup | implemented | STALE | unit_integration, replay | F-13 |
| enrichment.profile.apple-updates | implemented | STALE | unit_integration, replay | – |
| enrichment.profile.article-reader | implemented | STALE | unit_integration | – |
| enrichment.profile.cve-intelligence | implemented | STALE | unit_integration | – |
| enrichment.profile.generic-json-api | implemented | STALE | unit_integration | – |
| enrichment.profile.legal-research | planned | STALE | unit_integration | – |
| enrichment.profile.microsoft-cloud | implemented | STALE | unit_integration | – |
| enrichment.profile.research-papers | planned | STALE | unit_integration | – |
| enrichment.profile.threat-research | implemented | STALE | unit_integration | – |
| lookup.keytype.cve | implemented | STALE | unit_integration, replay | F-12 |
| lookup.keytype.ghsa | implemented | STALE | unit_integration | – |
| lookup.keytype.adv | implemented | STALE | unit_integration | – |
| filter.op.contains | implemented | STALE | unit_integration | – |
| filter.op.not_contains | implemented | STALE | unit_integration | – |
| filter.op.equals | implemented | STALE | unit_integration | – |
| filter.op.word | implemented | STALE | unit_integration | – |
| deeplink.type.html | implemented | STALE | unit_integration | – |
| deeplink.type.json | implemented | STALE | unit_integration | – |
| deeplink.type.text | implemented | STALE | unit_integration | – |
| deeplink.type.markdown | implemented | STALE | unit_integration | – |
| mcp.tool.article_search | implemented | STALE | unit_integration | – |
| mcp.tool.article_get_public | implemented | STALE | unit_integration | – |
| mcp.tool.article_list_topics | implemented | STALE | unit_integration | – |
| mcp.tool.job_get_status | implemented | STALE | unit_integration | – |
| mcp.tool.job_get_result | implemented | STALE | unit_integration | – |
| mcp.tool.article_create_draft | implemented | STALE | unit_integration | – |
| mcp.tool.article_list_categories | implemented | STALE | unit_integration | – |
| mcp.tool.article_request_revision | implemented | STALE | unit_integration | – |
| mcp.tool.article_request_review | implemented | STALE | unit_integration | – |
| mcp.tool.media_upload | implemented | STALE | unit_integration | – |
| mcp.tool.media_upload_file | implemented | STALE | unit_integration | – |
| mcp.tool.media_probe_file | implemented | STALE | unit_integration | – |
| mcp.tool.media_select | implemented | STALE | unit_integration | – |
| mcp.tool.media_probe_widget | implemented | STALE | unit_integration | – |
| mcp.tool.media_upload_widget | implemented | STALE | unit_integration | – |
| mcp.tool.media_list | implemented | STALE | unit_integration | – |
| mcp.tool.article_set_cover_image | implemented | STALE | unit_integration | – |
| mcp.tool.article_attach_media | implemented | STALE | unit_integration | – |
| mcp.tool.research_list_components | implemented | STALE | unit_integration, replay | – |
| mcp.tool.research_get_knowledge | implemented | STALE | unit_integration, replay | – |
| mcp.tool.knowledge_get_item | implemented | STALE | unit_integration, replay | – |
| mcp.tool.knowledge_search_documents | implemented | STALE | unit_integration | – |
| mcp.tool.knowledge_get_document | implemented | STALE | unit_integration | – |
| mcp.tool.research_request_run | implemented | STALE | unit_integration | – |
| mcp.tool.enrichment_list_profiles | implemented | STALE | unit_integration, replay | – |
| mcp.tool.enrichment_get_profile | implemented | STALE | unit_integration, replay | – |
| mcp.tool.catalog_capabilities | implemented | STALE | unit_integration | – |
| mcp.tool.engineering_start | implemented | STALE | unit_integration | – |
| mcp.tool.engineering_list | implemented | STALE | unit_integration | – |
| mcp.tool.engineering_adopt | implemented | STALE | unit_integration | – |
| mcp.tool.engineering_dispatch | implemented | STALE | unit_integration | – |
| mcp.tool.engineering_overview | implemented | STALE | unit_integration | – |
| mcp.tool.engineering_status | implemented | STALE | unit_integration | – |
| mcp.tool.source_probe | implemented | STALE | unit_integration | – |
| mcp.tool.source_probe_result | implemented | STALE | unit_integration | – |
| mcp.tool.draft_save | implemented | STALE | unit_integration | – |
| mcp.tool.draft_get | implemented | STALE | unit_integration | – |
| mcp.tool.draft_list | implemented | STALE | unit_integration | – |
| mcp.tool.draft_validate | implemented | STALE | unit_integration | – |
| mcp.tool.draft_diff | implemented | STALE | unit_integration | – |
| mcp.tool.draft_submit | implemented | STALE | unit_integration | – |
| mcp.tool.engineering_resume | implemented | STALE | unit_integration | – |
| mcp.tool.engineering_cancel | implemented | STALE | unit_integration | – |
| mcp.tool.quality_report_get | implemented | STALE | unit_integration | – |
| mcp.tool.catalog_list | implemented | STALE | unit_integration, replay | F-01 |
| mcp.tool.catalog_get | implemented | STALE | unit_integration, replay | – |
| mcp.tool.enrichment_propose_profile | implemented | STALE | unit_integration | – |
| mcp.tool.catalog_propose_change | implemented | STALE | unit_integration | – |
| mcp.tool.catalog_validate | implemented | STALE | unit_integration | – |
| mcp.tool.catalog_diff | implemented | STALE | unit_integration | – |
| mcp.tool.catalog_update | implemented | STALE | unit_integration | – |
| mcp.tool.catalog_rollback | implemented | STALE | unit_integration | – |
| mcp.tool.catalog_lookup | implemented | STALE | unit_integration | – |
| mcp.tool.catalog_search | implemented | STALE | unit_integration | – |
| mcp.tool.enrichment_validate | implemented | STALE | unit_integration | – |
| mcp.tool.enrichment_update_profile | implemented | STALE | unit_integration | – |
| mcp.tool.enrichment_test | implemented | STALE | unit_integration | – |
| mcp.tool.enrichment_status | implemented | STALE | unit_integration | – |
| mcp.tool.research_admin_list_articles | implemented | STALE | unit_integration | – |
| mcp.tool.research_admin_get_article | implemented | STALE | unit_integration | – |
| mcp.tool.research_admin_get_component | implemented | STALE | unit_integration | – |
| mcp.tool.research_admin_update_component | implemented | STALE | unit_integration | – |
| mcp.tool.job_cancel | implemented | STALE | unit_integration | – |
| llm.adapter.anthropic | implemented | STALE | unit_integration, replay | – |
| llm.adapter.azure | implemented | STALE | unit_integration | – |
| llm.adapter.direct | implemented | STALE | unit_integration | – |
| llm.adapter.google | implemented | STALE | unit_integration | – |
| llm.adapter.mock | implemented | STALE | unit_integration | – |
| llm.adapter.openai | implemented | STALE | unit_integration, replay | – |
| platform.migrations | implemented | STALE | unit_integration, replay | F-16 |
| platform.admin.templates | implemented | NOT_RUN | unit_integration | – |
