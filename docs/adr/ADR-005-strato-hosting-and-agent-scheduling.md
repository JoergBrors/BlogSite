# ADR-005 – STRATO-Hosting, PHP/MariaDB und Agenten-Scheduling

- Status: Akzeptiert (Architekturentscheidung; Tarifabnahme ausstehend)
- Datum: 2026-12-17
- Geltungsbereich: BlogSite, öffentliche PWA, Redaktion, Agentenintegration und Betrieb

## Kontext

BlogSite wird auf STRATO-Webhosting betrieben. Rechercheagenten von OpenAI, Google und Azure AI Foundry sollen regelmäßig öffentliche Quellen auswerten und redaktionell prüfbare Ergebnisse liefern. Zusätzliche MCP-Server müssen integrierbar sein. Die Verfügbarkeit und Zuverlässigkeit nativer Cronjobs darf nicht vorausgesetzt werden.

## Entscheidung

Die folgenden Anforderungen sind verbindlich (MUSS), sofern nicht ausdrücklich als optional gekennzeichnet.

### Hosting und Laufzeit

- PHP 8.x in einer zum Deploymentzeitpunkt sicherheitsunterstützten und vom Tarif angebotenen Version; MariaDB in einer unterstützten Tarifversion; PDO mit vorbereiteten Anweisungen und InnoDB-Transaktionen.
- Kein Python, Node.js, Docker, Root-Zugriff, Datenbank-Adminrecht oder dauerhaft laufender Worker als Voraussetzung auf STRATO.
- Öffentliche PWA, REST-API und geschützter Redaktionsbereich werden logisch getrennt. HTTPS ist verpflichtend. Konfiguration, Secrets und nicht öffentliche Dateien liegen außerhalb des öffentlichen Webroots; keine Secrets im Git-Repository.
- Vor Deployment sind konkrete PHP- und MariaDB-Versionen, PDO-Treiber, cURL/TLS, ausgehende HTTPS-Verbindungen, Webroot, Speicher- und Laufzeitlimits, SSH/SFTP, Cron-Verfügbarkeit und Backup-/Restore-Verfahren zu dokumentieren.

### Scheduler und Agentenlaufzeit

- Scheduler und Agenten-Executor werden über austauschbare Schnittstellen entkoppelt. MariaDB verwaltet den dauerhaften Jobzustand.
- Externer Scheduler: GitHub Actions ist der bevorzugte MVP-Provider, vorbehaltlich der Prüfung seiner Laufzeit-, Kosten- und Scheduling-Grenzen. Zeitgesteuerte Ausführungen sind nicht als minutengenau garantiert anzusehen.
- STRATO-Cron ist optional und nur bei nachgewiesener Tarifunterstützung zulässig. Er darf kurze Aufgaben wie Statusabgleich, Job-Erzeugung oder Aufräumarbeiten übernehmen. Keine Abhängigkeit von nativen Cronjobs.
- Alternativen: Azure Functions Timer, Azure Logic Apps, Google Cloud Scheduler mit geeigneter Runtime. Manuelle Auslösung durch berechtigte Administratoren ist verpflichtend.
- Die eigentliche Agentenausführung erfolgt außerhalb des Webspaces über dokumentierte Provider-APIs bzw. geeignete externe Runner. Anbieter ohne geeignete programmatische Schnittstelle werden nicht automatisch eingeplant.
- Kein ungeschützter HTTP-Cron; externe Aufrufe erfolgen ausschließlich über authentifizierte HTTPS-APIs. Kein direkter externer MariaDB-Zugriff erforderlich.

### Ablauf

1. Scheduler erzeugt einen fälligen Auftrag mit eindeutiger Idempotenzkennung (Agent, Konfigurationsversion, geplantes UTC-Zeitfenster).
2. Externer Worker beansprucht den Auftrag atomar und erhält eine zeitlich begrenzte Lease.
3. Der Worker startet den versionierten deklarativen Agenten mit freigegebenen öffentlichen Quellen, erlaubten MCP-Servern und Kosten-/Zeitlimits.
4. Der Worker erfasst Provider-Run-ID und Status, verarbeitet Ergebnisse asynchron per Polling oder authentifiziertem Callback und validiert das Ergebnisformat.
5. Private Ergebnisentwürfe einschließlich Titel, Tags, Text, Quellen und ursprünglicher Dateinamen werden außerhalb von STRATO mit age für den öffentlichen Empfängerschlüssel verschlüsselt. Nur neutrale Kennungen, notwendige Betriebsmetadaten und Ciphertext gelangen auf STRATO.
6. Berechtigte Redakteure laden den Entwurf herunter, entschlüsseln und prüfen ihn mit einem separat bezogenen lokalen Autorenwerkzeug. Erst die ausdrücklich freigegebene öffentliche Fassung wird veröffentlicht. Eine frühere öffentliche Version bleibt wiederherstellbar.

