# ADR-SEC-001 – Security Architecture & Data Protection

- Datum: 2026-12-17
- Status: Verbindliche Architekturvorgabe
- Geltungsbereich: Gesamtsystem BlogSite
- Abhängigkeiten: Identity-/Rollen-ADR, Design-ADRs, insbesondere ADR-016

## Kontext und Entscheidung

BlogSite läuft als PHP/MariaDB-Anwendung auf STRATO-Webhosting. Öffentliche Artikel sind anonym lesbar. Private redaktionelle Daten müssen auch bei Diebstahl eines SQL-Dumps, Webspace-Kopien oder Hosting-Backups vertraulich bleiben. Ein kompromittierter PHP-Prozess darf keinen privaten Entschlüsselungsschlüssel vorfinden.

Security by Design, Privacy by Design, Defense in Depth, Deny by Default und Least Privilege sind verpflichtend. MUSS bezeichnet eine abnahmekritische Anforderung; Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR.

## SEC-01 – Vertrauensgrenzen und Bedrohungsmodell

Zonen: öffentliches Frontend/PWA (nicht vertrauenswürdig), Entra ID (externer Identity Provider), Administration/PHP (autorisierte Verarbeitung, potenziell kompromittierbar), MariaDB/Dateien/Backups (potenziell kompromittierbar), lokaler Autoren-Workspace (besonders schützenswert).
Bedrohungen: Host- und Kontokompromittierung, Datenabfluss, Sessiondiebstahl, XSS, SQL-Injection, CSRF, SSRF, manipulierte Service Worker, Lieferkettenangriffe, Prompt Injection, versehentliche Veröffentlichung, Schlüsselverlust, kompromittierter Autorenrechner. Das Bedrohungsmodell MUSS bei wesentlichen Änderungen aktualisiert werden.

## SEC-02 – Datenklassifizierung

| Klasse | Inhalt | Schutz |
|---|---|---|
| PUBLIC | Freigegebene Artikel und Medien | Integrität, Verfügbarkeit |
| INTERNAL | Notwendige Betriebsmetadaten | Zugriffsschutz |
| CONFIDENTIAL | Unveröffentlichte Texte, Quellen, Titel, Tags, Anhänge | Lokale Verschlüsselung vor Upload |
| RESTRICTED | Schlüssel, Zugangsdaten, Tokens | Strikte Isolation |

Unveröffentlichte redaktionelle Inhalte sind standardmäßig CONFIDENTIAL. Veröffentlichung ist eine explizite Umklassifizierung der exakt freigegebenen Fassung.

## SEC-03 – Identity und Autorisierung

Microsoft Entra ID ist der Identity Provider für menschliche Benutzer; öffentliche Lesezugriffe bleiben anonym. OIDC Authorization Code Flow mit PKCE, State und Nonce MUSS verwendet werden. Signatur, Issuer, Audience, Gültigkeit und zugelassener Tenant sind zu prüfen. Etablierte Bibliotheken verwenden; keine eigene Passwortverwaltung für menschliche Benutzer. Privilegierte Benutzer benötigen MFA; Conditional Access entsprechend Lizenz und geprüfter Konfiguration. Ohne nachweisbaren MFA-Schutz keine privilegierte Produktionsfreigabe.

Die Identity-ADR bestimmt die tatsächlichen Rollennamen. Anmeldung allein gewährt keine redaktionellen Rechte. Autorisierung erfolgt serverseitig bei jeder geschützten Aktion einschließlich Objektzugriffen, nach Deny by Default. Administration, Redaktion, Review, Veröffentlichung und Audit sind funktional zu trennen. Adminrechte gewähren nicht automatisch Publikationsrechte oder Entschlüsselungsfähigkeit. Maschinenidentitäten sind separat und minimal berechtigt. Rollenänderungen und Widerruf müssen durch begrenzte Sitzungslaufzeiten und erneute Prüfung wirksam werden.

## SEC-04 – Private Daten und Schlüssel

