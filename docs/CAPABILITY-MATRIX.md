# Capability-Gesamtmatrix

Stand: Commit `3c468d8cae76e53d33cf05284ee3ba3c86b79098`, Arbeitsbaum `dirty:900716e4ad259b5f`, Fixture-Version `436a174358c6c06d`. **Nur PASS zählt als bestanden. FAIL, SKIP, BLOCKED, MANUAL, READY, STALE und NOT_RUN werden getrennt ausgewiesen.** Ergebnisse, die nicht zu diesem Stand gehören, stehen als STALE.

## Zusammenfassung

- Capabilities: **112** · Implementierung: implemented 108, not_implemented 1, partial 1, planned 2
- Verifikation (aus Gruppenergebnissen): PASS 98, BLOCKED 14
- Nachweisarten (Capabilities mit …): Unit/Integration 112, Replay 14, Browser 0, Live 0
- Findings: 47 (offen 2, behoben 41)

## Testgruppen

| Gruppe | Status | PASS | FAIL | SKIP | BLOCKED | Lauf-ID | Hinweis |
|---|---|---|---|---|---|---|---|
| Discovery Coverage (`discovery`) | PASS | 24 | 0 | 0 | 0 | 2014beca |  |
| HTML Fetch (`html`) | PASS | 34 | 0 | 0 | 0 | 2014beca |  |
| HTTP Fetch (`http`) | PASS | 37 | 0 | 0 | 0 | 2014beca |  |
| Source Parser (`parser`) | PASS | 34 | 0 | 0 | 0 | 2014beca |  |
| JSON Mapping (`mapping`) | PASS | 41 | 0 | 0 | 0 | 2014beca |  |
| Enrichment Provider (`provider`) | PASS | 115 | 0 | 0 | 0 | 2014beca |  |
| Deep Link Fetch (`deeplink`) | PASS | 20 | 0 | 0 | 0 | 2014beca |  |
| Master Profiles (`master`) | PASS | 30 | 0 | 0 | 0 | 2014beca |  |
| Knowledge Store (`knowledge`) | PASS | 54 | 0 | 0 | 0 | 2014beca |  |
| MCP Full Coverage (`mcp`) | PASS | 23 | 0 | 0 | 0 | 2014beca |  |
| LLM Payload (`llm`) | PASS | 104 | 0 | 0 | 0 | 2014beca |  |
| Security Regression (`security`) | PASS | 41 | 0 | 0 | 0 | 2014beca |  |
| Migration (`migration`) | PASS | 16 | 0 | 0 | 0 | 2014beca |  |
| Fault Injection (`faults`) | PASS | 25 | 0 | 0 | 0 | 2014beca |  |
| Production Replay (`replay`) | BLOCKED | 527 | 0 | 0 | 5 | 2014beca | node tools/capabilities/run-chains.mjs: 5 Prüfungen blockiert (Voraussetzung fehlt, zählen nicht als bestanden) |
| Autonomous Catalog Engineering (`engineering`) | PASS | 130 | 0 | 0 | 0 | 2014beca |  |
| Engineering E2E (lokaler MCP-Transport, Cockpit-Browser) (`engineering-e2e`) | PASS | 83 | 0 | 0 | 0 | 2014beca |  |
| MCP Scope Management (Profile, OAuth, Setup, Diagnose, Browser-E2E) (`mcp-scope`) | PASS | 176 | 0 | 0 | 0 | 2014beca |  |
| Testauswertung (Selbsttest) (`evaluation`) | PASS | 17 | 0 | 0 | 0 | 2014beca |  |
| Verlustfreier Artikelabruf (Public MCP, Public REST, geschützter MCP; lokal simuliert) (`article-content`) | PASS | 27 | 0 | 0 | 0 | 2014beca |  |
| Local E2E (`e2e`) | MANUAL | 0 | 0 | 0 | 0 | 2014beca |  |
| Cloud/Staging E2E (`cloud`) | BLOCKED | 0 | 0 | 0 | 1 | 2014beca | node tools/capabilities/staging-readiness.mjs: Voraussetzung fehlt |
| Full Regression (`full`) | PASS | 1625 | 0 | 0 | 0 | 2014beca |  |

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
| enrichment.provider.legacy_lookup | implemented | BLOCKED | unit_integration, replay | – |
| enrichment.profile.apple-updates | implemented | BLOCKED | unit_integration, replay | – |
| enrichment.profile.article-reader | implemented | PASS | unit_integration | – |
| enrichment.profile.cve-intelligence | implemented | PASS | unit_integration | – |
| enrichment.profile.generic-json-api | implemented | PASS | unit_integration | – |
| enrichment.profile.legal-research | planned | PASS | unit_integration | – |
| enrichment.profile.microsoft-cloud | implemented | PASS | unit_integration | – |
| enrichment.profile.research-papers | planned | PASS | unit_integration | – |
| enrichment.profile.threat-research | implemented | PASS | unit_integration | – |
| lookup.keytype.cve | implemented | BLOCKED | unit_integration, replay | – |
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
| mcp.tool.article_get_content | implemented | PASS | unit_integration | – |
| mcp.tool.article_get_outline | implemented | PASS | unit_integration | – |
| mcp.tool.article_get_section | implemented | PASS | unit_integration | – |
| mcp.tool.article_get_sources | implemented | PASS | unit_integration | – |
| mcp.tool.article_get_media | implemented | PASS | unit_integration | – |
| mcp.tool.article_get_version | implemented | PASS | unit_integration | – |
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
| mcp.tool.mcp_diagnose | implemented | PASS | unit_integration | – |
| mcp.tool.catalog_capabilities | implemented | PASS | unit_integration | – |
| mcp.tool.engineering_start | implemented | PASS | unit_integration | – |
| mcp.tool.engineering_list | implemented | PASS | unit_integration | – |
| mcp.tool.engineering_adopt | implemented | PASS | unit_integration | – |
| mcp.tool.engineering_dispatch | implemented | PASS | unit_integration | – |
| mcp.tool.engineering_overview | implemented | PASS | unit_integration | – |
| mcp.tool.engineering_status | implemented | PASS | unit_integration | – |
| mcp.tool.source_probe | implemented | PASS | unit_integration | – |
| mcp.tool.source_probe_result | implemented | PASS | unit_integration | – |
| mcp.tool.draft_save | implemented | PASS | unit_integration | – |
| mcp.tool.draft_get | implemented | PASS | unit_integration | – |
| mcp.tool.draft_list | implemented | PASS | unit_integration | – |
| mcp.tool.draft_validate | implemented | PASS | unit_integration | – |
| mcp.tool.draft_diff | implemented | PASS | unit_integration | – |
| mcp.tool.draft_submit | implemented | PASS | unit_integration | – |
| mcp.tool.engineering_resume | implemented | PASS | unit_integration | – |
| mcp.tool.engineering_cancel | implemented | PASS | unit_integration | – |
| mcp.tool.quality_report_get | implemented | PASS | unit_integration | – |
| mcp.tool.catalog_list | implemented | BLOCKED | unit_integration, replay | – |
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
| platform.migrations | implemented | BLOCKED | unit_integration, replay | – |
| platform.mcp.profiles | implemented | PASS | unit_integration | – |
| platform.mcp.oauth-engineering | implemented | PASS | unit_integration | – |
| platform.mcp.setup | implemented | PASS | unit_integration | – |
| platform.mcp.diagnostics | implemented | PASS | unit_integration | – |
| platform.mcp.lifecycle | implemented | PASS | unit_integration | – |
| platform.admin.templates | implemented | PASS | unit_integration | – |
