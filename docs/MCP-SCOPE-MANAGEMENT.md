# MCP-Berechtigungen, Einrichtung und Lebenszyklus

Verbindlich: [ADR-CONNECT-020](adr/ADR-CONNECT-020-mcp-scope-management.md). Registry: `src/Mcp/Profiles.php` (einzige Quelle für Profile, Scopes, Werkzeuggruppen).

## Profile

| Profil | Scopes | Anmeldung | Hinweise |
|---|---|---|---|
| Research Reader | `articles:read` | OAuth, persönliches Token | nur lesend |
| Research Author | `articles:read`, `drafts:write` | OAuth, persönliches Token | Entwürfe beauftragen; Verarbeitungsgruppe nötig |
| Autonomous Catalog Engineer | `articles:read`, `engineering:propose` | persönliches Token; OAuth nur für freigegebene Clients | nur Entwürfe, Freigabe im Cockpit; Rolle mit `workload.manage` |
| Autonomous Research Engineer | `articles:read`, `drafts:write`, `engineering:propose` | wie oben | |
| Catalog Administrator | `articles:read`, `catalog:admin` | nur persönliches Token | nie über OAuth, höchstens 7 Tage |

App-Rollen (Entra) und MCP-Scopes sind verschieden: Der Scope sagt, was das Token darf; wirksam wird er nur, wenn die Person zusätzlich die Rolle hat (`workload.manage` = Administrator oder Workload Administrator; `draft.create` = Autor, Redakteur, Reviewer, Administrator).

## Einrichtung (Neuinstallation)

Im Setup-Assistenten Schritt 13 „MCP und KI-Integrationen“ (optional, nach Schritt 11). Der Abschluss ist jetzt Schritt 14. Auswahl: MCP deaktiviert · Öffentlicher Lesezugriff · Authentifizierte Recherche · Redaktionelle KI-Unterstützung · Autonomous Catalog Engineering · Erweiterte Catalog-Administration. Der Assistent zeigt Scopes, Rollen, Werkzeugänderungen, Prüfungen und die Aufgaben außerhalb von BlogSite, und wendet erst nach „Profil anwenden“ an (erhöhte Rechte nur mit Bestätigung). Überspringen, Unterbrechen und Wiederholen sind möglich; fehlende optionale Integrationen blockieren die Einrichtung nicht.

STRATO: kein Dauerprozess nötig. Voraussetzungen: `APP_URL` mit https (kanonische Endpunkt-URL `<APP_URL>/mcp`), Migrationen ausgeführt (Schritt 11). Nach Abschluss ist der Assistent gesperrt; die Einrichtung bleibt unter Administration → MCP-Plattform → „Einrichtungsassistent“ erreichbar (Recht `mcp.manage`).

## Upgrade bestehender Installationen

Migrationen 066 (Client-Freigabe, Einstellungen) und 067 laufen automatisch (additiv, idempotent). Bestehende Clients, Tokens, Catalogs und Werkzeugfreigaben bleiben; nichts wird erweitert; neue privilegierte Werkzeuge bleiben aus. Auf der MCP-Plattform erscheint ein Hinweis auf die neuen Funktionen; „Einrichtung ansehen“ öffnet den Assistenten (Vorschau ohne Änderung), „Später entscheiden“ blendet ihn aus. Eine vollständige Neueinrichtung ist nie nötig. Rollback der Werkzeugfreigaben: „Letzte Anwendung zurücknehmen“; die Migrationen sind additiv (Spalten/Tabelle bleiben ungenutzt). Datenbank-Backup vor dem Update wie in [BACKUP-RESTORE](BACKUP-RESTORE.md).

## Entra ID

BlogSite vergibt keine Rollen. Aufgabe im Entra Admin Center: Enterprise applications → BlogSite → Users and groups → Add user/group → Person wählen → App-Rolle (z. B. *Administrator* oder *Workload Administrator* für Engineering; *Autor* für Entwürfe) → Assign. Danach meldet sich die Person in BlogSite neu an (die Rollen werden bei der Anmeldung übernommen). Die Rollenvorlage steht in Setup-Schritt 04.

## MCP-Client konfigurieren

