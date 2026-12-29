# ADR-RESEARCH-010 – Admin-MCP für KI-Recherchen

Status: angenommen (Entscheidung des Betreibers: lesen, schreiben und aktualisieren), ergänzt ADR-CATALOG-027 und ADR-RESEARCH-005/006.

## Werkzeuge (Scope `catalog:admin`, nur persönliches Token eines Administrators, standardmäßig ausgeschaltet)
| Werkzeug | Art | Zweck |
|---|---|---|
| `research_admin_list_articles` | lesen | veröffentlichte KI-Recherche-Artikel (Slug, Titel, Datum) |
| `research_admin_get_article` | lesen | vollständiger Markdown-Text, seitenweise (`offset`/`nextOffset`), mit `suspectedTruncation` und Hinweisen |
| `research_admin_get_component` | lesen | Recherche-Einstellungen einer Komponente samt Version; ohne Anweisungstext und Zugangsdaten |
| `research_admin_update_component` | schreiben | Recherche-Einstellungen ändern (neue Version, `baseVersion` Pflicht) |

`scope` bewusst wiederverwendet (Reuse First): derselbe Admin-Token, dieselbe Freigabeseite; OAuth-Clients erhalten `catalog:admin` nie.

## Was „schreiben und aktualisieren“ bedeutet
1. **Artikeltext** wird hier nie geschrieben. Neue Texte und Überarbeitungen laufen unverändert über `article_create_draft`, `article_request_revision` (mit `kind` research) und `research_request_run`; das Ergebnis liegt verschlüsselt zur menschlichen Freigabe bereit. Grund: der Server hält keine Klartextentwürfe, MCP veröffentlicht nie (AGENTS.md).
2. **Konfiguration** der Komponente ist über MCP änderbar, aber nur diese Felder: `type`, `depth`, `period`, `mode`, `output`, `budgetEur`, `deepLinks`, `asResearch`, `webSearch`, `articleMode`, `slugTemplate`.

## Feste Regeln (im Code)
- Provider, Modell, Anweisungen, Catalogs, Zeitplan, Zuweisung und Aktivierung bleiben unverändert; andere Feldnamen werden abgelehnt.
- Es gelten alle Prüfungen des Servers (`ResearchProfile::validate`, `ConfigService::saveWorkload`), z. B. Websuche nur mit passendem Anbieter und stabile Adresse bei „aktualisieren/ersetzen“.
- Das Budget je Lauf ist über MCP auf höchstens **10 EUR** begrenzt (höher stellt ein Mensch ein).
- Jede Änderung ist eine neue Komponenten-Version (Rollback in BlogSite), wird mit `baseVersion` gegen Konflikte geschützt und einzeln als `mcp.write.research_admin_update_component` auditiert.
- Nur Komponenten mit `component: research` sind erreichbar. Entwürfe (`in_review` u. a.) sind nie lesbar.

## Abgeschnittene Texte
`research_admin_get_article` prüft, ob der Text vermutlich abgeschnitten wurde (endet ohne Satzzeichen, offener Codeblock oder Backtick); der angehängte Block „Quellen- und Lizenzhinweise“ zählt nicht mit. Das ist ein Hinweis, kein Beweis (Heuristik). Ursache und Vermeidung: ADR-RESEARCH-009.

## Grenzen
Ein Aktualisierungslauf verwendet weiterhin die Einstellung der Komponente; eine Einmal-Überschreibung des Artikelmodus je Lauf gibt es nicht. Neue Komponenten anlegen, zuweisen oder aktivieren geht nur in BlogSite.

## Tests
`tests/Unit/ResearchAdminToolsTest.php` (Lesen und Seiten, Entwürfe nie lesbar, Heuristik, Version/Konflikt/Audit, feste Grenzen, nur persönliche Tokens, Schema/Scope/Freigabe über JSON-RPC; Mutationsprobe für Token-Art und Budgetgrenze).
