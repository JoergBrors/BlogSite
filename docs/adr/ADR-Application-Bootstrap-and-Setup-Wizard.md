# ADR – Application Bootstrap & Setup Wizard

- **Status:** Vorgeschlagen
- **Datum:** 2026-12-17
- **Projekt:** BlogSite
- **Geltungsbereich:** STRATO, PHP, MariaDB, Microsoft Entra ID, MCP und KI-Agenten

## 1. Kontext und Entscheidung

BlogSite MUSS bei der Erstinstallation einen geschützten, deutschsprachigen Setup-Assistenten anbieten. Alle erforderlichen Konfigurationsparameter werden geführt abgefragt und validiert. Der Assistent folgt den bestehenden Desktop-, Mobile- und Barrierefreiheitsrichtlinien. Die Anwendung benötigt keinen permanenten Hintergrundprozess. Öffentliche Artikel bleiben nach Abschluss ohne Anmeldung erreichbar.

## 2. Einrichtungsschritte

| Schritt | Inhalt |
|---|---|
| 01 | Systemvoraussetzungen und STRATO-Kompatibilität |
| 02 | MariaDB: Host, Port, Datenbank, Benutzer, Passwort, ggf. TLS |
| 03 | Basis-URL, Seitentitel, Sprache, Zeitzone, Medienlimits |
| 04 | Entra ID: Tenant ID, Client ID, Kontotyp, Rollen |
| 05 | Zertifikatserstellung und Download des öffentlichen Zertifikats |
| 06 | Interaktive Entra-Konfigurationscheckliste |
| 07 | Anmeldung und Rollenprüfung |
| 08 | Öffentlicher age-Empfängerschlüssel und lokaler Autoren-Workflow |
| 09 | Optionale MCP-Server: URL, Transport, Authentifizierung, Freigaben |
| 10 | Optionale KI-Agenten: Anbieter, Modell, Quellen, Zeitplan, Budget, Zugangsdaten |
| 11 | System- und Sicherheitsprüfung, Datenbankmigrationen |
| 12 | Abschluss und Sperrung des Setup-Assistenten |

Optionale Komponenten können übersprungen und später eingerichtet werden. Geheimnisse werden maskiert eingegeben, niemals erneut im Klartext angezeigt und außerhalb des öffentlichen Webroots gespeichert. Konfigurationen werden erst nach erfolgreicher Validierung aktiviert; Migrationen müssen wiederholbar sein.

## 3. Systemprüfung

Der Assistent MUSS PHP-Version, PDO/MySQL-Treiber, MariaDB-Version, OpenSSL, HTTPS, Dateirechte, geschützte Verzeichnisse, Datenbankzugriff, Upload- und Speicherlimits, ausgehende HTTPS-Verbindungen zu Entra sowie verfügbare Cron-/SSH-/SFTP-Möglichkeiten prüfen, soweit technisch feststellbar. Nicht automatisch prüfbare Tarifmerkmale werden als manuelle Aufgaben ausgewiesen. Kritische Fehler blockieren den Abschluss. Zustände: erfolgreich, Warnung, Fehler, nicht geprüft. Ohne geeigneten Cron laufen Agenten extern; kein ungeschützter HTTP-Cron.

## 4. Microsoft Entra ID

Standardmäßig wird eine Single-Tenant-Webanwendung mit OpenID Connect, Authorization Code Flow und PKCE (S256) verwendet. Die vertrauliche PHP-Anwendung authentifiziert sich am Token-Endpunkt mittels zertifikatsbasierter Client Assertion anstelle eines dauerhaft gespeicherten Client Secrets. Die Umsetzung MUSS eine geeignete etablierte Bibliothek verwenden und Signatur, Issuer, Audience, Ablauf, Nonce und State prüfen. Rollen werden serverseitig anhand validierter Claims und der bestehenden Identity-ADR ausgewertet. Fehlende Rollen führen zur Zugriffsverweigerung auf geschützte Funktionen.

Abgefragt beziehungsweise angezeigt werden Tenant ID, Client ID, Kontotyp, kanonische HTTPS-Basis-URL, exakte Redirect URI, gegebenenfalls Front-Channel-Logout-URL, Rollen und Zertifikatsgültigkeit. URLs werden aus der konfigurierten Basis-URL erzeugt, nicht aus ungeprüften Host-Headern. Microsoft Graph-Berechtigungen werden nur bei einer konkret begründeten Funktion angefordert.

