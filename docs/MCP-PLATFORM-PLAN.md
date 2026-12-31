# MCP-Plattform – Anforderungs- und Implementierungsmatrix

Stufen: dokumentiert · implementiert · getestet (automatisiert) · praktisch geprüft · produktiv. Ehrlicher Stand je Slice.

| Slice | Inhalt | Stand |
|---|---|---|
| M0 | P0 Secret-Referenzen (`GOOGLE_API_KEY`), ADRs, Grundsätze | implementiert, getestet |
| M1 | Provider bearbeiten, Modell-Discovery (kostenloser Abruf, Befehl provider.models) | implementiert, getestet; Modelltest (kostenpflichtig) offen |
| M2 | Komponententypen (component/monitor, PHP+Agent-Validierung, Formularabschnitt „Typ“), Feed-Erkennung (Modul, ohne UI-Anbindung bis M7) | implementiert, getestet; keine Migration nötig (Definition ist JSON) |
| M3 | Ausgehendes MCP: Pagination, erweiterter Fingerabdruck, Zugriffsklassen, Profile/Schnittmenge, OAuth-Client (Discovery, PKCE S256, Refresh, Token-Speicher), Bearer im HttpClient | implementiert, getestet (Mock); UI-Verbindungsassistent für OAuth und Profilauswahl je Komponente offen |
| M4 | Azure-Grundlage: Migration 025, Queue-REST-Client (PHP/Agent), Entra-Token per Zertifikat, lokales Runtime-Zertifikat (Befehl azure.cert), Admin-Seite „Azure und Gruppen“ mit Checkliste/CLI, Mock-Azure | implementiert, getestet gegen Mock (RBAC/Entra real nicht geprüft) |
| M5 | Verarbeitungsgruppen, Jobs (Migration 026), Zustandsmaschine, opportunistisches Retry, Agent-Queue-Worker (Idempotenz, Visibility, Backoff, Poison, Löschen nach Übertragung) | implementiert, getestet (PHPUnit + Mock-E2E); echter Azure-Test offen |
| M6 | Öffentlicher MCP-Endpunkt (/mcp, zustandslos), Tokens (Hash), OAuth (PKCE S256, Refresh-Rotation, DCR begrenzt), Metadaten, 7 Werkzeuge (Lesen + Entwurfsauftrag + Abbruch), Verwaltungsseite (Migration 027) | implementiert, getestet (PHPUnit, E2E tests/e2e/mcp-endpoint.mjs); mit echten Clients (Claude/ChatGPT/Inspector) NICHT geprüft; weitere Schreibwerkzeuge (update/add_source/…) offen |
| M7 | Prüfsystem: Befehl `probe` (Secret, Feed-Erkennung+Vorschau, Azure-Auth/Queue-Peek, MCP-Discovery, Zeitplan-Vorschau), Seite „Prüfungen“ mit Lösungshinweisen | implementiert, getestet; kein kostenpflichtiger Modelltest, kein Azure-End-to-End-Test mit echtem Konto |
| M8 | Management-Center-Navigation, Monitoring, Cockpit | umgesetzt (Monitoring/Cockpit; UI nur per Seitenabruf geprüft) |
| M9 | Setup Windows/Debian/Docker | umgesetzt (deb im Container getestet; MSI nicht neu gebaut/installiert) |
| M10 | Doku, Support, Abnahme | umgesetzt (Support de/en) |

Randbedingungen: keine Produktivbereitstellung, keine neuen Agent-Pakete, keine Azure-Ressourcen und keine echten Zugangsdaten ohne ausdrückliche Freigabe. ADRs: CONNECT-010..012, INFRA-008/009, PLATFORM-011/012.

## Artikel per MCP in den persönlichen Blog bringen (ADR-PUBLIC-009)
1. Der KI-Assistent ruft `article_create_draft` auf, schreibt den vollständigen Artikel selbst in `markdown` und setzt optional `area: "outside"` (persönlicher Blog) oder `blog` (technischer Blog) als **Vorschlag**.
2. Der Auftrag erscheint in BlogSite unter **Redaktion → Freigabe** als Prüfaufgabe.
3. Im Freigabeformular wählt der Publisher im Feld **Bereich** endgültig: Technischer Blog, KI-Recherche oder Persönlicher Blog (Outside). Erst „Veröffentlichen“ macht den Text öffentlich.
4. Später verschieben: **Redaktion → Artikel → Verschieben nach …**. Die alte Adresse leitet dauerhaft (301) in den neuen Bereich weiter; Versionen bleiben unverändert.

## Berechtigungsprofile, Einrichtung und Diagnose (ADR-CONNECT-020)
Zentrale Registry `Profiles`, `engineering:propose` für einzeln freigegebene OAuth-Clients, Setup-Schritt 13 und Cockpit-Assistent, Diagnose (`mcp_diagnose`) und Lifecycle-Hinweise. Einrichtung, Upgrade, Entra, Client-Konfiguration, Kompatibilität und Fehlerbehebung: [MCP-SCOPE-MANAGEMENT](MCP-SCOPE-MANAGEMENT.md).