- Private Inhalte MÜSSEN vor Upload lokal mit dem etablierten Werkzeug age und öffentlichem Empfängerschlüssel verschlüsselt werden. Keine eigene Kryptografie.
- Titel, Markdown, Tags, private Quellen, ursprüngliche Dateinamen, Anhänge und inhaltliche Metadaten werden gemeinsam verschlüsselt. Auf STRATO stehen ausschließlich neutrale IDs, notwendige Betriebsmetadaten und Ciphertext.
- Private age-Schlüssel dürfen niemals auf STRATO, in Git, CI, PHP, JavaScript, Datenbank oder Hosting-Backups gelangen. Separate geschützte Offline-Kopie ist verpflichtend.
- PHP darf Ciphertext speichern, übertragen oder löschen, niemals entschlüsseln. Entra-Anmeldung ersetzt keinen Schlüssel.
- Lokaler Autoren-Workflow muss separat aus vertrauenswürdiger Quelle bezogen und überprüft werden; kein vom Blogserver geliefertes Entschlüsselungs-JavaScript.
- Klartext darf nicht versehentlich in synchronisierten Ordnern, Logs, temporären Uploads oder öffentlichen Freigaben landen.
- Rotation: lokal entschlüsseln, für neuen Empfänger verschlüsseln, Wiederherstellung testen, erst danach alten Schlüssel außer Betrieb nehmen; historische Backups berücksichtigen.
- Beim Import lokal entschlüsselter Archive Pfadtraversal und unsichere Dateitypen verhindern. age allein authentifiziert nicht den Autor eines Objekts; Herkunft und Freigabe müssen separat geprüft werden.

## SEC-05 – Web Application Security

OWASP ASVS Level 2 ist Zielniveau; konkrete stabile Standardversion vor Implementierung dokumentieren. Keine Konformitätsbehauptung ohne Prüfung.

| Kontrolle | MUSS-Anforderung |
|---|---|
| Transport | HTTPS; HSTS nach Prüfung |
| SQL | PDO Prepared Statements, sichere dynamische Abfragen |
| XSS | Kontextgerechtes Escaping, Markdown-Sanitizing, kein ungeprüftes HTML |
| CSRF | Serverseitig validierte Tokens, keine zustandsändernden GETs |
| CSP | Restriktive Richtlinie, frame-ancestors |
| Header | nosniff, angemessene Referrer-Policy |
| Session | Secure, HttpOnly, SameSite passend zum OIDC-Flow, ID-Rotation nach Login, Idle-/Absolute-Timeout |
| Rate Limits | Login, Suche, Upload, API und weitere sensible Endpunkte |
| Upload | Größenlimits, neutrale Namen, keine Ausführung, private Dateien außerhalb Webroot |
| SSRF | Netzwerkziele einschränken, interne Adressen und unsichere Redirects blockieren |
| Fehler | Keine Stacktraces, Secrets oder privaten Inhalte im Frontend |

## SEC-06 – PWA und öffentliche Suche

Service Worker MUSS eine explizite Allowlist ausschließlich öffentlicher Ressourcen verwenden. Keine Adminseiten, Auth-Endpunkte, Profile, Tokens, private Entwürfe/Anhänge oder geschützte API-Antworten im Cache. Geschützte Antworten: Cache-Control: no-store; Service Worker muss diese Routen aktiv ausschließen. Keine privaten Inhalte oder Tokens in LocalStorage, SessionStorage oder IndexedDB. Alte Cache-Versionen bereinigen. Öffentliche Suche indexiert ausschließlich veröffentlichte Fassungen. Offline gespeicherte öffentliche Inhalte können nach Rücknahme bis zur nächsten Synchronisation verfügbar bleiben.

## SEC-07 – MariaDB und Secrets

Dedizierte minimale Datenbankrechte; soweit tariflich möglich getrennte Reader-, Writer-, Migration- und Backup-Identitäten. Keine unnötigen Adminrechte im Produktivbetrieb. Geheimnisse außerhalb Webroot und Git; .env.example ausschließlich Platzhalter. Client Secrets, Datenbankpasswörter, API- und Deployment-Zugangsdaten bei Kompromittierungsverdacht widerrufen/rotieren. Datenbank, Logs und Dateispeicher enthalten niemals private redaktionelle Klartexte.