## 5. Zertifikatserstellung

Der Setup-Assistent MUSS über OpenSSL ein Schlüsselpaar und ein X.509-Zertifikat erzeugen können. Vorgeschlagener Standard: RSA 3072 Bit, SHA-256, zwölf Monate Gültigkeit. Ein selbstsigniertes Zertifikat dient als registrierte Client-Anmeldeinformation, nicht als TLS-Serverzertifikat.

| Datei / Information | Verwendung |
|---|---|
| `blogsite-entra.cer` | Öffentliches Zertifikat zum Upload in Entra |
| `blogsite-entra.crt` | Öffentliches Zertifikat im PEM-Format |
| `blogsite-entra.key` | Privater Schlüssel, ausschließlich serverseitig |
| Fingerabdruck, Seriennummer, Ablaufdatum | Identifikation und Betriebsüberwachung |

Der private Schlüssel MUSS außerhalb des Webroots mit restriktiven Dateirechten gespeichert werden. Er darf nicht über die Oberfläche herunterladbar sein und nicht in Git, Logs oder PWA-Caches gelangen. Betriebsbackups mit diesem Schlüssel sind besonders zu schützen. Eine kompromittierte PHP-Anwendung kann gegebenenfalls auf ihren eigenen Entra-Schlüssel zugreifen; die Zertifikatsauthentifizierung beseitigt dieses Risiko nicht.

**Strikte Trennung:** Der private age-Schlüssel für redaktionelle Inhalte wird niemals auf STRATO erzeugt, gespeichert oder hochgeladen. Auf STRATO befindet sich höchstens der öffentliche age-Empfängerschlüssel. Private Titel, Texte, Tags und Dateinamen werden lokal verschlüsselt. Eine kompromittierte Hosting-Umgebung darf keinen privaten Entschlüsselungsschlüssel vorfinden.

## 6. Interaktive Entra-To-do-Liste