- Server-URL: `<APP_URL>/mcp` (Streamable HTTP). OAuth-Clients (Claude, ChatGPT): im Client hinzufügen, der Anmeldung folgen; der Client braucht einen Eintrag unter MCP-Plattform → OAuth-Clients oder registriert sich selbst (begrenzt, bekannte Hosts).
- Persönliche Tokens: MCP-Plattform → „Persönliches Token erzeugen“ → Profil wählen; Anzeige nur einmal; `Authorization: Bearer …`.
- Engineering über OAuth: Administrator gibt den Client unter OAuth-Clients für Engineering frei; der Client autorisiert neu; die Zustimmung verlangt eine Bestätigung der erhöhten Rechte. Zugriffe laufen 15 Minuten und erneuern sich selbst, solange die Freigabe besteht. `catalog:admin` gibt es nie über OAuth.

## Verbindungsdiagnose

MCP-Werkzeug `mcp_diagnose` (jeder authentifizierte Zugang, nur lesend, nur der eigene Zugang): effektive Scopes, fehlende Rechte, freigegebene/nicht freigegebene Werkzeuge, Runtime. Zustände: READY, CONFIGURATION_REQUIRED, SCOPE_MISSING, ROLE_MISSING, CLIENT_APPROVAL_REQUIRED, TOOL_DISABLED, REAUTH_REQUIRED, RUNTIME_UNAVAILABLE, VERSION_MISMATCH, BLOCKED. Das Gesamturteil ist der schlechteste nicht optionale Befund. Systemprüfungen mit Handlungsempfehlungen zeigt der Assistent; Lifecycle-Hinweise erscheinen im Cockpit.

## Agent-Kompatibilität

| Funktion | Mindestversion Agent |
|---|---|
| Catalog-Abruf, Anreicherung | siehe [AGENT-ROLLOUT](AGENT-ROLLOUT.md) |
| Engineering-Aufträge (`engineering.run`, `catalog.probe`) | 0.2.7 (erste Version nach 0.2.6; noch nicht veröffentlicht) |

Maßgeblich ist die **gemeldete Fähigkeit**: Der Agent meldet bei jeder Synchronisierung die Befehlsarten, die er ausführt (`commands`, Spalte `connect_runtime.commands_supported`, Migration 068). Die Diagnose prüft `engineering.run`; nur Agents ohne Meldung (ältere Releases) werden nach Version beurteilt (mindestens 0.2.7). Ein Entwicklungsstand (z. B. aus VS Code) trägt die Nummer des letzten Releases, meldet aber seine tatsächlichen Fähigkeiten; er muss dazu aus dem aktuellen Stand neu gestartet werden. Fehlt die Fähigkeit, meldet die Diagnose VERSION_MISMATCH und Engineering-Aufträge werden dort nicht ausgeführt.

## Fehlerbehebung

| Meldung | Ursache | Abhilfe |
|---|---|---|
| ROLE_MISSING | Person hat die App-Rolle nicht (oder Rolle noch nicht übernommen) | Rolle in Entra zuweisen, neu anmelden |
| SCOPE_MISSING | Token enthält den Scope nicht | neues persönliches Token mit Profil |
| CLIENT_APPROVAL_REQUIRED | Client nicht für Engineering freigegeben | MCP-Plattform → OAuth-Clients → Freigeben |
| REAUTH_REQUIRED | Freigabe neu, Token trägt den Scope nicht | Verbindung im Client trennen und neu autorisieren |
| TOOL_DISABLED | Werkzeuggruppe aus | MCP-Plattform → Werkzeuge → Gruppe einschalten oder Profil anwenden |
| RUNTIME_UNAVAILABLE / VERSION_MISMATCH | kein erreichbarer Agent bzw. Version < 0.2.7 | Verbindungen prüfen, Agent aktualisieren |
| OAuth `invalid_scope` | Engineering/`catalog:admin` ohne Freigabe bzw. nie über OAuth | siehe oben |

## Release Notes (Entwurf, nicht veröffentlicht)

- Neu: Berechtigungsprofile und zentrale Registry; `engineering:propose` für einzeln freigegebene OAuth-Clients; Einrichtungsschritt und Cockpit-Assistent; Client-Übersicht mit Rechten und Neuautorisierung; Gruppenschalter für Werkzeuge; Diagnose (`mcp_diagnose`) und Lifecycle-Hinweise.
- Geändert: Setup-Abschluss ist Schritt 14; Zugriffstoken mit Engineering-Scope laufen 15 Minuten.
- Kompatibel: bestehende Clients, Tokens und Freigaben unverändert; neue privilegierte Werkzeuge standardmäßig aus.
- Migrationen: 066, 067.
