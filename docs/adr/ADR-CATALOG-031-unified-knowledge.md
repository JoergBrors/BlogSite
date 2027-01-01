# ADR-CATALOG-031 – Unified Knowledge & Structured Data

Status: angenommen (2027-01-01), Umsetzung nur DEV. Bezug: ADR-CATALOG-015 (Deep Links), -024 (Anreicherung V2), -029/-030 (Engineering), ADR-PLATFORM-013 (Adapter), ADR-AI-004 (Unbekanntes ≠ 0).

## Kontext
Der GMM-600-Vergleich DEV/PROD zeigte: 7 Datensätze, 49 identische Befunde, Quality PASS, aber keine nachgewiesenen Deep-Link-Dokumente, keine Fakten, Anreicherungen auf 2.000 Zeichen gekürzt, Konfigurationsänderungen ohne nachweisbare Neuauswertung, Public MCP nur mit Basisdaten. Ursachen im Code: siehe [ENGINEERING-DEEPLINKS](../ENGINEERING-DEEPLINKS.md) (Deep-Link-Stufe fehlte im Dry-Run) und [KNOWLEDGE-PLATFORM](../KNOWLEDGE-PLATFORM.md) (Ist-/Soll-Matrix).

## Entscheidungen
1. **Erweitern, nicht ersetzen.** Bestehende Bausteine bleiben: Regel-`configHash`, Queue (`enrich/queue.mjs`), `catalog_enrichment_results`, `deeplink.mjs`, `technical_documents/_sections`, Adapter-Registry, Quality-Engine, Engineering-Replay.
2. **Config-aware Lifecycle.** Ein Ergebnis trägt `ruleHash`, `linkPolicyHash`, `adapterVersion`, `factSchemaHash`, `contentHash` und den daraus gebildeten `evaluatedConfigHash`. Abweichung erzeugt einen Grund (`stale_config`, `stale_adapter`, `stale_content`); nur betroffene (Datensatz, Regel)-Paare werden neu ausgewertet. Unveränderter Inhalt (304/gleicher Hash) verhindert keine notwendige Neuauswertung; fehlen Rohdaten, gibt es einen gezielten Neuabruf.
3. **Reenrichment als Auftrag.** Tabelle `enrichment_runs` (idempotent, budgetiert, abbrechbar), Befehl `enrichment.run` an die Runtime (Lease-Muster wie `engineering.run`). MCP-Werkzeuge nutzen bestehende Admin-Scopes und `workload.manage`; **kein neuer allgemeiner OAuth-Scope**.
4. **Fakten als eigener Speicher.** EAV (`technical_facts`) bleibt für einzelne Aussagen; strukturierte Zeilen mit Natural Key, Revisionen, Gültigkeit und Provenance liegen in `catalog_facts` (+ Revisionen). **Faktenschemas sind Daten im Catalog** (`definition.factSchemas`), keine Code-Architektur je Domäne; GMM liefert nur ein Beispiel.
5. **Parser im Agent.** HTML-Tabellen und PDF-Text werden ausschließlich im Agent verarbeitet (nie auf STRATO), ohne neue npm-Abhängigkeit (PDF: eigener Minimalparser mit `node:zlib`, harte Limits, gescannt ⇒ `not_extractable`, nie erfundene Werte). OCR nur als deaktivierter Adapter.
6. **Pfadsemantik.** `paths` = Präfixe (`/docs` trifft `/docs/x`, nicht `/docs-alt`-Variante ohne eigenen Eintrag ausgenommen `/docs` selbst), `exactPaths` = exakte Pfade, `exclude` = Ausschluss (gewinnt). Hosts exakt, keine Subdomain-Ausweitung. Leere Pfadliste = alle Pfade des erlaubten Hosts.
7. **Quality ohne falsches PASS.** Aktivierte, aber nicht nachgewiesene Funktionen sind `unknown` oder `fail`, nie `pass`; Quellen ohne erwartbare Links sind `not_applicable`. Datenklassen (news, history, event, regulation, document, fact) haben eigene Aktualitätsstrategien.
8. **Public MCP nur lesend.** Neue `catalog_*`-Lesewerkzeuge (Scope `articles:read`) liefern ausschließlich öffentliche, aktivierte Catalogs, mit Paginierung, Feldauswahl, Zeichenbudget und Kürzungsangaben. Bestehende `knowledge_*`-Werkzeuge bleiben.
9. **Kosten.** Deterministische Extraktion ohne Modellaufruf; KI nur in Recherche-Komponenten und nur mit ausdrücklicher Freigabe; unbekannte Kosten bleiben unbekannt.

## Migrationen (additiv, `IF NOT EXISTS`)
076 Lifecycle-Spalten · 077 `enrichment_runs` · 078 `catalog_facts`/Revisionen · 079 Dokument-Erweiterung und Tabellen. Rückfall: Code ignoriert neue Spalten/Tabellen; Down-SQL je Migration in KNOWLEDGE-PLATFORM.md.

## Folgen
Mehr Agent-Code und Tabellen; dafür ein nachweisbarer Weg Quelle → Dokument/Fakt → MCP. Live-Nachweise (echte GMM-Seiten) bleiben freigabepflichtig und sind nicht Teil dieser ADR.
