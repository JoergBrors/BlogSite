# BlogSite – Identity & Access Management
Datum: 2026-12-17
Status: Architekturentscheidung zur Umsetzung
Verbindlichkeit: MUST (verpflichtend)

## ADR-IAM-001 – Authentifizierung
Microsoft Entra ID ist zentraler Identity Provider. Single-Tenant, OpenID Connect, Authorization Code Flow mit PKCE, serverseitiger vertraulicher PHP-Client. MFA über Entra ID und Conditional Access. Serverseitige Sessions. Öffentlicher Zugriff ohne Anmeldung. Keine lokalen Benutzerpasswörter; die bisherige lokale Passwortauthentifizierung wird ersetzt.

## ADR-IAM-002 – Standardrollen
Rollen werden explizit über Entra App Roles zugewiesen, sind kombinierbar und werden serverseitig ausgewertet. Anmeldung allein gewährt keine geschützten Rechte.

| Rolle | Technischer Name | Aufgabe |
|---|---|---|
| Besucher | Anonymous | Veröffentlichte Inhalte |
| Benutzer | BlogSite.User | Persönlicher Bereich |
| Autor | BlogSite.Author | Artikel und Entwürfe erstellen |
| Redakteur | BlogSite.Editor | Redaktionelle Bearbeitung |
| Reviewer | BlogSite.Reviewer | Inhalte und Quellen prüfen |
| Publisher | BlogSite.Publisher | Geprüfte Artikel veröffentlichen |
| Administrator | BlogSite.Admin | Anwendung administrieren |
| Auditor | BlogSite.Auditor | Audit-Protokolle einsehen |
| KI-Agent | BlogSite.Agent | Aktualisierungsvorschläge einreichen |

Agent als separate Anwendungsidentität, keine menschliche Benutzeridentität.

## ADR-IAM-003 – Berechtigungsmatrix
> Geändert durch ADR-IAM-015: Administrator und Reviewer haben redaktionelle Aufsicht (alles bearbeiten und prüfen); Veröffentlichen bleibt beim Publisher. Alle anderen nur Eigenes und Zugewiesenes.
✓ = erlaubt; – = nicht erlaubt. Rollen additiv, Funktionstrennung bleibt bindend. Öffentliche Inhalte sind auch für Agenten ohne Anmeldung erreichbar; die Matrix beschreibt geschützte Funktionen und menschliche Navigation.

| Berechtigung | Public | User | Author | Editor | Reviewer | Publisher | Admin | Auditor | Agent |
|---|---|---|---|---|---|---|---|---|---|
| Öffentliche Artikel und Suche | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| Persönlicher Bereich | – | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| Eigene Entwürfe erstellen | – | – | ✓ | ✓ | – | – | – | – | – |
| Zugewiesene Inhalte bearbeiten | – | – | ✓ | ✓ | – | – | – | – | – |
| Review durchführen | – | – | – | – | ✓ | – | – | – | – |
| Veröffentlichung | – | – | – | – | – | ✓ | – | – | – |
| Anwendung administrieren | – | – | – | – | – | – | ✓ | – | – |
| Audit lesen | – | – | – | – | – | – | – | ✓ | – |
| KI-Vorschläge einreichen | – | – | – | – | – | – | – | – | ✓ |

Admin erhält nicht automatisch redaktionelle Rechte. Objektbezogene Eigentümer- und Zuweisungsprüfungen sind zusätzlich erforderlich.

## ADR-IAM-004 – Öffentliche und geschützte Bereiche
- Public: Home, Suche, Technischer Blog, KI-Recherchen.
- Authentication: /auth/login, /auth/callback, /auth/logout.
- Workspace: /workspace, /workspace/articles, /workspace/drafts, /workspace/reviews, /workspace/publishing.
- Administration: /admin, /admin/settings, /admin/identities.
- Audit: /audit.
- Agent API: /api/agent.

Jeder geschützte Endpunkt prüft Berechtigungen serverseitig. Ausgeblendete Menüpunkte sind keine Sicherheitsmaßnahme. Die Agent API akzeptiert ausschließlich dafür ausgestellte und validierte Access Tokens mit passender Anwendungsrolle; keine ID Tokens als API-Zugangsnachweis.

