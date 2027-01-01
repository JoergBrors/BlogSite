# Zentrales IAM und Entra-Rollen-Mapping – Analyse und Stufenplan

Stand: 2027-01-01. Umsetzung der Stufen 1 bis 3 (und der lesenden Sicht auf Stufe 4) in einem Pull Request, siehe ADR-IAM-016; zum Zeitpunkt der Analyse war nichts gebaut. Bezug: ADR-IAM-001..015, ADR-PLATFORM-007, ADR-CONNECT-020/022.

## 1. Ist-Stand (im Code geprüft)

| Baustein | Stand |
|---|---|
| Rollen | `Authorization::ROLES`: 14 feste App-Rollen (User, Author, Editor, Reviewer, Publisher, Admin, Auditor, Agent, RuntimeAdmin, WorkloadAdmin, WorkloadOperator, McpAdmin, SecurityAdmin, Viewer). `filterRoles` lässt nur diese Namen aus dem Entra-Token-Claim `roles` zu. |
| Mapping Entra → intern | **Keines.** Der Name der Entra App Role ist identisch mit der internen Rolle (1:1, fest im Code). Nicht konfigurierbar. |
| Berechtigungsmatrix | `Authorization::MATRIX` (19 Berechtigungen, z. B. `workload.manage`, `mcp.manage`) als Code-Konstante. Rollen sind additiv, Deny by Default. Änderung nur per Release. |
| Nutzung | rund 100 Aufrufe von `Authorization::can`/`rolesFor`, u. a. `ProtectedRoutes`, `Publishing`, `Workflow`, `ReviewTasks`, `UserDirectory`, `Profiles`, Templates. |
| MCP | Scope → Berechtigung in `Profiles::SCOPE_PERMISSION`; Client-Freigaben in `mcp_clients` (`engineering_approved`, seit PR 92 `admin_scopes`); einzelne Werkzeuge über Gruppen (`mcp_tool_grants`-Logik der MCP-Plattform). |
| Anzeige | `/admin/benutzer` (Benutzer/Rollen), `/admin/mcp-plattform` (Clients, Scopes, Werkzeuge), `mcp_diagnose` (nennt fehlende Rollen, Scopes, Freigaben). Keine Effektiv-/Herkunftsansicht, kein Simulator, keine Versionierung der Rechte. |

## 2. Bewertung des Vorschlags

- Sinnvoll und anschlussfähig: Die Kette Entra → interne Rolle → Berechtigung → Client-Policy → Consent → serverseitige Prüfung besteht für MCP bereits, nur ohne Konfigurierbarkeit und ohne Transparenz.
- **Hauptrisiko:** Die Berechtigungsprüfung ist der Sicherheitskern (Login, Admin, Veröffentlichen). Ein Umbau auf datenbankgestützte Matrix berührt rund 100 Stellen. Fehler bedeuten Aussperrung oder Rechteausweitung.
- Nicht-Ziele bleiben: keine eigene Kryptografie, kein Dauerprozess, kein zweites Rechtesystem neben `Authorization`, öffentlicher MCP bleibt read-only, persönliche Tokens bleiben kompatibel.
- Die Beispielmatrix im Vorschlag weicht teils vom Ist-Stand ab (z. B. „Anreicherung freigeben“ heute `workload.manage`; Autor ohne Catalog lesen). Sie ist kein Sollzustand, sondern müsste fachlich bestätigt werden.

## 3. Zielarchitektur (eine Permission Engine)

`Authorization` bleibt die einzige Prüfstelle (Reuse First). Neu ist nur die Datenquelle: Standardwerte bleiben im Code (Fail-safe), ein Überschreibungs-Layer in der Datenbank ist versioniert. Fällt er aus oder ist er ungültig, gilt der Code-Standard.

1. **Rollen-Mapping**: Tabelle `iam_role_map` (Entra-App-Role-Wert → interne Rolle, aktiv, Version). Mappt nur auf bestehende interne Rollen; unbekannte Werte werden ignoriert und in der Diagnose gemeldet.
2. **Berechtigungsmatrix**: `iam_permission_grant` (Rolle × Berechtigung, Version). Nur aus festem Katalog wählbar (Auswahlfelder, kein Freitext). Unveränderliche Mindestregeln im Code (z. B. `admin` und `security.manage` bleiben beim Admin).
3. **Client-Policies**: vorhandene `mcp_clients`-Freigaben erweitern (erlaubte Scopes und Werkzeuggruppen je Client) statt neu bauen.
4. **Effektive Rechte und Simulator**: reine Lesefunktion `Authorization::explain(roles, permission)` mit Herkunft und Ausschlussgrund; Simulator ruft dieselbe Funktion, verändert nichts.
5. **Versionen, Audit, Rollback**: jede Änderung als neue Revision mit Audit (ohne Geheimnisse); Rollback = frühere Revision aktivieren; Vier-Augen-Option für Änderungen an Admin-Rechten.
6. **Schutzregeln**: keine Selbstprivilegierung (eigene Rolle nicht erhöhbar), letzter Administrator nicht entziehbar, Änderungen am Mapping nur mit Berechtigung `security.manage` plus Bestätigung, Sitzungen werden nach Änderung neu bewertet.

## 4. Stufenplan (je eigener PR, je Freigabe)

| Stufe | Inhalt | Risiko |
|---|---|---|
| 0 | ADR-IAM-016 (diese Architektur) freigeben; fachliche Sollmatrix bestätigen | gering |
| 1 | Nur Lesen: Seite „Identity & Access“ mit Rollen, Matrix, effektiven Rechten je Benutzer, Herkunft und Ausschlussgrund; `Authorization::explain`; Simulator (Benutzer und MCP-Client); Diagnose-Anbindung. **Keine Schreibfunktion, kein Verhalten ändert sich.** | gering |
| 2 | Konfigurierbares Rollen-Mapping mit Versionen, Audit, Rollback, Schutzregeln | mittel (Login-Pfad) |
| 3 | Editierbare Berechtigungsmatrix (DB-Overlay mit festen Mindestregeln) | hoch (zentrale Prüfung) |
| 4 | Client-Policies je Client (Scopes und Werkzeuge) mit Consent-Anbindung | mittel |

Empfehlung: Stufe 0 und 1 zuerst; danach nach Betriebserfahrung entscheiden, ob 2 bis 4 nötig sind. Jede Stufe mit IAM-, OAuth-, Security- und Regressionstests, Designsystem, Token-Lint und ohne Produktivaktivierung.

## 5. Offene Entscheidungen

1. Ist ein konfigurierbares Mapping wirklich nötig, oder genügt die 1:1-Zuordnung plus Transparenz (Stufe 1)?
2. Darf die Matrix zur Laufzeit geändert werden, oder nur über Release (sicherer, auditierbar per Git)?
3. Fachliche Sollmatrix (z. B. Catalog lesen für Autor).
4. Vier-Augen-Prinzip für Änderungen an Admin-Rechten.

Nicht geprüft: Entra-Tenant-Konfiguration, Produktivdaten, Verhalten echter Clients.
