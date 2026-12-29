# Checkliste: erster Live-Test des Admin-MCP (ADR-CATALOG-027)

Schreibende Schritte laufen nur auf einem eigenen Test-Catalog, damit echte Catalogs und zentrale Profile unberührt bleiben. Die Schritte sind aus Code und PHP-Tests abgeleitet; live durchgespielt sind sie noch nicht.

## 0. Vorab
1. Als Admin `/admin/anreicherung` öffnen. Erscheint die Seite mit Profilverwaltung und Übersicht ohne Fehler, sind die Migrationen 055–057 angewendet (die App spielt fehlende Migrationen nach einem Deploy selbst ein).
2. Unter `/admin/audit` den Stand merken.

## 1. Test-Catalog
1. Unter `/admin/catalogs` einen V1-Catalog wählen, Reiter „Anreicherung“, „Als V2-Kopie anlegen“ (z. B. `mcp-test-v2`). Die Kopie bleibt deaktiviert.
2. Aktuelle Version notieren (Reiter „Versionen“); sie ist `baseVersion`.

## 2. Token und Freischaltung
1. `/admin/mcp-plattform`: **persönliches Token** mit Scope `catalog:admin` erstellen (kurze Laufzeit, nur einmal sichtbar, nicht weitergeben).
2. Werkzeuge einzeln freischalten (standardmäßig aus): `catalog_validate`, `catalog_diff`, `catalog_update`, `catalog_rollback`, `enrichment_update_profile`, `enrichment_status`. `enrichment_test` erst mit laufendem Agent.
3. Prüfen: `curl -s https://brors.org/mcp -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'`

## 3. Lesende Tests
| Schritt | Aufruf | Erwartet |
|---|---|---|
| a | `catalog_validate`, gültige V2-Definition | `valid: true`, nichts gespeichert |
| b | `catalog_validate`, kaputtes JSON | `valid: false` mit Fehlertext |
| c | `enrichment_validate`, Regel mit Host `localhost` | `valid: false` |
| d | `catalog_diff` für `mcp-test-v2` | Version, keine Änderungen |
| e | `enrichment_status` | Kennzahlen oder leer, kein Fehler |

## 4. Schreibende Tests (nur `mcp-test-v2`)
1. `catalog_update` mit aktueller `baseVersion` und zusätzlicher Regel: Version +1, neue Regel **deaktiviert** (auch bei `enabled: true` in der Eingabe).
2. Dasselbe mit alter `baseVersion`: „Versionskonflikt“, nichts gespeichert.
3. `catalog_rollback` auf die Ausgangsversion mit aktueller `baseVersion`: neue Version, Inhalt wie vorher, Historie bleibt.
4. `enrichment_update_profile` mit neuer ID (z. B. `mcp-test-profil`): Version 1.

## 5. Sperre für zentrale Profile (wichtigster Test)
1. `enrichment_update_profile` mit `newId: article-reader` (eingebaut): Ablehnung „unveränderlich“.
2. Dasselbe mit `mcp-test-profil`: dieselbe Ablehnung.
3. `/admin/anreicherung`: Versionen und Regeln beider Profile unverändert.
4. `catalog_update` mit Regel, die auf ein nicht existierendes Profil verweist: Ablehnung.

## 6. Rechte und Audit
1. Werkzeug ohne Freischaltung aufrufen: „nicht freigegeben“.
2. `/admin/audit`: `mcp.call` je Aufruf plus `mcp.write.catalog_update`, `mcp.write.catalog_rollback`, `mcp.write.enrichment_update_profile` mit Catalog/Profil und Version.
3. Ein OAuth-Client darf `catalog:admin` nicht angeboten bekommen.

## 7. Testlabor (neue Agent-Version und aktive Runtime nötig)
`enrichment_test` mit `key` und `rule` einer deaktivierten, geprüften Regel: `queued`; Ergebnis später mit `enrichment_status` (`key`, `rule`). Ohne aktive Runtime: „Keine aktive Runtime“ (erwartet).

## 8. Aufräumen
1. `mcp-test-v2` löschen („Catalog löschen“), danach `mcp-test-profil` in der Profilverwaltung (nur löschbar, solange kein Catalog darauf verweist).
2. Token unter `/admin/mcp-plattform` widerrufen, Werkzeug-Freigaben ausschalten, falls nicht dauerhaft gewollt.

## Abbruch und Meldung
Werkzeuge ausschalten und melden, wenn: ein bestehendes zentrales Profil sich ändert; eine neue Regel oder Quelle aktiv ankommt; ein Schreibaufruf ohne oder mit falscher `baseVersion` durchgeht; das Audit keine `mcp.write.*`-Einträge zeigt.

## Zusatz: Recherche-Verwaltung (ADR-RESEARCH-010)
Auf `/admin/mcp-plattform` die Gruppe „Recherche-Verwaltung (Admin)“ freigeben (standardmäßig aus), dann mit persönlichem Token:
1. `research_admin_list_articles` – erscheinen die veröffentlichten KI-Recherche-Artikel?
2. `research_admin_get_article` mit einem langen Artikel: Seiten über `nextOffset` lesen; bei einem bekannt abgeschnittenen Artikel `suspectedTruncation: true`?
3. `research_admin_get_component` – Version notieren, kein Anweisungstext und keine Zugangsdaten sichtbar?
4. `research_admin_update_component` mit `baseVersion` und einer harmlosen Änderung (z. B. `depth`): neue Version in BlogSite sichtbar, Audit-Eintrag `mcp.write.research_admin_update_component`, Provider/Anweisungen unverändert; mit alter `baseVersion` muss ein Konflikt kommen; `budgetEur` über 10 muss abgelehnt werden.
5. Änderung in BlogSite zurückrollen.