### Agent Registry und Jobverwaltung

Vorgesehene Tabellen (Namen als Implementierungsvorschlag): agents, agent_versions, agent_schedules, agent_jobs, agent_runs, agent_results, mcp_servers, agent_mcp_servers, review_tasks und audit_events.

Agentendefinitionen sind deklarativ und versioniert; sie enthalten Provider, Modell bzw. Agent-ID, Instruktionen, Quellen-Allowlist, erlaubte MCP-Server und Werkzeuge, Zeitplan, Review-Regeln sowie Zeit- und Kostenbudgets. Keine Zugangsdaten in Definitionen. Nicht öffentliche Konfigurationsinhalte dürfen nicht im Klartext auf STRATO gespeichert werden.

Jobzustände: queued, leased, running, retry_wait, succeeded, failed, cancelled. Ein Erfolg bedeutet nur, dass das verschlüsselte Ergebnis sicher abgelegt wurde, nicht dass ein Artikel veröffentlicht wurde.

- Eindeutige Datenbank-Constraints, atomare Claims, Lease-Ablauf und Fencing-Token verhindern konkurrierende Zustandsänderungen. Veraltete Worker dürfen keine Ergebnisse überschreiben.
- At-least-once-Ausführung mit idempotenter Ergebnisspeicherung; keine Exactly-once-Garantie gegenüber fremden APIs. Bei unklarem Provider-Start zunächst Status abgleichen, bevor erneut gestartet wird.
- Begrenzte Wiederholungen mit exponentiellem Backoff und Jitter für vorübergehende Fehler; permanente Fehler und ausgeschöpfte Budgets führen zu einem sichtbaren Fehlerstatus. Rate Limits und Retry-After berücksichtigen.
- Konfigurierbare Parallelitätsgrenzen pro Agent und Provider, globale Budgets, Laufzeitlimits und Abbruchmöglichkeiten. Verpasste Zeitfenster werden nach einer dokumentierten Catch-up-Regel behandelt; keine unbegrenzte Nachholung.
- Zeitstempel in UTC, Anzeige und Zeitplaninterpretation in konfigurierter Zeitzone (Standard Europe/Berlin); Sommerzeitfälle explizit testen.

### Identität, Sicherheit und Datenschutz

- Microsoft Entra ID für menschliche Authentifizierung und serverseitige rollenbasierte Autorisierung gemäß Identity-ADR. Öffentliche Artikel bleiben anonym zugänglich.
- Externe Worker erhalten getrennte Maschinenidentitäten mit kurzlebigen, zielgruppengebundenen Tokens, vorzugsweise Entra Workload Identity Federation, sofern verfügbar. Tokenprüfung umfasst Signatur, Issuer, Audience, Ablauf und zulässige App-Rollen. Scheduler, Ergebnis-Upload und Publikation sind getrennte Berechtigungen.
- Agenten besitzen niemals Publikationsrechte oder private age-Schlüssel. Private Entwürfe werden nicht an Modellanbieter übermittelt. Provider- und MCP-Zugangsdaten verbleiben in der externen Runtime, soweit für STRATO nicht zwingend erforderlich.
- MCP-Server und Werkzeuge werden ausdrücklich freigegeben; minimale Berechtigungen, keine unkontrollierte Tool-Ausführung, keine Vertrauensannahme für Quelltexte oder Tool-Ausgaben. Prompt-Injection, SSRF und unzulässige Datenweitergabe sind zu berücksichtigen.
- Keine privaten Klartexte in Datenbank, Webspace, Logs, Telemetrie, Suchindex, PWA-Cache oder Backups. Keine Entschlüsselung durch PHP oder vom Webspace ausgeliefertes JavaScript. Offline-Schlüsselkopie und getesteter Wiederherstellungsprozess sind verpflichtend.
- Ein kompromittierter Host kann öffentliche Inhalte manipulieren, Ciphertext löschen und Betriebsmetadaten einsehen; ein kompromittierter Autorenrechner kann Klartext preisgeben. Verschlüsselung ersetzt keine Zugriffskontrolle oder Backups.