## SEC-08 – KI-Agent

Agent läuft außerhalb STRATO, recherchiert ausschließlich freigegebene öffentliche Quellen, erstellt Entwürfe und dokumentiert Quellen/Änderungen. Upload privater Entwürfe ausschließlich nach lokaler Verschlüsselung. Keine privaten Daten an Modellanbieter, kein Zugriff auf private Schlüssel, keine Rollenvergabe, Konfigurationsänderung oder Veröffentlichung. Externe Quellen sind nicht vertrauenswürdige Eingaben; eingebettete Anweisungen dürfen keine Berechtigungen erweitern. Tool-, Datei- und Netzwerkzugriffe minimal begrenzen. Maschinelle Upload-Identität besitzt keine Publikationsrechte.

## SEC-09 – Redaktion und Veröffentlichung

Zustandsmodell DRAFT → IN_REVIEW → APPROVED → PUBLISHED → ARCHIVED. Private Inhalte werden lokal geprüft; der Host erhält erst beim ausdrücklichen Publikationsvorgang die freigegebene öffentliche Klartextfassung. Keine serverseitige Klartext-Staging-Ablage privater Entwürfe.

Freigabe an eindeutige Version und kryptografischen Hash eines deterministischen Manifests aus Text und Medien binden. Änderungen machen die Freigabe ungültig. Publikation und Statuswechsel atomar absichern. Vier-Augen-Prinzip ist Zielmodell; Ein-Personen-Ausnahme ausdrücklich genehmigen. KI-Unterstützung, Quellen, Prüfdatum und Freigabestatus kennzeichnen. Ältere öffentliche Versionen wiederherstellbar halten; Wiederveröffentlichung ebenfalls autorisieren. Ein kompromittierter Host kann öffentliche Inhalte dennoch manipulieren.

## SEC-10 – Lieferkette und Release Gates

Versionierte reproduzierbare Abhängigkeiten, Composer Lockfile, Dependency- und Secret-Scanning, statische Analyse, automatisierte Sicherheitstests, SBOM, geschützte produktive Branches soweit verfügbar. Keine ungeprüften externen JavaScript-CDNs oder produktiven Secrets in CI-Logs. Kritische Befunde blockieren die produktive Freigabe. Kein Live-Deployment ohne ausdrückliche Autorisierung.

## SEC-11 – Audit und Datenschutz

Anmeldung, Abmeldung, fehlgeschlagene Authentifizierung, Zugriffsverweigerung, Berechtigungsänderungen soweit verfügbar, Entwurfserstellung/-löschung, Review, Freigabe, Publikation, Restore und Adminänderungen protokollieren. Keine privaten Inhalte, Titel, Schlüssel, Tokens, Passwörter oder unbereinigten Request-Bodies. Neutrale IDs verwenden. Externe geschützte Audit-Sicherung als Ziel; Aufbewahrung und Zugriff datenschutzgerecht festlegen.

## SEC-12 – Backup, Restore und Incident Response

Backups umfassen öffentliche Artikel/Medien, verschlüsselte Objekte, Schema, notwendige Konfiguration, Auditdaten und Versionshistorie. Private Schlüssel separat offline sichern. Restore außerhalb des ursprünglichen Hosts testen. RPO/RTO vor Produktivfreigabe verbindlich festlegen.

Vorfallablauf dokumentieren: erkennen, klassifizieren, isolieren, Zugänge sperren, Sessions/Tokens widerrufen, Beweise sichern, Secrets rotieren, aus vertrauenswürdigen Quellen wiederherstellen, öffentliche Inhalte prüfen, Meldepflichten bewerten und Maßnahmen dokumentieren.

## SEC-13 – STRATO-Grenzen

