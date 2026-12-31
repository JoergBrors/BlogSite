# Capability-Gesamtmatrix

Erzeugt aus Registry (Commit b21e46e) und letzten Testläufen (b21e46e). **Ergebnisse stammen nur aus tatsächlich ausgeführten Läufen; SKIP, BLOCKED und MANUAL zählen nie als bestanden.** Die „Testtreffer“-Spalte ist eine Textsuche (Hinweis, kein Beweis).

## Zusammenfassung

- Capabilities: **80** (vollständig: 76, nicht umgesetzt (Schema erlaubt, Agent lehnt ab): 1, teilweise: 1, geplant: 2)
- mit Testtreffer: 78, ohne: 2, mit Replay-Bezug: 14

## Testgruppen (Dauerkommandos)

| Gruppe | Status | bestanden | fehlgeschlagen | übersprungen |
|---|---|---|---|---|
| Discovery Coverage (`discovery`) | PASS | 24 | 0 | 0 |
| HTML Fetch (`html`) | PASS | 34 | 0 | 0 |
| HTTP Fetch (`http`) | PASS | 34 | 0 | 0 |
| Source Parser (`parser`) | PASS | 33 | 0 | 0 |
| JSON Mapping (`mapping`) | PASS | 40 | 0 | 0 |
| Enrichment Provider (`provider`) | PASS | 104 | 0 | 0 |
| Deep Link Fetch (`deeplink`) | PASS | 16 | 0 | 0 |
| Master Profiles (`master`) | PASS | 30 | 0 | 0 |
| Knowledge Store (`knowledge`) | PASS | 45 | 0 | 0 |
| MCP Full Coverage (`mcp`) | PASS | 23 | 0 | 0 |
| LLM Payload (`llm`) | PASS | 102 | 0 | 0 |
| Security Regression (`security`) | PASS | 37 | 0 | 0 |
| Migration (`migration`) | PASS | 16 | 0 | 0 |
| Fault Injection (`faults`) | PASS | 25 | 0 | 0 |
| Production Replay (`replay`) | PASS | 527 | 0 | 0 |
| Local E2E (`e2e`) | nicht ausgeführt | – | – | – |
| Cloud/Staging E2E (`cloud`) | BLOCKED | 0 | 0 | 0 |
| Full Regression (`full`) | PASS | 1378 | 0 | 0 |

## Regelketten (Replay)

| Kette | Status | Prüfungen bestanden | fehlgeschlagen | blockiert |
|---|---|---|---|---|
| A Security Intelligence | PASS | 390 | 0 | 5 |
| D Commvault | PASS | 61 | 0 | 0 |
| E Apple | PASS | 76 | 0 | 0 |

## Matrix je Capability

