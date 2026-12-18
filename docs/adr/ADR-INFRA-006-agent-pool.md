# ADR-INFRA-006 – KI-Agent-Pool (MCP-, Recherche- und Crawler-Agenten)

Status: angenommen (vom Betreiber ausdrücklich beauftragt). Ergänzt ADR-INFRA-005 (Agenten, Scheduler, MCP-Registry). Stand: 2026-12-18.

## Entscheidung
1. Agenten sind eigenständige Dienste (Azure Function oder Web App, Paket `agent-pool/`), nie auf STRATO. Jeder Agent ist ein **MCP-Server** (Streamable HTTP, `/mcp`) und hat eine Art: `research` (aktualisiert eine Recherche nach Zeitplan), `crawler` (ruft freigegebene Quellen ab), `mcp` (fasst eingebundene Quellen zusammen).
2. **Pool-Verwaltung durch den Blog-Server** (`/admin/pool`, Rolle Admin, CSRF, Audit). Konfiguration je Agent (Thema, Anweisung, Provider, Modell, Quell-Allowlist, Aktualisierungsintervall, Werkzeuge) wird streng validiert (unbekannte Felder verboten, keine Zugangsdaten) und liegt **nur verschlüsselt** in der Datenbank (`ConfigVault`: XChaCha20-Poly1305, eigener Schlüsselring `POOL_CONFIG_KEYS` in `config/.env`, an Agentenname gebunden, Rotation mit `tools/pool-key.php reencrypt`).
3. **Auslieferung nur als age-Chiffrat**: Der Agent holt seine Konfiguration mit seiner Entra-Maschinenidentität (`POST /api/agent/pool/config`, Berechtigung `agent.pool`, Zuordnung über Objekt-ID). Der Server verschlüsselt das Paket mit **age (X25519)** an den öffentlichen Schlüssel des Agenten. Der **private age-Schlüssel liegt nur beim Agenten** (Key Vault / App-Einstellung), nie beim Blog-Server, in der Datenbank oder in Git. PHP kann bewusst nur verschlüsseln.
4. **Schlüsselaustausch (age)**: Agent erzeugt neues Paar und schlägt den öffentlichen Schlüssel vor (`/pool/key/propose`) → ein Admin gleicht den **Fingerabdruck** ab und bestätigt → ab dann wird das Paket an alten und neuen Schlüssel ausgeliefert → der Agent bestätigt nach erfolgreichem Lesen (`/pool/key/promote`) → neuer Schlüssel aktiv, alter entfällt. Ohne menschliche Bestätigung ist keine Promotion möglich (verhindert Unterschieben eines Schlüssels).
5. **Mitglieder/Verschachtelung**: Ein Agent bindet registrierte MCP-Server (`mcp_servers`, Deny-by-Default-Werkzeuge) und andere Pool-Agenten als Quellen ein. Zyklen und Tiefe >10 werden abgelehnt. Ausgehende Aufrufe zu Pool-Agenten nutzen ein Entra-Token der Managed Identity für deren Zielgruppe; Quellinhalte sind unvertrauenswürdige Daten und werden abgegrenzt an das Modell gegeben.
6. **Eingehende Absicherung am Agenten**: nur Entra-JWT (RS256, JWKS des Mandanten, Aussteller, Mandant, Zielgruppe, Ablauf) und erlaubter Aufrufer (Objekt-ID-Liste oder App-Rolle `BlogSite.Agent`); sonst 401 ohne Begründung. Fehler im Werkzeug liefern keine Interna.
7. **Recherche-Aktualisierung**: Der Agent aktualisiert seine Recherche nach `refresh_minutes` (Timer bzw. beim Abruf, wenn veraltet oder Konfigurationsversion neu). Ergebnisse sind öffentlich gedachte Recherche; **keine privaten Inhalte** im Agenten oder im Modellaufruf. Veröffentlichung bleibt ausschließlich menschlich (ADR-INFRA-005).
8. **Betriebsdaten im Repo**: `config/pool.env.example` (keine Geheimnisse), `tools/pool-env.ps1` (prüft, setzt GitHub-Variablen/Azure-App-Einstellungen; Trockenlauf ist Standard), `tools/setup-github-identity.ps1` (Entra-App + OIDC-Föderation + Rolle; Trockenlauf Standard, kein Client Secret). `-Apply` nur nach ausdrücklicher Freigabe.