Keine Annahme von Root, Docker, Node.js, Python, permanenten Prozessen, frei konfigurierbaren Firewalls oder umfassenden Datenbank-Adminrechten auf dem Produktivserver. Tarifprüfung: unterstützte PHP-Version, PDO, MariaDB, HTTPS, Webroot, Dateirechte, HTTP-Header, Limits, ausgehende Netzwerkzugriffe, SSH/SFTP, Cron. Ohne geeigneten Cron läuft der Agent extern; kein ungeschützter HTTP-Cron. Nichterfüllte MUSS-Kontrollen blockieren die Freigabe.

## SEC-14 – Sicherheitsabnahme

Alle Tests mit synthetischen Daten, dokumentierten Ergebnissen und reproduzierbaren Schritten.

| ID | Abnahmekriterium |
|---|---|
| SEC-T01 | Öffentliche Artikel und Suche anonym nutzbar |
| SEC-T02 | Geschützte Endpunkte verweigern anonymen Zugriff |
| SEC-T03 | Fehlende/falsche Rolle und fremde Objekt-ID werden abgelehnt |
| SEC-T04 | SQL-Dump enthält keine privaten Klartext-Testmarker |
| SEC-T05 | Webspace-Kopie enthält keine privaten Anhänge im Klartext |
| SEC-T06 | Kein privater Entschlüsselungsschlüssel auf STRATO |
| SEC-T07 | Falscher age-Schlüssel kann nicht entschlüsseln |
| SEC-T08 | Manipulierter Ciphertext wird abgelehnt |
| SEC-T09 | Restore mit Offline-Schlüsselkopie erfolgreich |
| SEC-T10 | PWA-/Browser-Speicher enthält keine privaten Daten/Tokens |
| SEC-T11 | SQL-Injection-, XSS-, CSRF- und Upload-Negativtests bestehen |
| SEC-T12 | KI-Agent kann nicht veröffentlichen |
| SEC-T13 | Inhalts-/Medienänderung invalidiert Freigabe |
| SEC-T14 | Logs und Backups enthalten keine privaten Klartextmarker oder Secrets |
| SEC-T15 | Ungültige OIDC-Tokens, falscher Tenant und Replay werden abgelehnt |
| SEC-T16 | Ältere öffentliche Version wiederherstellbar |
| SEC-T17 | Direkte API-Aufrufe umgehen keine Autorisierung |
| SEC-T18 | Abhängigkeiten und Secrets werden automatisch geprüft |
| SEC-T19 | Private Inhalte erscheinen nicht in öffentlicher Suche |
| SEC-T20 | Lokaler Autoren-Workflow unabhängig vom Webspace |
| SEC-T21 | Session-Rotation, Ablauf und Rollenwiderruf funktionieren |
| SEC-T22 | Backup-Restore außerhalb des ursprünglichen Hosts funktioniert |

## Alternativen und Konsequenzen

Serverseitige Verschlüsselung mit Schlüssel auf dem Host und vom Host ausgeliefertes Entschlüsselungs-JavaScript werden verworfen: beide gefährden das zentrale Schutzziel bei Host-Kompromittierung. Lokale age-Verschlüsselung reduziert serverseitige Funktionen und erfordert einen getrennten Autoren-Workflow sowie diszipliniertes Schlüsselmanagement.

Restrisiken: Host kann öffentliche Inhalte/Website manipulieren, Ciphertext löschen oder austauschen, technische Metadaten und serverseitige Zugangsdaten sehen sowie Verfügbarkeit beeinträchtigen. Ein kompromittierter Autorenrechner kann Klartext und Schlüssel offenlegen. Schlüsselverlust ohne Offline-Kopie kann Daten dauerhaft unlesbar machen. Keine Garantie absoluten Schutzes.

## Umsetzung und offene Punkte

STRATO-Tarif, Entra-Lizenz/MFA, konkrete ASVS-Version, RPO/RTO, Audit-Aufbewahrung, Maschinenidentität und Redaktionstrennung sind vor Produktion zu verifizieren bzw. festzulegen. Diese ADR ist eine Vorgabe, kein Nachweis implementierter oder getesteter Kontrollen. Sicherheitsanforderungen haben Vorrang vor Design, Komfort und Entwicklungsgeschwindigkeit. Alle Entwicklungsagenten müssen betroffene Kontrollen und Tests dokumentieren.