## ADR-IAM-005 – Security by Design
- Tokenvalidierung mit etablierter Bibliothek: Signatur, Issuer, Audience, Tenant, Gültigkeitsdauer und passende Tokenart; OIDC Discovery und JWKS.
- State, Nonce, PKCE; registrierte exakte Redirect-URIs; HTTPS.
- Identität anhand tid und oid, nicht E-Mail.
- Deny by Default, Least Privilege, keine automatische Rechtevergabe bei Erstanmeldung.
- Secure, HttpOnly und SameSite Session-Cookies, Session-ID-Wechsel nach Login, CSRF-Schutz, Rate Limits.
- Zeitlich begrenzte Sessions und erneute Rollenvalidierung. Konkrete maximale Revalidierungsfrist vor Abnahme festlegen und testen.
- Keine Tokens im Local Storage; keine Secrets im Repository oder öffentlichen Webroot.
- Keine geschützten Inhalte im PWA-Cache; geschützte Antworten mit Cache-Control: no-store.
- Keine ungeschützte lokale Ersatzanmeldung bei Entra-Ausfall. Öffentlicher Blog bleibt ohne Entra erreichbar.

## ADR-IAM-006 – Redaktioneller Freigabeprozess
Entwurf → Bearbeitung → Review → Freigabe → ausdrückliche Veröffentlichung durch Publisher. Abgelehnte Reviews führen zurück zur Bearbeitung. Vier-Augen-Prinzip: Autoren dürfen eigene Änderungen nicht selbst reviewen. Änderungen an geprüfter Fassung invalidieren die Freigabe. Freigabe ist an die exakte Version gebunden. KI-Agent darf niemals veröffentlichen. Frühere veröffentlichte Versionen bleiben wiederherstellbar.

## ADR-IAM-007 – Apple-orientierte Navigation
Desktop: linke Sidebar, rollenabhängige Arbeitsbereiche, Profilmenü, schneller Aufgabenwechsel, Tastatursteuerung und permanente Navigation.
Mobile PWA: untere Tab-Navigation, rollenabhängiger Workspace, Profil-Schaltfläche, kompakte Aktionsmenüs, Touch-optimierte Bedienung und kontextabhängige Navigation.
Öffentliche Navigation bleibt unabhängig vom Anmeldestatus verfügbar. Home führt direkt zur öffentlichen Startseite.

## ADR-IAM-008 – Identity und private Verschlüsselung
Entra ID ersetzt nicht age. Authentifizierung, Zugriffsrechte und Besitz des Entschlüsselungsschlüssels sind unabhängig. Auch Administratoren können private Entwürfe auf STRATO nicht entschlüsseln. Private Reviews finden außerhalb des Webspaces im vertrauenswürdigen lokalen Autoren-Workflow statt. Private Schlüssel bleiben ausschließlich außerhalb von STRATO; kein privater Klartext in Logs, Suche, Cache oder Backups.

## ADR-IAM-009 – Audit
Anmeldungen, verweigerte Zugriffe, Reviews, Freigaben, Veröffentlichungen und administrative Änderungen protokollieren. Keine Tokens, privaten Texte oder Entschlüsselungsschlüssel protokollieren. Lokale Protokolle sind bei kompromittiertem Host nicht manipulationssicher.

## ADR-IAM-010 – Abnahmekriterien
| Test | Erwartung |
|---|---|
| Anonymer Besucher | Öffentliche Artikel und Suche verfügbar |
| Anonymer Adminzugriff | Zugriff verweigert |
| Benutzer ohne App Role | Keine geschützten Rechte |
| Autor ruft Admin-API auf | HTTP 403 |
| Reviewer prüft eigene Änderungen | Verweigert |
| Publisher veröffentlicht ungeprüfte oder nach Review geänderte Version | Verweigert |
| Agent versucht Veröffentlichung | Verweigert |
| Fremder Tenant oder manipuliertes Token | Abgelehnt |
| Rollenentzug | Wirksam spätestens nach festgelegter Revalidierungsfrist |
| Entra-Ausfall | Öffentlicher Blog verfügbar |
| Offline-PWA | Ausschließlich öffentliche Inhalte |
| Admin ohne age-Schlüssel | Keine Entschlüsselung möglich |

## Offene Voraussetzungen und Grenzen
Single Tenant, App Roles, Vier-Augen-Prinzip und getrennte Admin-/Publisher-Rollen sind zusätzliche Architekturentscheidungen. Entra-Lizenzvoraussetzungen, Conditional Access, konkrete Session-Fristen sowie STRATO-PHP-, HTTPS- und ausgehende HTTPS-Fähigkeiten sind vor Implementierung beziehungsweise Abnahme zu prüfen. Das Vier-Augen-Prinzip erfordert mindestens zwei geeignete menschliche Identitäten. Kein Live-Deployment, keine Entra-Konfiguration und keine Tests mit echten Zugangsdaten ohne ausdrückliche Freigabe. Diese ADRs definieren die Architektur; sie sind kein Nachweis implementierter oder getesteter Funktionen.