### Betrieb und Monitoring

Das Admin-Dashboard zeigt letzte und nächste geplante Ausführung, Jobzustand, Laufzeit, Retry-Anzahl, Provider, neutrale Fehlercodes, Kosten soweit verfügbar und veraltete oder festhängende Jobs. Fehlende Kostendaten dürfen nicht als null Kosten interpretiert werden. Logs enthalten keine Prompts, Antworten, privaten Dateinamen oder Tokens. Warnungen bei wiederholten Fehlern, überfälligen Jobs und Budgetüberschreitungen. Backup und Restore umfassen Jobzustände, öffentliche Versionen und verschlüsselte Entwürfe; nach Restore werden externe Runs abgeglichen, bevor Aufträge erneut gestartet werden.

## Alternativen

- Nur STRATO-Cron: verworfen wegen Tarifabhängigkeit und begrenzter Ausführungsumgebung.
- Permanenter Worker oder eigener VPS: für den MVP verworfen wegen zusätzlicher Betriebs- und Sicherheitslast; spätere Migration möglich.
- Vollständig providergebundene Planung: verworfen als alleinige Lösung wegen Lock-in und uneinheitlicher Statusverwaltung.
- Synchrone Agentenausführung in PHP-Webrequests: verworfen wegen Timeouts, Ressourcenbindung und fehlender Wiederanlaufbarkeit.

## Konsequenzen

STRATO bleibt schlank; externe Agentenlaufzeiten verursachen zusätzliche Kosten und Integrationsaufwand. Es gibt keine Garantie für minutengenaue Ausführung. Die Provider-Adapter müssen getrennt getestet werden. Der MVP benötigt zunächst einen externen Runner, eine authentifizierte Job-API, einen Agentenadapter und den lokalen age-Redaktionsworkflow.

## Abnahmekriterien

- Lokaler MVP mit PHP/MariaDB und synthetischen Daten; Migrationen, .env.example ohne Zugangsdaten sowie STRATO- und Backup-/Restore-Anleitung vorhanden.
- Ein geplanter sowie ein manuell ausgelöster Auftrag funktionieren ohne STRATO-Cron. Ein optionaler nativer Cron wird erst nach Tarifprüfung aktiviert.
- Doppelte Trigger, konkurrierende Claims, Lease-Ablauf, Worker-Absturz, Provider-Timeout, Rate Limit, Budgetgrenze und Sommerzeit werden getestet.
- Unberechtigte Job-Aufrufe, Ergebnis-Uploads und Publikationsversuche werden abgewiesen. Ein Agent kann nicht veröffentlichen.
- Private synthetische Titel, Texte, Tags und Anhänge sind in SQL-Dump, Webspace-Kopie und Logs nicht im Klartext auffindbar. Lokale Entschlüsselung gelingt mit richtigem Schlüssel und Offline-Kopie, scheitert mit falschem Schlüssel und manipuliertem Ciphertext.
- Öffentliche Suche, Review, explizite Publikation, Versionswiederherstellung und PWA-Cache-Trennung funktionieren.
- Kein Live-Deployment und keine Tests mit echten Zugangsdaten ohne ausdrückliche Freigabe.

## Offene Punkte und Referenzen

Konkreter STRATO-Tarif, native Cron-Unterstützung, exakte Runtime-Versionen, API-Verfügbarkeit der Agentenprovider, GitHub-Actions-Limits und endgültige Maschinenidentitätskonfiguration sind vor produktiver Nutzung zu prüfen. Die ADR setzt keine unbestätigten Tariflimits als Fakten voraus.

- STRATO Cron-Dokumentation: https://www.strato.de/faq/hosting/so-einfach-richten-sie-ihre-cron-jobs-ein/
- GitHub Actions Scheduling: https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows#schedule
- age: https://age-encryption.org/
- Ergänzende Design-, Identity-, Security- und MCP/Agenten-ADRs gelten weiterhin; ihre konkreten Dateinamen sind beim Zusammenführen des ADR-Verzeichnisses abzugleichen.