## Umsetzungsstand: Geheimnisse und Rotation

- Konzept, Inventar, Abläufe und Notfallverfahren: [docs/SECRET-ROTATION.md](../SECRET-ROTATION.md); Protokoll: [docs/ROTATION-LOG.md](../ROTATION-LOG.md).
- Umgesetzt: Zustandsprüfung ohne Werte (`tools/secret-check.php`, `/admin`), Vorbereitung neuer Zertifikate ohne Überschreiben (`tools/rotate-cert.php`), E-Mail-Benachrichtigung vor Ablauf (`tools/notify-tasks.php`).
- Nicht umgesetzt bzw. nicht geprüft: Rotation gegen einen echten Entra-Tenant, Rückfallübung (SETUP-010), Rotation auf STRATO. Die Fristen sind Vorschläge und noch nicht freigegeben.

## Ergänzung 2026-12-18: Datenbankrechte – genehmigte Ausnahme `DB_ADMIN_EXCEPTION`
Auf Shared Hosting (STRATO) ist oft nur ein Datenbankbenutzer mit weitreichenden Rechten verfügbar. Auf ausdrückliche Anweisung des Betreibers darf der Setup-Prüfpunkt „Datenbankbenutzer ohne Admin-Rechte“ mit `DB_ADMIN_EXCEPTION=1` von **Fehler auf Warnung** herabgestuft werden. Das ersetzt **keine** Rechtetrennung auf Datenbankebene; sie bleibt Zielzustand, sobald der Tarif sie erlaubt. Verbindlich kompensierend gilt (automatisiert geprüft in `tests/Unit/DbPolicyTest.php`, Secret-/Rollen-/Audit-Tests):
- ausschließlich parametrisierte PDO-Abfragen (`ATTR_EMULATE_PREPARES=false`); dynamisches SQL nur als im Code gebautes Fragment mit Platzhaltern oder `(int)`-Cast; Test schlägt bei Verkettung/Interpolation von Variablen fehl;
- zentrale Zugriffsschicht `Db` (einzige Verbindung der Anwendung; `Wizard` nur für den Verbindungstest im Setup);
- keine dynamische SQL-Ausführung aus Eingaben (`Migrator`/`migrate.php` führen nur geprüfte Dateien aus);
- strikte Trennung von Installations- (`src/Setup`, `/setup`, nach Abschluss gesperrt) und Anwendungscode;
- rollenbasierte Zugriffskontrolle über Entra-ID-App-Rollen (Deny by Default);
- vertrauliche Inhalte nur als age-Chiffrat bzw. ConfigVault-Chiffrat;
- externe, versionierte Sicherungen (`tools/backup.php`, Restore-Test);
- Audit sicherheitsrelevanter Aktionen.

## Fortschreibung (autonome Agenten, Dezember 2026)

Neu: Push-Schnittstelle ohne globale Maschinenrechte; Ausführungsfreigabe (Grant, 72 h) begrenzt kostenpflichtige Läufe nach Offline-Zeit; Ergebnisse nur als age-Chiffrat, Konflikt (409) bei abweichendem Inhalt derselben Lauf-Identität; Befehle laufen nach 24 h ab und werden genau einmal ausgeführt. Die Maschinenidentität über Entra entfällt (weniger Angriffsfläche). Siehe [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md).

**Fortschreibung (Control Plane):** Lokale Vertrauensrichtlinie gegen kompromittierte Control Plane, keine Secrets/Schlüssel auf STRATO (ADR-PLATFORM-008/-009). Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).

## Fortschreibung (2026-12-20)
Neue Connect-Funktion für die Anmeldung von Agent-Benutzern (`agent.auth`, Einlösen eines einmaligen, runtime-gebundenen Codes) und Metriken im Sync (ADR-IAM-013, ADR-UX-003, ADR-SEC-002).