Der Setup-Assistent zeigt eine dynamische Checkliste mit Hilfetexten, Kopierfunktionen, Zertifikatsdownload und dem Link zum [Microsoft Entra Admin Center](https://entra.microsoft.com/).

- [ ] App registrations öffnen und BlogSite registrieren.
- [ ] Unterstützten Kontotyp auswählen (Standard: Single Tenant).
- [ ] Tenant ID und Application (Client) ID in BlogSite übernehmen.
- [ ] Unter Authentication die Plattform Web hinzufügen und die angezeigte Redirect URI exakt übernehmen.
- [ ] Gegebenenfalls die angezeigte Front-Channel-Logout-URL hinterlegen.
- [ ] Unter Certificates & secrets → Certificates das öffentliche Zertifikat hochladen und Fingerabdruck kontrollieren.
- [ ] App Roles gemäß Identity-ADR anlegen; JSON-Vorlage zum Kopieren bereitstellen.
- [ ] Unter Enterprise applications Benutzer bzw. Gruppen den App Roles zuweisen, insbesondere mindestens einen Administrator.
- [ ] Erforderliche API-Berechtigungen nur bei Bedarf vergeben; gegebenenfalls Admin Consent einholen.
- [ ] Anmeldung mit einem Administrator und die Rollenprüfung erfolgreich durchführen.

Manuell bestätigte Aufgaben müssen klar von technisch verifizierten Aufgaben unterscheidbar sein. Keine pauschalen Graph-Schreibrechte zur automatischen Einrichtung. Der Assistent erstellt die App Registration nicht eigenmächtig.

## 7. Rollen

Die bestehende Identity-ADR ist maßgeblich. Folgende Rollen sind lediglich Vorschläge, bis sie mit dieser abgeglichen wurden:

| Rolle | Zweck |
|---|---|
| BlogSite.Admin | Systemadministration |
| BlogSite.Author | Eigene Artikel erstellen |
| BlogSite.Editor | Artikel bearbeiten |
| BlogSite.Reviewer | Artikel und KI-Recherchen prüfen |
| BlogSite.Publisher | Freigegebene Artikel veröffentlichen |
| BlogSite.AgentManager | KI-Agenten verwalten |
| BlogSite.MCPManager | MCP-Integrationen verwalten |
| BlogSite.Reader | Authentifizierter Leser |

Öffentliche Lesezugriffe erfordern keine Rolle. Eine Agentenrolle darf nicht zur automatischen Veröffentlichung berechtigen.

## 8. Bootstrap-Sicherheit

- Ein kryptografisch zufälliger, einmaliger, zeitlich begrenzter Bootstrap-Token MUSS vor dem ersten Aufruf über einen geschützten administrativen Weg (z. B. SFTP) bereitgestellt werden. Serverseitig wird nur sein Hash gespeichert.
- Ohne gültigen Token werden keine Konfigurationsdetails offengelegt und keine Änderungen zugelassen.
- Ausschließlich HTTPS, CSRF-Schutz, Rate Limits, sichere Session-Cookies (Secure, HttpOnly, geeignete SameSite-Einstellung), Session-ID-Wechsel nach Autorisierung.
- Keine Zugangsdaten in URLs, Local Storage, Fehlerausgaben, Telemetrie oder Logs.
- Setup-Fortschritt serverseitig schützen; Wiederaufnahme nur nach erneuter Autorisierung.
- Parallele Setup-Vorgänge verhindern. Fehlende Datenbankverbindung darf eine bereits installierte Anwendung nicht erneut für das Setup öffnen.
- Abschluss erst nach erfolgreicher Entra-Anmeldung mit Administratorrolle und erfolgreicher Sicherheitsprüfung.
- Persistenter Installationsmarker außerhalb des Webroots; Bootstrap-Token nach Abschluss invalidieren und Setup-Endpunkte sperren.
- Wiederaktivierung ausschließlich über einen dokumentierten, administrativen Offline-/SFTP-/CLI-Weg, nicht über einen öffentlichen Reset-Endpunkt.
- Setup, Administration, Entwürfe und private Daten: `Cache-Control: no-store`; expliziter Ausschluss aus Service Worker und PWA-Cache.

## 9. Betrieb und Zertifikatswechsel

Nach der Erstinstallation stehen die Einstellungen in einem rollenbasierten Administrationscenter zur Verfügung: Systemübersicht, allgemeine Einstellungen, Identity & Access, Zertifikate, Datenbank, Security, MCP, KI-Agenten, geplante Aufgaben, Backup & Restore, Audit und System Health.

Zertifikatsmanagement MUSS Gültigkeit und Warnungen anzeigen (vorgeschlagen: 90, 60, 30, 7 Tage vor Ablauf). Ein neues Zertifikat wird zusätzlich in Entra hinterlegt, mit einer Client Assertion getestet und erst dann lokal aktiviert. Das bisherige Zertifikat bleibt bis zur erfolgreichen Prüfung als Rückfalloption erhalten und wird anschließend kontrolliert entfernt. Wechsel werden ohne Geheimnisse protokolliert. Ohne Cron erfolgt die Anzeige mindestens bei administrativen Aufrufen; externe Überwachung ist optional. Ein dokumentierter Wiederherstellungsweg für abgelaufene Zertifikate ist erforderlich.

## 10. Abnahmekriterien

| ID | Anforderung |
|---|---|
| SETUP-001 | Neuinstallation bietet ausschließlich geschützten Setup-Zugang. |
| SETUP-002 | Alle Pflichtparameter werden abgefragt und validiert. |
| SETUP-003 | Systemvoraussetzungen werden geprüft und Fehler blockieren den Abschluss. |
| SETUP-004 | Entra-Zertifikat und Schlüsselpaar können erzeugt werden. |
| SETUP-005 | Ausschließlich das öffentliche Zertifikat ist herunterladbar. |
| SETUP-006 | Entra-To-do-Liste enthält passende Werte und unterscheidet Prüfstatus. |
| SETUP-007 | Entra-Anmeldung und Administratorrolle werden tatsächlich geprüft. |
| SETUP-008 | Unterbrochene Initialisierung kann autorisiert fortgesetzt werden. |
| SETUP-009 | Setup bleibt nach Abschluss auch bei Datenbankausfall gesperrt. |
| SETUP-010 | Zertifikatsrotation mit getesteter Rückfalloption funktioniert. |
| SETUP-011 | Kein privater age-Schlüssel auf STRATO; synthetische private Inhalte bleiben verschlüsselt. |
| SETUP-012 | Keine Setup-/Admin-/Privatdaten im PWA-Cache. |
| SETUP-013 | Ungültige Tokens, falsche Rollen, CSRF und parallele Initialisierung werden abgewiesen. |
| SETUP-014 | Backup-/Restore-Verfahren einschließlich Installationsmarker und Zertifikatskonfiguration ist dokumentiert und lokal getestet. |

## 11. Konsequenzen und offene Punkte

Die Erstinstallation wird reproduzierbar und reduziert manuelle Konfigurationsfehler. Der zusätzliche Setup-Code vergrößert die Angriffsfläche und erfordert eigene Sicherheitstests. Ein Entra-Administrator muss die erforderlichen Mandantenaufgaben erledigen. Die konkrete STRATO-Tarifkompatibilität, PHP-Bibliothek, Rollenbezeichnungen, Callback-Routen und Zertifikatsparameter sind vor Implementierung beziehungsweise Abnahme zu verifizieren. Single Tenant, RSA-Schlüsselgröße, Gültigkeitsdauer und Warnintervalle sind vorgeschlagene Standards, keine bereits bestätigten Vorgaben.

## 12. Beziehungen zu anderen ADRs

Bidirektionale Verlinkung nach Abgleich der tatsächlichen Repository-Dateinamen erforderlich:

- Identity & Role Management
- Security Architecture
- UI/UX Design
- STRATO Hosting & Cronjobs
- MCP & Declarative Agents
- Article Authoring & Publishing

Die Erstellung dieser ADR stellt keine technische Implementierung, Live-Konfiguration, Veröffentlichung oder erfolgreiche Abnahme dar.

## Umsetzungsstand (Entwicklung, ungeprüft gegen echten Entra-Tenant)

Alle 12 Schritte sind in `src/Setup/Wizard.php` und `templates/setup.php` umgesetzt und durch PHPUnit (`tests/Unit/WizardTest.php`, `SetupTest.php`, `ValidatorsTest.php`, `SecurityCheckTest.php`) sowie einen HTTP-Durchlauf mit leerer Konfiguration geprüft. Die Entra-Anmeldung (Schritt 07) wurde nicht gegen einen echten Tenant getestet; dafür ist eine Freigabe nötig.

Abweichungen und Festlegungen gegenüber dem Vorschlag:

- **Rollen**: Maßgeblich ist die IAM-ADR (User, Author, Editor, Reviewer, Publisher, Admin, Auditor, Agent). Die in diesem ADR vorgeschlagenen Rollen Reader, AgentManager und MCPManager werden nicht angelegt. Die JSON-Vorlage in Schritt 04 erzeugt deterministische Rollen-IDs; „Agent“ ist eine reine Anwendungsrolle.
- **Schritte 09 und 10 (MCP, Agenten)**: Gespeichert werden nur Namen von Secrets der externen Laufzeit (STRATO-ADR), keine Schlüssel und keine Agentenanweisungen. Einträge sind deaktiviert; Agenten tragen `canPublish=false`. MCP-URLs müssen öffentlich, HTTPS und Port 443 sein (SSRF-Schutz).
- **Schritt 06**: Die Checkliste unterscheidet automatisch geprüfte und manuell bestätigte Punkte. Front-Channel-Logout wird nicht verwendet (CSP `frame-ancestors 'none'`).
- **Schritt 07**: Im Setup-Modus entsteht keine reguläre Sitzung. Nur die Bestätigung der Rolle `BlogSite.Admin` wird im Setup-Zustand gespeichert.
- **Abschluss (Schritt 12)**: Serverseitig geprüft: Schritte 02, 03, 04, 05, 07, 08, 11 erledigt, Administrator bestätigt, Sicherheitsprüfung ohne Fehler. Danach `config/installed.lock`, Token ungültig, Setup-Zustand gelöscht, `/setup` und `/auth` im Setup-Modus liefern 404.
- **Wiederaktivierung**: Nur offline: `config/installed.lock` per SFTP/CLI löschen und mit `tools/bootstrap-token.php` einen neuen Token erzeugen.
- **Sitzung im Setup**: 30 Minuten Inaktivität; Fortsetzung nur mit neuem Token. Offen bleibt die Freigabe der Fristen (siehe Hinweise zur Session-Revalidierung).