## Umsetzungsstand: Admin- und Audit-Oberfläche

- `/audit` (Berechtigung `audit.read`, nur Auditor): schreibgeschützte Ereignisliste mit Filtern (Typpräfix, Ergebnis, Kennung, Zeitraum), Seitenwechsel per ID, Auffälligkeiten der letzten 24 Stunden. Ungültige Filterwerte liefern bewusst keine Treffer. Es gibt keine schreibenden Aktionen; der Aufruf wird selbst als `audit.view` protokolliert. Das Audit enthält nur pseudonyme Kennungen, neutrale Objekt-IDs und gekürzte Adress-Hashes.
- `/admin` (Berechtigung `admin`): Systemzustand (PHP, Migrationen angewendet/ausstehend, Agenten, MCP-Server, offene Prüfaufgaben) und Einstieg in `/admin/agenten`. Admin hat weiterhin weder redaktionelle noch Audit-Leserechte (Funktionstrennung); Benutzer und Rollen werden nur in Entra verwaltet.
- Beide Seiten sind `no-store`, ohne Service-Worker-Cache und verweigern ohne Rolle mit 403 plus Audit-Eintrag.
- Tests: `tests/Unit/AuditReaderTest.php`, `tests/e2e/admin-audit.mjs`.
- CSV-Export: `/audit/export.csv` (nur Auditor, aktueller Filter, höchstens 10.000 Zeilen, `no-store`, Anhang, Rate-Limit 5/min). Zellen mit Formelzeichen am Anfang (`= + - @`, Tab, CR) werden mit `'` entschärft (CSV-Injection). Der Export wird als `audit.export` samt Filter protokolliert.
- Benutzerübersicht: `/admin/benutzer` (nur Admin, schreibgeschützt). Migration 009 `known_users` speichert bei jeder Anmeldung nur oid und bekannte App Roles der letzten Anmeldung, Zeitpunkte und Zähler, keine Namen oder E-Mail-Adressen. Hinweise: Rollenkonflikt (Autor/Redakteur zusammen mit Reviewer/Publisher), seit über 90 Tagen nicht angemeldet. Rollen werden nur in Entra geändert; Änderungen erscheinen erst nach der nächsten Anmeldung. Tests: `UserDirectoryTest`, `admin-audit.mjs`.
- Offen: Rollenstand in Echtzeit (würde Microsoft Graph und weitere Berechtigungen brauchen, eigene Entscheidung).

### Audit-Aufbewahrung (Umsetzungsstand)

- Frist über `AUDIT_RETENTION_DAYS` (mindestens 90 Tage; leer oder ungültig = es wird **nie** gelöscht). **Die konkrete Frist ist noch nicht festgelegt** und muss vor Produktion mit Datenschutz/Recht entschieden werden (ADR-SEC-001).
- Gelöscht wird nie im Webprozess und nie durch Rollen der App. Nur `tools/audit-prune.php` (Cron oder von Hand): Standard ist ein Trockenlauf; `--apply` verlangt `--archive=<neue Datei>`. Das Archiv (JSON-Lines, SHA-256-Datei daneben) enthält exakt die zu löschenden Ereignisse, wird nie überschrieben und darf nicht im Webverzeichnis liegen. Erst bei vollständigem Archiv wird gelöscht; der Vorgang erscheint als `audit.prune` im Audit.
- Das Archiv gehört auf ein externes, geschütztes Ziel (Ziel aus ADR-SEC-001); die Übertragung dorthin ist nicht automatisiert.
- Tests: `tests/Unit/AuditRetentionTest.php`.

### Aufbewahrung der Audit-Archive

