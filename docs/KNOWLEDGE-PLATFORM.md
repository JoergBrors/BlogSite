# Knowledge Platform (DEV): Ist-/Soll-Matrix und Status

Stand 2027-01-01. Umsetzung nur DEV (`feature/unified-knowledge`). ADR: [ADR-CATALOG-031](adr/ADR-CATALOG-031-unified-knowledge.md). Referenz-Catalog: `blogsite.german-moto-masters-600-v2` (Fixtures mit synthetischen Namen unter `agent/test/fixtures/gmm/`, keine echten Personen- oder Quelldaten).

## Ist-/Soll-Matrix
| Bereich | Ist (vor diesem Stand) | Soll | Meilenstein |
|---|---|---|---|
| Config-Hash je Ergebnis | nur Regel-`configHash`; kein LinkPolicy-/Adapter-/Schema-Bezug; kein `evaluatedAt` | `evaluatedConfigHash` aus allen Teilen, Zustände `stale_*` | M1 |
| Reenrichment | Backfill-Befehl je Catalog | Aufträge nach Catalog/Quelle/Regel/Datensatz/Dokument/Adapter/Version, Modi, Budget, Abbruch, MCP/UI | M2 |
| Deep Links | Policy Host/Pfadpräfix, Abruf, Dry-Run-Stufe, Replay | relative URLs, exakte Pfade, Ausschlüsse, Priorisierung, Tiefe/Gesamtbudgets, PDF | M3 |
| Adapter | Transport/Quelle/Probe/Dry-Run/Quality | + `html.table`, `pdf.text`, `pdf.table`, `reference.links`, `facts.normalize` | M4 |
| HTML-Tabellen | Tabellen werden zu Fließtext | Gitter (rowspan/colspan), Mapping, Typen, Validierung, Provenance | M5 |
| PDF | `type_not_allowed` | Textextraktion im Agent mit Limits | M6 |
| Fakten | EAV-Aussagen | versionierte strukturierte Fakten, Natural Keys, Revisionen | M7 |
| Dokumente | Abschnitte + Hash | Revisionen, Extraktions-/Indexstatus, Tabellen | M8 |
| Freshness | Quellenbezogen | Datenklassen, Gültigkeit, Reglement-Logik | M9 |
| Public MCP | `knowledge_*` | `catalog_*` Lesewerkzeuge mit Paginierung/Kürzungsangaben | M10 |
| Kosten | Requests/Bytes | + Tokens, Delta, Kürzungsindikatoren | M11 |
| UI | Anreicherungsmonitor, Freigaben | Knowledge Browser, Adapter Health Center, Editor-Bausteine | M12 |
| Recherche | Komponenten, Entwürfe | Outline/Update-Modus, GMM-Testkomponente (deaktiviert) | M13 |
| Tests | Teilmengen | Matrix A–H, E2E-Skript, Runbook | M14 |

## Meilenstein-Status
(Wird je Commit aktualisiert; nur was ausgeführt wurde, gilt als getestet.)

| M | Implementiert | Automatisiert getestet | Manuell getestet | In DEV bereitgestellt | Nicht verifiziert / Einschränkungen |
|---|---|---|---|---|---|
| M0 | ADR, Matrix, Fixtures | – | – | – | Fixtures sind synthetisch |
| M1–M14 | offen | – | – | – | – |

## Fixtures (GMM-Referenz)
`feed.xml` (7 Datensätze), `standings-2026.html` (36 Zeilen + 1 absichtlich fehlerhafte Zeile, Gaststarter getrennt, mehrzeiliger Tabellenkopf, Dezimalkomma), `rookie-2026.html` (10), `results-2026.html` (10 Laufreferenzen, relative Links, Tracking/Fragment), `race-01..10.html`, `history.html` (Saisons 2012–2025), `regulation-2024.html` (veraltet), `superpole-2027.html`, `saisonstart-2027.html`, `text.pdf` (textbasiert, mit Tabellenpositionen), `scanned.pdf` (nur Bild). Die festen Mengen gelten nur für die Fixtures, nicht für Live-Stände.
