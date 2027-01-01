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

## MCP-Cockpit, Scope-Aushandlung und Statusmeldungen (Überarbeitung)

**OAuth-Scopes.** Ohne `scope`-Parameter bietet der Server die Basis-Scopes an, für administrativ freigegebene Clients zusätzlich `engineering:propose`; erteilt wird nur nach Zustimmung (Rolle `workload.manage`, ausdrückliche Bestätigung). Fordert ein Client nur Basis-Scopes an, obwohl er freigegeben ist, wird nichts still ergänzt: Die Zustimmungsseite bietet den Scope als eigenes Ankreuzfeld an (Opt-in, gilt als ausdrückliche Bestätigung); die Token-Antwort nennt den gewährten Scope. `catalog:admin` wird nie angeboten. Bestehende Tokens werden nicht erweitert. Ruft ein Client ein Werkzeug ohne den nötigen Scope auf, antwortet der Endpunkt mit HTTP 403 und `WWW-Authenticate: Bearer error="insufficient_scope", scope="…", resource_metadata="…"`, damit er gezielt neu autorisieren kann. Ob konkrete Clients (ChatGPT) dies selbstständig tun, ist nicht live geprüft.

**Cockpit.** `/admin/mcp-plattform?tab=…` gliedert sich in Übersicht (Kennzahlen mit Verweisen, Handlungsbedarf), Clients und Verbindungen (Karten; technische Details und seltene Sicherheitsaktionen eingeklappt, Bestätigung per Pflichtfeld), Berechtigungen und Werkzeuggruppen (Gruppen mit freigegeben/wirksam, Suche), Verbindungsdiagnose (Soll-Ist je Client, Systemprüfungen mit verständlichen Zuständen und technischem Code), Sicherheit und Richtlinien (Aufträge, Verarbeitungsgruppe) sowie Tokens und Zugangshistorie (eigener Bereich, serverseitige Pagination mit 25 je Seite, Filter nach Art, Status, Suche; nie Token-Werte oder Hashes). Der Bereich steckt in der URL und bleibt bei Aktionen, Aktualisieren und Zurück erhalten; die Token-Historie wird nur im eigenen Bereich geladen. Technische Tabellen gibt es nicht mehr im Hauptbereich.

**Statusmeldungen.** `templates/_flash.php` und `public/assets/js/toast.js` sind eine wiederverwendbare Toast-Komponente für alle Admin-Bereiche (fixiertes Overlay, Schließen, Escape, Fehler und Warnungen bleiben bis zur Bestätigung, Erfolg und Info blenden aus, keine Doppelmeldung, optionale Aktion). Ohne JavaScript bleibt die Meldung im Seitenfluss. Einbau bisher nur in MCP-Plattform und Einrichtungsassistent.

**Zustimmungsseite.** Die Seite zeigt, wer zugreifen möchte (mit dem zum Scope-Satz passenden Profil), eine Tabelle „Angefordert und erteilt“ (Recht, verständliche Beschreibung samt Grenze, angefordert ja/nein, Ergebnis: wird erteilt / zusätzlich möglich nur mit Häkchen / nicht erteilt mit Grund), Zugriffsdauer (1 Stunde, bei erhöhten Rechten 15 Minuten, Erneuerung längstens 30 Tage), Widerruf (MCP-Plattform → Tokens, wirkt sofort) und die festen Grenzen (nie automatisch veröffentlichen oder aktivieren). Technische Angaben zum Client sind eingeklappt. Die Logik (Rollenfilter, Pflichtbestätigung für erhöhte Rechte, Opt-in) ist unverändert; auf schmalen Bildschirmen wird die Tabelle zu gestapelten Karten. Texte: `Profiles::SCOPE_PLAIN`.

**Geführter Client-Assistent** (nur `mcp.manage`): `/admin/mcp-plattform/client-einrichten`, vier Schritte per GET ohne JavaScript – Client wählen (ChatGPT, Claude, Editor, anderer Client), Rechte wählen (Research Reader, Research Author, Catalog Engineer nur mit Rolle), Verbinden (MCP-Adresse, Metadaten-Adressen, Vorgehen, Hinweis auf die Engineering-Freigabe je Client), Prüfen (Diagnose des gewählten Profils). Der Assistent ändert nichts, zeigt keine Zugangsdaten und ruft nichts nach außen auf; ungültige Eingaben fallen auf Standardwerte. Daten: `ClientGuide`. Die Bezeichnungen in fremden Oberflächen sind nicht geprüft und können abweichen.

**Sammelwiderruf und Bereinigung je Client** (nur `mcp.manage`): Die Client-Karte verlinkt mit „Zugänge verwalten“ auf den Bereich Tokens mit Client-Filter; dort zeigt ein Bereich „Sammelaktionen“ nur Zähler (aktiv, abgelaufen, widerrufen, gesamt), nie Token-Werte. *Alle Zugänge widerrufen* (`token-client-widerruf`) widerruft nur die derzeit aktiven Zugänge des Clients; abgelaufene Einträge behalten ihren Status, der Client bleibt aktiviert und muss neu autorisieren. *Abgelaufene bereinigen* (`token-client-bereinigen`) löscht abgelaufene und widerrufene Einträge, deren Ende länger als die gewählte Frist (7, 30, 90 oder 365 Tage; Vorschau der Anzahl je Frist) zurückliegt; aktive Zugänge und andere Clients bleiben unberührt, persönliche Tokens sind nie betroffen. Beide Aktionen brauchen eine ausdrückliche Bestätigung (Pflicht-Häkchen, serverseitig geprüft) und CSRF-Schutz und werden im Audit-Protokoll nur mit Client-Kürzel und Anzahl vermerkt. Das Löschen ist endgültig; die Historie der gelöschten Einträge entfällt.

**Noch offen:** Toast in den übrigen Admin-Bereichen, Live-Test mit echten Clients (ChatGPT, Claude).

**Administrative Teil-Scopes (ADR-CONNECT-022).** `catalog:review` (lesende Prüfwerkzeuge) und `enrichment:propose` (Regelanträge über `enrichment_rule_propose`: optimize, activate, deactivate, rollback) gibt es über OAuth nur, wenn (1) der Benutzer die Rolle `workload.manage` hat, (2) ein Administrator den Client unter OAuth-Clients für genau diesen Scope freigegeben hat und (3) der Benutzer ihn auf der Zustimmungsseite einzeln ankreuzt. Ein Antrag ändert nie den Catalog: Die Aktivierung gibt ein Administrator im Cockpit (Freigaben) frei, gebunden an Catalog, Version und Konfigurations-Hash; bei zwischenzeitlicher Änderung lehnt die Freigabe mit `version_conflict` ab. `catalog:admin` bleibt persönlichen Tokens vorbehalten. Fehlende Rollen, Scopes und Client-Freigaben nennt `mcp_diagnose` konkret. Nicht live geprüft: Entra-Anmeldung und konkrete Clients.