- Archive aus `tools/audit-prune.php` (JSON-Lines + `.sha256`) werden mit `tools/audit-archive.php` geprüft und aufbewahrt: `verify <Datei>` (Prüfsumme, Zeilenformat, aufsteigende IDs), `list <Verzeichnis>` und `purge <Verzeichnis>`.
- Frist `AUDIT_ARCHIVE_RETENTION_DAYS` (mindestens 365 Tage, gerechnet ab dem **neuesten Ereignis im Archiv**, nicht ab Dateidatum). Leer oder ungültig = es wird nie gelöscht. **Die konkrete Frist ist noch festzulegen** (Datenschutz/Recht, ADR-SEC-001).
- `purge` ist standardmäßig ein Trockenlauf, löscht nur vollständig geprüfte, abgelaufene Archive (samt Prüfsummendatei) und protokolliert `audit.archive_purge`. Beschädigte oder manipulierte Archive werden nie gelöscht, sondern als DEFEKT gemeldet (Exitcode 1), damit sie untersucht werden.
- Die Archive gehören auf ein externes, geschütztes Ziel mit eigener Zugriffskontrolle; Übertragung und Zugriffsschutz dort sind nicht Teil der App. Ein Prüflauf (`list`) sollte regelmäßig laufen (Cron oder manuell).
- Gegen heimliches Ersetzen von Archiv und Prüfsumme gemeinsam schützt dies nicht; dafür müsste die Prüfsumme getrennt (z. B. im Audit oder extern) hinterlegt werden. Offen.
- Tests: `tests/Unit/AuditArchiveTest.php`; die Werkzeuge liefen einmal von Hand gegen die Dev-Datenbank (Archivieren, Prüfen, Trockenlauf, Löschen).

## Umsetzungsstand: Session-Revalidierung

- **Ziel:** Rollenentzug oder Deaktivierung in Entra wirkt nach spätestens `SESSION_REVALIDATE_SECONDS` (Vorschlag **600 s**, begrenzt auf 300–1800 s), nicht erst nach Ablauf der Sitzung. Die Frist ist ein **Vorschlag und noch nicht freigegeben** (offener Punkt aus ADR-IAM-005/SEC-001).
- **Verfahren:** Ist die Frist überschritten, wird bei einem GET auf `/workspace`, `/admin` oder `/audit` per OIDC Authorization Code + PKCE mit `prompt=none` (stille Neubestätigung, keine Oberfläche) bei Entra nachgefragt. Das ID-Token enthält die aktuellen App Roles. Passt die Person (`tid`, `oid`), werden Rollen und Name übernommen, die Sitzungs-ID wird erneuert, das Rücksprungziel ist auf lokale Pfade im geschützten Bereich beschränkt (kein Open Redirect). CSRF-Token und die **absolute Obergrenze** (60 min seit Anmeldung) bleiben unverändert.
- **Fail closed:** Jeder Fehler (`login_required`, `interaction_required`, anderer Benutzer, abgelehnt) beendet die Sitzung und verlangt eine normale Anmeldung. Eine Rollenänderung erscheint im Audit als `auth.revalidate` (`roles_changed` bzw. `unchanged`), Fehler als Fehlschlag.
- **Schreibende Anfragen** (POST usw.) werden bei überfälliger Revalidierung **nicht ausgeführt** und nicht umgeleitet (HTTP 409 mit Hinweis, Seite neu laden), damit weder Daten verloren gehen noch eine Aktion mit veralteten Rechten läuft.
- **Nicht betroffen:** Maschinen-Tokens der Agenten-API (werden bei jedem Aufruf geprüft). Ohne konfigurierte Entra-Anmeldung (Dev) ist die Revalidierung inaktiv.
- **Datenschutz:** Es wird kein ID-Token gespeichert (`id_token_hint` entfällt); die Benutzerübersicht aktualisiert nur den Rollenstand, nicht den Anmeldezähler.
- **Tests:** `tests/Unit/SessionRevalidationTest.php` (Entscheidungen, Frist-Grenzen, Rücksprungziele, Rollenwechsel nur für dieselbe Person, CSRF/Obergrenze bleiben), `OidcClientTest` (`prompt=none` nur auf Anforderung, PKCE bleibt). **Nicht getestet:** der Ablauf gegen echtes Entra (Verhalten von `prompt=none` bei abgelaufener SSO-Sitzung, Browser mit blockierten Drittanbieter-Cookies, Conditional Access/MFA-Anforderungen können eine sichtbare Anmeldung erzwingen, was hier als normaler Neulogin endet).
- **Folgen für Betrieb:** Zusätzlich eine Weiterleitung alle 10 Minuten je aktiver Person (gering). `SECRET-ROTATION.md`, Abschnitt 3.7: Rollenentzug wirkt jetzt nach der Revalidierungsfrist.

**Fortschreibung (Control Plane):** Neue App Roles und runtime-bezogene Berechtigungen (ADR-PLATFORM-006/-007). Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).