| Capability | Kategorie | Umsetzungsstand | Testgruppen | Testdateien (Auszug) | Ergebnis |
|---|---|---|---|---|---|
| source.type.rss | Discovery-Quelltyp | vollständig | discovery, parser, http | catalog.test.mjs, enrich-e2e.test.mjs | PASS |
| source.type.atom | Discovery-Quelltyp | vollständig | discovery, parser, http | catalog.test.mjs, CatalogImportTest.php | PASS |
| source.type.json | Discovery-Quelltyp | vollständig | discovery, parser, http | catalog.test.mjs, enrich.test.mjs | PASS |
| source.type.csv | Discovery-Quelltyp | vollständig | discovery, parser, http | CatalogImportTest.php | PASS |
| source.type.html | Discovery-Quelltyp | nicht umgesetzt (Schema erlaubt, Agent lehnt ab) | discovery, parser, http | catalog.test.mjs, CatalogTest.php | Status nicht umgesetzt (Schema erlaubt, Agent lehnt ab): PASS |
| source.type.opml | Discovery-Quelltyp | teilweise | discovery, parser, http | CatalogImportTest.php | PASS |
| enrichment.provider.article_url | Enrichment-Provider | vollständig | provider, mapping | enrich-e2e.test.mjs, enrich-faults.test.mjs | PASS |
| enrichment.provider.reference_url | Enrichment-Provider | vollständig | provider, mapping | enrich.test.mjs | PASS |
| enrichment.provider.json_api | Enrichment-Provider | vollständig | provider, mapping | enrich.test.mjs, json-api-provider.test.mjs | PASS |
| enrichment.provider.legacy_lookup | Enrichment-Provider | vollständig | provider, mapping | enrich.test.mjs, legacy-lookup-matrix.test.mjs | PASS |
| enrichment.profile.apple-updates | Master-Profil | vollständig | master | MasterProfileWorkflowTest.php, mcp-apple.php | PASS |
| enrichment.profile.article-reader | Master-Profil | vollständig | master | CatalogAdminToolsTest.php, EnrichmentEditorTest.php | PASS |
| enrichment.profile.cve-intelligence | Master-Profil | vollständig | master | MasterProfileWorkflowTest.php | PASS |
| enrichment.profile.generic-json-api | Master-Profil | vollständig | master | MasterProfileWorkflowTest.php | PASS |
| enrichment.profile.legal-research | Master-Profil | geplant | master | EnrichmentEditorTest.php, MasterProfileWorkflowTest.php | Status geplant: PASS |
| enrichment.profile.microsoft-cloud | Master-Profil | vollständig | master | MasterProfileWorkflowTest.php | PASS |
| enrichment.profile.research-papers | Master-Profil | geplant | master | EnrichmentEditorTest.php, MasterProfileWorkflowTest.php | Status geplant: PASS |
| enrichment.profile.threat-research | Master-Profil | vollständig | master | EnrichmentEditorTest.php, MasterProfileWorkflowTest.php | PASS |
| lookup.keytype.cve | Lookup-Kennung | vollständig | provider | catalog.test.mjs, chapters.test.mjs | PASS |
| lookup.keytype.ghsa | Lookup-Kennung | vollständig | provider | enrich.test.mjs, html-extraction.test.mjs | PASS |
| lookup.keytype.adv | Lookup-Kennung | vollständig | provider | legacy-lookup-matrix.test.mjs, lookup.test.mjs | PASS |
| filter.op.contains | Filteroperator | vollständig | parser | catalog.test.mjs, CatalogTest.php | PASS |
| filter.op.not_contains | Filteroperator | vollständig | parser | – | ohne Testtreffer |
| filter.op.equals | Filteroperator | vollständig | parser | – | ohne Testtreffer |
| filter.op.word | Filteroperator | vollständig | parser | catalog.test.mjs | PASS |
| deeplink.type.html | Deep-Link-Dokumenttyp | vollständig | deeplink | catalog.test.mjs, deeplink-fetch.test.mjs | PASS |
| deeplink.type.json | Deep-Link-Dokumenttyp | vollständig | deeplink | catalog.test.mjs, deeplink-fetch.test.mjs | PASS |
| deeplink.type.text | Deep-Link-Dokumenttyp | vollständig | deeplink | catalog.test.mjs, deeplink-fetch.test.mjs | PASS |
| deeplink.type.markdown | Deep-Link-Dokumenttyp | vollständig | deeplink | catalog.test.mjs, deeplink-fetch.test.mjs | PASS |
| mcp.tool.article_search | MCP-Werkzeug | vollständig | mcp | probe-mcp-inventory.test.mjs, ComponentWizardTest.php | PASS |
| mcp.tool.article_get_public | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php | PASS |
| mcp.tool.article_list_topics | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php | PASS |
| mcp.tool.job_get_status | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpPlatformTest.php | PASS |
| mcp.tool.job_get_result | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpPlatformTest.php | PASS |
| mcp.tool.article_create_draft | MCP-Werkzeug | vollständig | mcp | gateway.test.mjs, McpFullCoverageTest.php | PASS |
| mcp.tool.article_list_categories | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpPageRenderTest.php | PASS |
| mcp.tool.article_request_revision | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpPlatformTest.php | PASS |
| mcp.tool.article_request_review | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpPageRenderTest.php | PASS |
| mcp.tool.media_upload | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpMediaTest.php | PASS |
| mcp.tool.media_upload_file | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpMediaTest.php | PASS |
| mcp.tool.media_probe_file | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php | PASS |
| mcp.tool.media_select | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpMediaTest.php | PASS |
| mcp.tool.media_probe_widget | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpMediaTest.php | PASS |
| mcp.tool.media_upload_widget | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpMediaTest.php | PASS |
| mcp.tool.media_list | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpMediaTest.php | PASS |
| mcp.tool.article_set_cover_image | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php | PASS |
| mcp.tool.article_attach_media | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php | PASS |
| mcp.tool.research_list_components | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, mcp-keycloak.php | PASS |
| mcp.tool.research_get_knowledge | MCP-Werkzeug | vollständig | mcp | EnrichmentE2ETest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.knowledge_get_item | MCP-Werkzeug | vollständig | mcp | EnrichmentE2ETest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.research_request_run | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php | PASS |
| mcp.tool.enrichment_list_profiles | MCP-Werkzeug | vollständig | mcp | MasterProfileWorkflowTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.enrichment_get_profile | MCP-Werkzeug | vollständig | mcp | MasterProfileWorkflowTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.catalog_list | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, import-snapshot.php | PASS |
| mcp.tool.catalog_get | MCP-Werkzeug | vollständig | mcp | EnrichmentMasterTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.enrichment_propose_profile | MCP-Werkzeug | vollständig | mcp | MasterProfileWorkflowTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.catalog_propose_change | MCP-Werkzeug | vollständig | mcp | EnrichmentMasterTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.catalog_validate | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.catalog_diff | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.catalog_update | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.catalog_rollback | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.catalog_lookup | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.catalog_search | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.enrichment_validate | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.enrichment_update_profile | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, MasterProfileWorkflowTest.php | PASS |
| mcp.tool.enrichment_test | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.enrichment_status | MCP-Werkzeug | vollständig | mcp | CatalogAdminToolsTest.php, McpFullCoverageTest.php | PASS |
| mcp.tool.research_admin_list_articles | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, ResearchAdminToolsTest.php | PASS |
| mcp.tool.research_admin_get_article | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, ResearchAdminToolsTest.php | PASS |
| mcp.tool.research_admin_get_component | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, ResearchAdminToolsTest.php | PASS |
| mcp.tool.research_admin_update_component | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, ResearchAdminToolsTest.php | PASS |
| mcp.tool.job_cancel | MCP-Werkzeug | vollständig | mcp | McpFullCoverageTest.php, McpPlatformTest.php | PASS |
| llm.adapter.anthropic | LLM-Adapter | vollständig | llm | adapters.test.mjs, mcp-client.test.mjs | PASS |
| llm.adapter.azure | LLM-Adapter | vollständig | llm | adapters.test.mjs, provider-matrix.test.mjs | PASS |
| llm.adapter.direct | LLM-Adapter | vollständig | llm | probe-mcp-inventory.test.mjs, provider-matrix.test.mjs | PASS |
| llm.adapter.google | LLM-Adapter | vollständig | llm | adapters.test.mjs, provider-matrix.test.mjs | PASS |
| llm.adapter.mock | LLM-Adapter | vollständig | llm | provider-matrix.test.mjs | PASS |
| llm.adapter.openai | LLM-Adapter | vollständig | llm | batch-openai.test.mjs, adapters.test.mjs | PASS |
| platform.migrations | Datenbank | vollständig | migration | DbPolicyTest.php, MigratorTest.php | PASS |
| platform.admin.templates | Administratoroberfläche | vollständig | e2e | AgentResultViewRenderTest.php, AzurePageRenderTest.php | nicht ausgeführt |
