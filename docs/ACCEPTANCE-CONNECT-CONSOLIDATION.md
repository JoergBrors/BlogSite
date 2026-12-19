# Abnahmebericht – Konsolidierung BlogSite Connect

Stand: Branch `feature/connect-consolidation`. Legende: **I** implementiert · **T** automatisiert getestet (Stand unten) · **P** produktiv verifiziert (auf brors.org). Nichts aus diesem Branch ist produktiv; **P** gilt daher überall „nein“, außer wo vermerkt.

Testlauf (lokal, Windows, PHP 8.5, MariaDB-Dev): PHPUnit 294 Tests / 1535 Assertions · agent 19 · runner 25 · author-app 35 · release-manifest 4 · E2E (gegen Dev-Server): agent-interop, author-interop, connect-admin, admin-settings, smoke, i18n grün. Smoke meldet weiterhin zwei bereits vor dem Branch vorhandene Konsolenmeldungen (503/404-Ressourcen).

| § | Kriterium | I | T | P | Nachweis / Lücke |
|---|---|---|---|---|---|
| 1 | Alter Agent-Pool entfernt (Code, Menü, API, Scope, Werkzeuge, CI) | ja | ja | nein | `ConnectTest`, `connect-admin.mjs`; Migration `016_drop_agent_pool.sql` (destruktiv, vom Auftraggeber freigegeben) entfernt `pool_*` und `legacy_pool_agent_id`; lokal angewendet, Übernahme-Assistent entfernt; **live erst nach Deploy, vorher Backup** |
| 2 | Administration: Übersicht/Einstellungen/Verbindungen/Agenten/Jobs/MCP/Benutzer, Diagnose, Funktionsbearbeitung | ja | ja | nein | `connect-admin.mjs`, `ConnectTest`; kein Verbindungstest von der Serverseite aus (nur Diagnose und Test in der Komponente) |
| 3 | Connect-Sicherheit | ja | teils | nein | RFC 9421, Nonce, Zeitfenster, Rate-Limit, Widerruf getestet; **STRATO-Header-Durchleitung nicht verifiziert** (Audit-Grund `unknown_key` vs. `malformed` im Live-Audit prüfen); keine eigene Krypto (WebCrypto, OpenSSL, @peculiar/x509) |
| 4 | Docker-Release, Manifest, Support-Downloads | ja | teils | nein | amd64+arm64 lokal gebaut (kein Push); Manifest-Verifikation und kompatibilitätsabhängige Support-Anzeige getestet; `deploy-strato.yml` mit `release_version` nur Syntax geprüft; **Release-Workflows (Cosign, Attestation, GHCR) nie gelaufen**; kein Compose-Start geprüft |
| 4 | Ablauf Docker → Pairing → Rechercheauftrag | ja | ja | nein | `agent-interop.mjs` (Node-Agent, Mock-Adapter; Container nicht beteiligt) |
| 5 | MCP-Gateway in Job-Verarbeitung, SSRF/DNS-Pinning, lokale Ziele, untrusted | ja | ja | nein | `gateway.test.mjs`, `adapters.test.mjs`; nicht gegen echten externen MCP-Server/Container getestet |
| 6 | Agenten-Editor, Provider OpenAI/Anthropic/Google/Azure, Crawler, nie veröffentlichen | ja | ja | nein | Provider nur mit Fake-fetch; Editor per HTTP getestet, **kein Browser-Test**; lokale Definitionen laufen nicht automatisch nach Zeitplan |
| 7 | Author App: Instanzen, Übertragung verschlüsselter Entwürfe, Eigentümer, CORS | ja | teils | nein | `ConnectTest`, `connect.test.js`; **kein Browser-E2E gegen echten Server mit CORS**; Anhänge gehen im Chiffrat des Entwurfs mit (kein separater Endpunkt) |
| 8 | Author-App-Deployment, Sicherheitsunterschiede, Schlüsselspeicher | ja (Doku) | teils | nein | ADR-AUTHOR-APP-003; SRI/CSP getestet; **Bicep nicht kompiliert**, Workflow nie gelaufen; Companion/OS-Schlüsselspeicher bewertet, nicht umgesetzt |
| 9 | Support-Anleitungen vollständig, Setup-Wizard um Connect/Release/Support/Legal | ja | ja | nein | 14 Anleitungen + 3 Referenzen (de/en), Wizard-Schritt 12 (optional) mit `WizardTest`; Rendering des Schritts nur per Syntaxprüfung, nicht im Browser |
| 10 | Unit/Integration/Browser/Migrationstests | ja | teils | – | siehe Testlauf; Migrationen 001–015 per `MigratorTest`/`migrate.php`; Browser-Tests nur vorhandene E2E |
| 10 | Neuinstallation und Update | – | teils | nein | Migration 015 auf bestehender Dev-DB angewendet (Update); frische Installation per Wizard **nicht** durchgespielt |

## Bekannte offene Punkte (ehrlich)

- Keine Veröffentlichung, kein Deployment, kein Azure, keine destruktive Migration ohne ausdrückliche Freigabe.
- Entra-GitHub-Runner (`agent-runner.yml`, `pool-env*.ps1`, `setup-github-identity.ps1`, `pool.env.example`) auf Entscheidung des Auftraggebers entfernt.
- Offene Entscheidungen: Vor dem Deploy Backup (Migration 016 löscht die Pool-Tabellen beim ersten Request); GitHub-Umgebungen `release` und `author-app-static` mit Prüfern anlegen.
- Der Fix-Deploy `50487660934` wartet auf Freigabe in `strato-production`.
