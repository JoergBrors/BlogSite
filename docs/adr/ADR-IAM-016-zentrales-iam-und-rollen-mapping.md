# ADR-IAM-016 – Zentrales IAM: Rollen-Mapping, konfigurierbare Berechtigungsmatrix, Simulator
Status: vorgeschlagen (2027-01-01). Bezug: ADR-IAM-001..015, ADR-PLATFORM-007, ADR-CONNECT-020/022, `docs/IAM-ANALYSE-PLAN.md`.

## Anlass
Rollen und Berechtigungsmatrix standen fest im Code; Entra-App-Rollen wurden 1:1 übernommen. Es gab keine Sicht auf effektive Rechte samt Herkunft und keinen Simulator.

## Entscheidung
1. **Eine Permission Engine:** `Authorization` bleibt die einzige Prüfstelle (rund 100 Aufrufer unverändert). Neu ist nur die Datenquelle: Code-Standard plus versionierte Konfiguration aus `iam_revision` (Migration 072). Ohne aktive Revision, bei Datenbankfehler oder beschädigter Konfiguration gelten die Standardwerte; beim Laden werden alle Mindestregeln erneut angewendet.
2. **Rollen-Mapping:** Zusätzliche Entra-Rollenwerte (`^[A-Za-z0-9._-]{2,64}$`, höchstens 40) werden einer internen Rolle zugeordnet. Die Standardrollen `BlogSite.*` bleiben fest und lassen sich nicht umlenken. Ziel nie `BlogSite.Admin` und nie `BlogSite.Agent`: Administrator gibt es nur über die Entra-Rolle `BlogSite.Admin`. Wirkt bei der nächsten Anmeldung der Person.
3. **Matrix:** Konfigurierbar sind nur Control-Plane-Berechtigungen (`IamConfig::EDITABLE`). Fest im Code bleiben redaktionelle Rechte (Vier-Augen-Prinzip), `admin`, `iam.manage` (nur Administrator) und `agent.submit`. Der Administrator behält jede Control-Plane-Berechtigung, die er standardmäßig hat (Schutz vor Aussperrung des letzten Administrators). Die Matrix gilt sofort.
4. **Selbstprivilegierung:** Eine Änderung, durch die eine Rolle der handelnden Person ein neues Recht erhielte, wird abgelehnt; das muss eine andere berechtigte Person tun. Änderungen verlangen `iam.manage`, CSRF-Schutz, Ratenbegrenzung, eine Begründung (5 bis 200 Zeichen) und werden im Audit protokolliert (ohne Geheimnisse, nur Revisions-ID und Hash-Anfang).
5. **Versionen und Rollback:** Jede Änderung ist eine neue, aktive Revision; Rollback stellt den Inhalt einer früheren Revision als neue Revision wieder her und durchläuft dieselben Prüfungen.
6. **Transparenz:** Administration → Identity und Access: Übersicht, Mapping, Matrix, Benutzer mit effektiven Berechtigungen, MCP-Clients, Simulator (Rollen × Berechtigung, Rollen × Client je Scope mit Ausschlussgrund; rein lesend) und Historie. Ansicht für `admin`, Änderung nur `iam.manage`.
7. **MCP/OAuth:** Unverändert: Rechte eines OAuth-Zugangs = Rolle (jetzt über die konfigurierte Matrix) ∩ Client-Freigabe ∩ angeforderter Scope ∩ Einzelzustimmung. Persönliche Tokens bleiben kompatibel; der öffentliche MCP bleibt schreibgeschützt. `mcp_diagnose` weist auf eine aktive IAM-Konfiguration hin.

## Nicht Teil dieser Stufe
Freie Client-Policies je Werkzeug außerhalb der bestehenden Freigaben (MCP-Plattform), Vier-Augen-Freigabe für IAM-Änderungen (stattdessen Selbstprivilegierungssperre), Rechteprüfung über die Entra-Gruppen des Tenants. Nicht geprüft: echte Entra-Anmeldung und Produktivdaten.

## Folgen
Migration 072 (additiv). Änderungen an `Authorization` wirken auf alle Bereiche, daher die Regressionstests (`IamConfigTest`, bestehende Rollen-/MCP-Tests) und der Browser-E2E `tests/e2e/iam-ui.mjs`.