## Bedrohungen und Gegenmaßnahmen
| Bedrohung | Maßnahme |
|---|---|
| DB-Dump enthüllt Agentenkonfiguration | nur ConfigVault-Chiffrat; Schlüsselring außerhalb von DB und Webroot |
| Abfangen/Abgreifen der Auslieferung | age-Chiffrat an Agentenschlüssel; Token nötig; Zuordnung per Objekt-ID |
| Unterschieben eines fremden age-Schlüssels | Fingerabdruck-Bestätigung durch Admin, Audit |
| Zyklen/Amplification über Agenten | Zyklenprüfung, Tiefe, Rate Limit, Größenlimits |
| Prompt-Injection über Quellen | abgegrenzte Daten, Werkzeuge nur vom Betreiber festgelegt |
| SSRF über Crawler | Allowlist, nur https/443/öffentliche Hosts, keine Weiterleitungen (`runner/src/sources.mjs`) |
| Geheimnisse in Konfiguration | Feld-Whitelist, `pool-env.ps1` lehnt Geheimnismuster ab |

## Teststand
Automatisiert: PHP-Tests (`PoolTest`: Empfängerprüfung, Chiffratformat, Tresor/Rotation/Bindung, strenge Validierung, Zyklen, Schlüsselaustausch, Neuverschlüsselung), Interop PHP→Node (`tests/e2e/pool-age-interop.mjs`, Größen 0…200 000 Byte), Node-Tests (`agent-pool`: JWT, MCP-Kern, Konfig-Client mit Schlüsselwechsel, App-Ende-zu-Ende mit Mock), PowerShell-Trockenläufe. Gleicher Fingerabdruck in PHP und Node geprüft.
**Nicht getestet:** reale Azure-Function-/Web-App-Bereitstellung, Managed-Identity-Token, echter Entra-Login/-Föderation, echte Modellaufrufe, HTTP-Endpunkt `/api/agent/pool/*` gegen echtes Maschinentoken (Logik getestet, Routing nur syntaktisch), Admin-Seite im Browser.
## Auslegung
„Eigener Schlüssel“ = Konfigurationsschlüsselring des Blog-Servers plus je Agent ein eigenes age-Paar. Hosting: Azure Function oder Web App; Abholung per Pull durch den Agenten (kein STRATO-Cron nötig).

## Ergänzung 2026-12-18: Admin-Bereich neu geordnet
Navigation: Übersicht · Einstellungen · Agent-Pool · Zeitpläne und Jobs (Runner-Agenten) · MCP-Quellen · Benutzer. Neu: `/admin/einstellungen` (`src/Admin/Settings.php`) ändert Datenbank, Anwendung, Entra-IDs, Aufbewahrung, E-Mail und Sicherheitsausnahmen. Regeln: nur Rolle Admin, CSRF, Rate-Limit, strenge Feldvalidierung, Geheimnisse nie angezeigt (leer = unverändert), neue DB-Zugangsdaten werden vor dem Speichern getestet (`Db::test`), riskante Änderungen (Basis-URL, Entra) brauchen Bestätigung, Audit nur mit Schlüsselnamen. Nicht änderbar im Web: Entra-Zertifikat/-Schlüssel, SMTP-Passwort (nur `.env.local`), `APP_SECRET`, age-Empfänger. Das Runner-Agentenformular erzeugt die Definition aus Feldern statt rohem JSON. Test: `tests/Unit/SettingsTest.php`, `tests/e2e/admin-settings.mjs`.
