<?php
// Erzeugt von tools/build-support.php – nicht von Hand ändern.
return array (
  0 => 
  array (
    'slug' => 'erste-schritte',
    'group' => 'guides',
    'title' => 'Erste Schritte',
    'text' => 'BlogSite besteht aus der Website (PHP/MariaDB), optionalen Agenten (Docker) und der lokalen Author App. Website einrichten (Setup-Assistent) und im Admin anmelden. Optional: einen Agenten verbinden → Connect. Artikel schreiben in der Author App; private Inhalte werden lokal mit age verschlüsselt. Veröffentlichen nur nach menschlicher Freigabe. Agenten und Apps können einreichen, nie veröffentlichen.',
  ),
  1 => 
  array (
    'slug' => 'connect',
    'group' => 'guides',
    'title' => 'Mit BlogSite verbinden (Connect)',
    'text' => 'Eine Verbindung koppelt einen Agenten oder eine App mit deiner BlogSite. Die Anmeldung erfolgt über ein Zertifikat, das auf dem Gerät entsteht; der private Schlüssel verlässt es nie. Im Admin unter Verbindungen einen Kopplungscode erzeugen (gültig 15 Minuten, einmal verwendbar). Im Agenten (lokale Oberfläche) oder in der App Adresse, Namen und Code eingeben und koppeln. Die neue Verbindung im Admin prüfen (Fingerabdruck vergleichen) und bestätigen. Bis dahin ist sie „wartend“ und ohne Rechte. Zertifikate laufen spätestens nach 400 Tagen ab und lassen sich vor Ablauf erneuern. Widerruf wirkt sofort.',
  ),
  2 => 
  array (
    'slug' => 'docker-desktop',
    'group' => 'guides',
    'title' => 'Agent mit Docker Desktop betreiben',
    'text' => 'Docker Desktop installieren und starten. Die Compose-Datei aus den Downloads verwenden und docker compose up -d ausführen. Den Link mit Zugriffstoken aus docker logs öffnen (lokale Oberfläche, nur auf diesem Rechner erreichbar, Port 8787). Koppeln wie unter Connect beschrieben. Der Container läuft als normaler Benutzer, mit schreibgeschütztem Dateisystem und ohne zusätzliche Rechte. Provider-Schlüssel (z. B. ANTHROPIC_API_KEY) werden nur als Umgebungsvariablen übergeben und nie gespeichert oder angezeigt. Das Datenvolumen enthält den Verbindungsschlüssel und die Agentendatenbank (agent.db mit Definitionen, Zeitplänen, Läufen und wartenden Übertragungen) – sichere es wie ein Passwort und sichere es mit dem Container angehalten (siehe Backup und Restore). Der Container meldet seinen Zustand über /healthz.',
  ),
  3 => 
  array (
    'slug' => 'agenten',
    'group' => 'guides',
    'title' => 'Agenten',
    'text' => 'Ein Agent ist ein Programm auf deinem Rechner (Docker-Container), das nach eigenem Zeitplan arbeitet und seine Ergebnisse an BlogSite sendet. BlogSite startet nichts, ruft nichts ab und braucht dafür weder Cron noch GitHub-Runner. Ergebnisse kommen als verschlüsselte Entwürfe zur menschlichen Prüfung; Agenten veröffentlichen nie. Wer führt was? Der Agent führt Definitionen, Zeitpläne, Läufe, Wiederholungen und Limits. Alles liegt in einer lokalen Datenbank im Datenvolumen (agent.db). BlogSite führt Verbindung, Zertifikat, Berechtigungen, Überwachung, Ergebnisempfang, Prüfung und Veröffentlichung. Im Admin unter „Zeitpläne und Jobs“ siehst du nur, was der Agent gemeldet hat: Zustand, letzter Kontakt, letzter Lauf und – nur bei laufendem Scheduler – der nächste Lauf. Agent anlegen Lokale Oberfläche, Bereich Agenten: Name, Aufgabe, Anweisungen, Anbieter (OpenAI, Anthropic, Google, Azure AI Foundry), Quellen, freigegebene MCP-Tools, Empfängerschlüssel (age) und Limits. Bereich Zeitpläne: Intervall (5–1440 Minuten), täglich, wöchentlich, Cron (fünf Felder, höchstens alle 5 Minuten) oder nur manuell, mit Zeitzone. Sommerzeit wird beachtet: Eine ausgefallene Ortszeit läuft zum ersten gültigen Zeitpunkt, eine doppelte nur einmal. Die lokale Oberfläche hat zwölf Bereiche: Übersicht, Verbindungen, Agenten, Zeitpläne, Laufende Jobs, Laufhistorie, Provider, MCP-Server, MCP-Tools, Ausstehende Übertragungen, Zertifikate und Diagnose. Zugangsdaten werden nie angezeigt. Steuerbefehle aus BlogSite Im Admin kannst du je Agent Jetzt ausführen, Pausieren, Fortsetzen, Lauf abbrechen, Status aktualisieren und Diagnose anfordern auslösen. Der Agent holt Befehle bei seiner nächsten Synchronisation (etwa alle 20 Sekunden) ab, führt jeden genau einmal aus und bestätigt ihn. Ein Befehl gilt 24 Stunden. Wenn etwas ausfällt Server nicht erreichbar: Der Agent arbeitet weiter. Ergebnisse liegen in der Warteschlange „Ausstehende Übertragungen“ und werden mit Wiederholung nachgesendet; nichts geht verloren und nichts wird doppelt angelegt (jeder Lauf hat eine feste Kennung). Agent war aus: Beim Start holt er höchstens einen verpassten Lauf nach, und nur innerhalb des eingestellten Nachholfensters. Ausführungsfreigabe: BlogSite erteilt bei jeder erfolgreichen Synchronisation eine Freigabe für 72 Stunden. Läuft sie ab (lange offline, widerrufene Verbindung), starten keine neuen kostenpflichtigen Läufe mehr. Lokale Testläufe mit dem Mock-Anbieter bleiben möglich. Verbindung widerrufen: Der Agent stoppt die Übertragung und zeigt es in der Oberfläche an. Profile connect (nur Verbindung), worker/research (Läufe ausführen), mcp (MCP-Gateway), crawler (prüft ausschließlich die im Agenten genannten https-Quellen, nur öffentliche Adressen), all-in-one. Ohne Docker, z. B. Azure Functions Ein Timer-Trigger in Azure kann den Agenten ebenfalls betreiben, solange er dieselbe Schnittstelle nutzt: koppeln, regelmäßig synchronisieren und Ergebnisse signiert senden (siehe Connect-API). Der Zeitplan liegt dann im Timer der Funktion; BlogSite zeigt gemeldete Daten wie bei jedem anderen Agenten. Eine Agentendefinition ist reine Konfiguration. Private Inhalte werden nicht an KI-Anbieter gesendet.',
  ),
  4 => 
  array (
    'slug' => 'mcp',
    'group' => 'guides',
    'title' => 'MCP-Tools freigeben',
    'text' => 'Der Agent kann lokale MCP-Server nutzen (stdio oder Streamable HTTP). Die Server stehen in der Datei mcp.json im Datenvolumen. Erkannte Tools sind zunächst gesperrt. In der lokalen Oberfläche gibst du jedes Tool einzeln mit Scope, Zeitlimit, Größenlimit und Aufrufbudget frei. Ändert sich Beschreibung oder Schema eines freigegebenen Tools, wird es automatisch wieder gesperrt. Ergebnisse gelten als nicht vertrauenswürdige Daten, nie als Anweisung. Zugriffe auf private oder lokale Netzadressen werden blockiert. Jeder Aufruf wird ohne Inhalte protokolliert (Tool, Hash der Argumente, Dauer, Größe).',
  ),
  5 => 
  array (
    'slug' => 'author-app',
    'group' => 'guides',
    'title' => 'Author App',
    'text' => 'Die Author App läuft lokal im Browser und verschlüsselt private Entwürfe mit age, bevor sie den Rechner verlassen. Sie lädt keinen Code vom BlogSite-Webspace. Installation: ZIP aus den Downloads, Prüfsumme prüfen, entpacken und node serve.mjs starten. Es gibt zwei getrennte Schlüssel: den age-Schlüssel (Inhalte) und den Verbindungsschlüssel (Anmeldung bei BlogSite). Siehe Zertifikate und Schlüssel. Eine gehostete Variante ist nicht gleichwertig mit einer lokalen, geprüften Installation: Wer die Auslieferung kontrolliert, kann dem Browser anderen Code liefern. Für vertrauliche Inhalte die lokale Variante nutzen.',
  ),
  6 => 
  array (
    'slug' => 'zertifikate-und-schluessel',
    'group' => 'guides',
    'title' => 'Zertifikate und Schlüssel',
    'text' => 'Schlüssel Zweck Wo er liegt Sicherung age-Schlüssel Inhalte ver-/entschlüsseln nur lokal, nie auf dem Server verschlüsselt und offline sichern; Verlust = private Entwürfe unlesbar Verbindungsschlüssel Anmeldung bei BlogSite Gerät des Agenten/der App nicht kopieren, bei Rechnerwechsel neu koppeln Verbindungszertifikate sind höchstens 400 Tage gültig. Eine Erneuerung erzeugt ein neues Schlüsselpaar; der alte Schlüssel bleibt bis zur ersten erfolgreichen Anfrage mit dem neuen erhalten. Bei Verdacht auf Diebstahl: Verbindung im Admin widerrufen und neu koppeln.',
  ),
  7 => 
  array (
    'slug' => 'azure-static-web-app',
    'group' => 'guides',
    'title' => 'Author App als Static Web App',
    'text' => 'Optional kann die Author App als statische Seite bei Azure Static Web Apps betrieben werden – getrennt vom BlogSite-Webspace. Das Repository enthält dafür eine Bicep-Vorlage (infra/author-app-static) und einen manuell auszulösenden Workflow. Es wird nichts automatisch bereitgestellt. Die Seite wird mit strenger Content-Security-Policy und Subresource Integrity ausgeliefert; Verbindungen sind nur zu ausdrücklich konfigurierten BlogSite-Adressen erlaubt. Beachte die Einschränkung zur gehosteten Variante unter Author App.',
  ),
  8 => 
  array (
    'slug' => 'updates',
    'group' => 'guides',
    'title' => 'Updates',
    'text' => 'Release-Notes und Kompatibilität unter Downloads lesen. Datenbank sichern (Backup und Restore). Neue Version hochladen. Fehlende Datenbankmigrationen werden beim ersten Aufruf automatisch eingespielt. Agenten-Image aktualisieren: neue Version (mit Digest) in der Compose-Datei eintragen, docker compose pull && docker compose up -d. Das Datenvolumen und die Verbindung bleiben erhalten. Releases haben Prüfsummen (SHA256SUMS) und ein Manifest; prüfe sie vor der Installation.',
  ),
  9 => 
  array (
    'slug' => 'backup-und-restore',
    'group' => 'guides',
    'title' => 'Backup und Restore',
    'text' => 'Sichere regelmäßig: die Datenbank (Dump), config/.env und config/certs/ (Zugangsdaten, Zertifikate – geschützt aufbewahren), den age-Schlüssel (verschlüsselt, offline, getrennt vom Rechner). Nicht kopieren: Verbindungsschlüssel von Agenten und Apps. Nach einer Wiederherstellung auf einem anderen Rechner koppelst du neu. Teste die Wiederherstellung mindestens einmal auf einem anderen System. Agent-Datenvolumen Das Datenvolumen des Agenten enthält agent.db (Definitionen, Zeitpläne, Läufe, wartende Übertragungen). Sichere es bei angehaltenem Container (docker compose stop) durch Kopieren des Volumens; der Agent legt vor jeder Datenbankmigration zusätzlich selbst eine Sicherung an. Nach einer Wiederherstellung startet der Agent mit den gesicherten Zeitplänen; verpasste Läufe holt er nur im Rahmen des Nachholfensters nach, wartende Übertragungen sendet er nach. Der Verbindungsschlüssel im Volumen sollte nicht auf andere Rechner kopiert werden.',
  ),
  10 => 
  array (
    'slug' => 'fehlerbehebung',
    'group' => 'guides',
    'title' => 'Fehlerbehebung',
    'text' => 'Kopplung abgelehnt: Code abgelaufen (15 Minuten), schon verwendet oder falsch getippt – neuen Code erzeugen. „Abgelehnt (widerrufen, deaktiviert, abgelaufen oder Uhrzeit abweichend)“: Status der Verbindung im Admin prüfen; die Uhr des Geräts muss auf ±2 Minuten stimmen. Status bleibt „wartend“: Die Verbindung muss im Admin bestätigt werden. Oberfläche des Agenten nicht erreichbar: Port 8787 belegt? Link mit Token aus docker logs verwenden; nur über 127.0.0.1/localhost erreichbar. Keine Verbindung hinter bestimmten Webhostern: Manche Hoster entfernen unbekannte Header wie Signature. Das ist für STRATO noch nicht abschließend geprüft; bei Verdacht den Support des Hosters fragen.',
  ),
  11 => 
  array (
    'slug' => 'sicherheit',
    'group' => 'guides',
    'title' => 'Sicherheit',
    'text' => 'Private Inhalte liegen nur als age-Chiffrat auf dem Server; der Server entschlüsselt nie. Agenten und Apps können nie veröffentlichen; Veröffentlichung braucht menschliche Freigabe, gebunden an Version und Prüfsumme. Anfragen von Agenten sind signiert (Zertifikat, Zeitfenster, Einmal-Kennung gegen Wiederholung). Widerruf wirkt sofort. Geheimnisse (Provider-Schlüssel, private Schlüssel) stehen nie in Images, Repository oder Logs. Sicherheitslücken melde bitte vertraulich an die im Impressum genannte Adresse, nicht öffentlich.',
  ),
  12 => 
  array (
    'slug' => 'faq',
    'group' => 'guides',
    'title' => 'Häufige Fragen',
    'text' => 'Kann ein Agent Artikel veröffentlichen? Nein. Was passiert, wenn ich den age-Schlüssel verliere? Private Entwürfe bleiben unlesbar; es gibt bewusst keinen Zweitschlüssel. Muss der Agent öffentlich erreichbar sein? Nein. Er ruft BlogSite ab; BlogSite verbindet sich nie direkt mit ihm. Werden meine privaten Inhalte an KI-Anbieter gesendet? Nein.',
  ),
  13 => 
  array (
    'slug' => 'provider-zugangsdaten',
    'group' => 'guides',
    'title' => 'Provider-Zugangsdaten',
    'text' => 'Agenten rufen KI-Anbieter mit eigenen Zugangsdaten auf. Diese gehören nur in die Umgebung des Containers oder Runners, nie in BlogSite, nie in Git, nie in ein Image und nie in eine Agentendefinition. Anbieter Variable Weitere Angaben OpenAI OPENAI_API_KEY Modellname in der Agentendefinition Anthropic ANTHROPIC_API_KEY Modellname in der Agentendefinition Google (Gemini) GOOGLE_API_KEY Modellname in der Agentendefinition Azure AI Foundry AZURE_AI_API_KEY, AZURE_AI_ENDPOINT Bereitstellungsname als Modell; der Endpunkt muss https://<name>.openai.azure.com (oder services.ai.azure.com) sein So setzt du sie Docker Desktop: in der Compose-Datei unter environment den Namen der Variable eintragen und den Wert aus einer lokalen .env-Datei (nicht im Repository) oder einem Docker-Secret lesen. Starte den Agent neu. Die lokale Oberfläche zeigt je Variable nur „gesetzt“ oder „nicht gesetzt“, nie den Wert. Lege den Agenten unter „Agenten“ an und wähle den Anbieter. Wichtig Private Entwürfe und Inhalte gehen nie an Anbieter; Agenten erhalten nur ihre Anweisungen und öffentliche Quellen. Setze Ausgabenlimits beim Anbieter und im Agenten (Kostenlimit je Lauf). Bei Verdacht auf Offenlegung: Schlüssel beim Anbieter sofort widerrufen und neu setzen. Die Agent-Verbindung zu BlogSite braucht diese Schlüssel nicht; sie nutzt ein eigenes Zertifikat.',
  ),
  14 => 
  array (
    'slug' => 'zentrale-verwaltung',
    'group' => 'guides',
    'title' => 'Zentrale Verwaltung und mehrere Komponenten',
    'text' => 'BlogSite verwaltet Agenten zentral (gewünschter Zustand), die Ausführung bleibt dezentral auf deinem Rechner (gemeldeter Zustand). BlogSite startet nie selbst etwas. Runtime und Komponente Runtime: das gekoppelte Programm (z. B. Docker-Container) mit eigenem Zertifikat. Eine Runtime führt mehrere Komponenten aus. Komponente (Workload): eine Aufgabe, z. B. OpenAI-, Anthropic-, Google-, Foundry-, Recherche-, Crawler-, MCP- oder Quellen-Beobachter. Sie hat kein eigenes Zertifikat, sondern wird einer Runtime zugewiesen. Du koppelst eine Runtime einmal (Admin → Verbindungen) und legst weitere Komponenten unter Komponenten an. Sie erscheinen nach der nächsten Synchronisation (etwa 20 Sekunden) automatisch; die Runtime bestätigt die angewendete Version. Zuweisung und Wechsel Eine Komponente läuft immer auf genau einer Runtime. Beim Wechsel gibt die alte Runtime sie nach dem laufenden Job frei und meldet das; erst dann wird sie auf der neuen aktiv. So läuft nichts doppelt. „Erzwingen“ ist nur mit Bestätigung möglich, falls die alte Runtime nicht erreichbar ist. Provider und Zugangsdaten Provider-Profile enthalten Anbieter, Modell, erlaubte Endpunkte, Kostenlimit und nur den Namen eines Geheimnisses (Referenz). Den Wert hinterlegst du lokal: Umgebungsvariable BLOGSITE_SECRET_<NAME> oder Datei /run/secrets/<name>. BlogSite erfährt nur, ob das Geheimnis vorhanden ist. Fehlt es, endet der Lauf kontrolliert mit „secret_missing“. Lokale Freigabe kritischer Werte Neue Provider-Endpunkte, Quellen-Hosts und Tools wendet die Runtime erst nach lokaler Freigabe an („Zentrale Konfiguration“ in der lokalen Oberfläche). Bis dahin gilt die letzte gültige Version. Zentrale Konfiguration kann lokale Grenzen nicht erweitern. Agent-Benutzer und lokale Anmeldung Die Anmeldung an der lokalen Agent-Oberfläche funktioniert ohne Microsoft Entra ID. Eine Entra-App-Registrierung ist nicht nötig. Einladen (Administration → Sicherheit → Agent-Benutzer): Name, E-Mail-Adresse, Sprache sowie Runtime und Rolle angeben. Die eingeladene Person erhält eine E-Mail von brors.net und vergibt ihr Passwort selbst (mindestens 12 Zeichen, Passwortmanager erlaubt). Es wird nie ein Passwort erzeugt oder verschickt. Anmelden: In der lokalen Oberfläche „Mit BlogSite-Konto anmelden“ wählen. Auf der BlogSite-Seite E-Mail-Adresse und Passwort eingeben; danach kommt ein 6-stelliger Sicherheitscode per E-Mail (5 Minuten gültig, einmalig, höchstens 5 Versuche, neuer Code jederzeit ohne Wartezeit). Anschließend kehrt der Browser zur lokalen Oberfläche zurück. Der Agent löst die Anmeldung über seinen zertifikatsgebundenen Kanal ein; sie gilt nur für genau diese Runtime. Rollen je Runtime: Runtime Administrator, Workload Administrator, Operator, Provider Administrator, MCP Administrator, Security Administrator, Auditor, Viewer. Was nicht erlaubt ist, ist verboten (deny by default). Sperren, Entzug, Sitzungen: Rollenentzug, Sperre und „Sitzungen beenden“ wirken mit der nächsten Synchronisation (etwa 20 Sekunden). Sitzungen enden nach 30 Minuten Leerlauf oder 8 Stunden. Ist die Runtime länger als 30 Minuten ohne Synchronisation, enden Sitzungen; eine Neuanmeldung ist offline nicht möglich. Passwort vergessen: Auf der Anmeldeseite „Passwort vergessen?“ wählen. Nach einer Passwortänderung enden alle Sitzungen. Notfallzugang (Recovery): Eine Recovery-Passphrase wird einmal angezeigt und lokal nur als Hash gespeichert. Sie ist der einzige Zugang ohne Verbindung zu BlogSite; nach 5 Fehlversuchen ist sie 10 Minuten gesperrt. Das Start-Token gilt nur für die Ersteinrichtung. Hinweis: Passwort und E-Mail-Code sind kein phishing-resistentes Verfahren. Prüfe immer, dass du dich auf deiner BlogSite-Adresse anmeldest. MCP-Wünsche Zentral hinterlegte MCP-Server und Tools sind Wünsche: Die Runtime zeigt sie an, erlaubt sie aber nur, wenn lokal freigegeben. MCP-Ergebnisse gelten als nicht vertrauenswürdig. Bestehende Verbindungen umwandeln Alte Verbindungen der Typen OpenAI, Google usw. bleiben gültig. Mit dem Assistenten „In Komponente umwandeln“ wird daraus nach ausdrücklicher Bestätigung eine Komponente auf einer vorhandenen Runtime; die alte Verbindung wird widerrufen. Lokal angelegte Agenten kannst du der Zentrale vorschlagen (nie Geheimnisse oder Ergebnisse). Diagnose Im Admin siehst du je Runtime gewünschte und angewendete Version, Konfigurationsstatus („synchronisiert“, „wartet auf Freigabe“, Fehler), Fähigkeiten, Jobs und Übertragungen. Lokal: Bereich Diagnose. Updates, Backup und Restore: siehe die jeweiligen Anleitungen; das Datenvolumen enthält Konfiguration, Verlauf und Zertifikat.',
  ),
  15 => 
  array (
    'slug' => 'management-center',
    'group' => 'guides',
    'title' => 'Management Center, Cockpit und Monitoring',
    'text' => 'Das Management Center ist die Administration von BlogSite. Links die Navigation (Betrieb, Agentenplattform, Redaktion, Sicherheit, System), unten Design (Hell, Dunkel, System) und Einklappen. Auf dem Handy öffnet das Menü über die Schaltfläche oben. Du siehst nur Bereiche, für die deine Rolle reicht. Cockpit Das Cockpit unter Betrieb → Cockpit zeigt auf einen Blick: Runtimes online, Komponenten (aktiv, pausiert, Einrichtung erforderlich), Jobs, Fehler, offene Prüfaufgaben, Übertragungen, Konfigurationsabweichungen, Zertifikate und KI-Kosten. „Aufmerksamkeit erforderlich“ listet nur, was du tun musst, mit Link. Was nicht gemeldet wurde, steht als „nicht verfügbar“ da und wird nie als 0 angezeigt. Der frühere Systemzustand liegt unter System → Systemzustand. Monitoring und Monitormodus Betrieb → Monitoring zeigt CPU, Arbeitsspeicher und Speicher je Runtime als Verlauf (Stunde, 24 Stunden, Woche, Monat) und zu jedem Diagramm eine Tabelle. Gemessen werden nur technische Zahlen; Inhalte, Prompts und Quellen werden nie übertragen. Rohwerte bleiben 7 Tage, Stundenwerte 90 Tage. Filter gibt es nach Runtime, Komponente und Provider. Die Runtime-Detailseite hat Reiter (Übersicht, Komponenten, Benutzer, Konfiguration, Monitoring, Diagnose, Zertifikate, Historie). Der Vollbild-Monitormodus (Schaltfläche „Vollbild-Monitormodus“) blendet die Navigation aus und eignet sich für einen zweiten Bildschirm. Er ist nur lesend, lädt alle 10, 30 oder 60 Sekunden nach und zeigt die Datenaktualität. Schlägt eine Aktualisierung fehl, steht dort „Daten sind nicht aktuell“. Läuft deine Sitzung ab, lädt die Seite neu und verlangt die Anmeldung. Optional wechselt „Ansicht wechseln“ alle 15 Sekunden reihum zwischen den Runtimes. „Monitormodus beenden“ führt zurück. Komponente anlegen (Assistent) Agentenplattform → Komponenten → Neue Komponente. Die Reiter führen durch Typ und Name, Aufgabe, Zeitplan, Quellen, MCP-Tools und Sicherheit. Danach weist du die Komponente einer Runtime zu. Fehlt etwas (zum Beispiel ein Empfängerschlüssel), zeigt die Komponente Einrichtung erforderlich: Sie startet keine Läufe und verursacht keine Kosten, bis du es behebst. Komponente im Detail Die Detailseite hat Reiter für Übersicht, Konfiguration, Zeitplan, Quellen, MCP-Tools, Sicherheit, Laufhistorie, Kosten und Versionen. Kosten unterscheidet gemessen (von der Runtime gemeldet), ohne Angabe und geschätzt. Die Schätzung ist nur der Durchschnitt der gemessenen Läufe mal Anzahl der Läufe ohne Angabe und nie Teil der gemessenen Summe. Duplizieren legt eine nicht zugewiesene Kopie an. Archivieren blendet die Komponente aus (die Runtime beendet sie nach dem laufenden Lauf, die Historie bleibt); unter „Archivierte anzeigen“ stellst du sie wieder her. Zeitplaneditor Du wählst: manuell, alle X Minuten (mindestens 5), täglich, an bestimmten Wochentagen oder Cron. Eine Zusammenfassung beschreibt den Plan in Worten. Mehrere Wochentage werden als Cron gespeichert (Sonntag = 0). Die Zeitzone gilt für die Runtime. Empfängerschlüssel Unter Agentenplattform → Empfängerschlüssel pflegst du öffentliche age-Schlüssel (age1…). Ergebnisse werden damit verschlüsselt, bevor sie BlogSite erreichen. Gib nie einen privaten Schlüssel ein (er wird abgewiesen). Beim Ersetzen erhalten alle betroffenen Komponenten eine neue Version. Lokale Freigabe: Neue oder geänderte Empfängerschlüssel wendet die Runtime erst an, nachdem du sie in der lokalen Oberfläche unter „Verbindungen → Zentrale Konfiguration“ freigegeben hast. Bis dahin läuft die letzte gültige Konfiguration weiter. Lokales Agent Cockpit Die Startseite der lokalen Agent-Oberfläche zeigt dieselben Statusfarben: Verbindung, Komponenten, laufende Jobs, Fehler der letzten 24 Stunden, Übertragungen, zentrale Konfiguration, Ressourcen und eine Komponentenliste. Sie lädt nichts aus dem Internet. Fehlerbehebung „Einrichtung erforderlich“: Empfängerschlüssel wählen oder lokal das Provider-Geheimnis hinterlegen. „Wartet auf Freigabe“: Lokale Oberfläche öffnen, Freigabe prüfen und bestätigen. Monitoring leer: Die Runtime muss eine aktuelle Agent-Version haben und synchronisieren; ältere Versionen melden keine Messwerte.',
  ),
  16 => 
  array (
    'slug' => 'mailversand',
    'group' => 'guides',
    'title' => 'E-Mail-Versand und Anmeldung der Agent-Benutzer',
    'text' => 'Einladungen, Passwort-Zurücksetzen und der 6-stellige Sicherheitscode werden per E-Mail von einer Adresse unter brors.net verschickt. Konfiguration Absender: Umgebungsvariable SECURITY_MAIL_FROM (Standard security@brors.net). Zulässig sind nur Adressen der Domains aus SECURITY_MAIL_DOMAINS (Standard brors.net). Der Versand läuft über den in der Administration unter System → Einstellungen eingerichteten Maildienst. Für zuverlässige Zustellung müssen für brors.net SPF, DKIM und DMARC beim Maildienst eingerichtet sein. Das lässt sich in BlogSite nicht prüfen; bitte beim Anbieter kontrollieren, bevor du Personen einlädst. Ablauf Einladung unter Sicherheit → Agent-Benutzer. Der Link gilt 72 Stunden und ist einmalig. Die Person vergibt ein Passwort (mindestens 12 Zeichen). Standardpasswörter gibt es nicht. Anmeldung: Passwort, dann Code aus der E-Mail (5 Minuten, 5 Versuche, neuer Code jederzeit ohne Wartezeit, der alte wird dabei ungültig). Passwort vergessen: Link zum Zurücksetzen (60 Minuten). Nach dem Zurücksetzen enden alle Sitzungen. Wenn keine E-Mail ankommt Spam-Ordner prüfen, Adresse prüfen, im Audit-Protokoll nach dem Versand suchen und die Maildienst-Einstellungen testen („Testmail“). Passwörter und Codes stehen nie in Protokollen. Notzugang Fällt der Maildienst aus, kommst du über die Recovery-Passphrase der lokalen Oberfläche weiter (nur für Administratoren, nur lokal).',
  ),
  17 => 
  array (
    'slug' => 'agent-installation',
    'group' => 'guides',
    'title' => 'Agent installieren (Windows und Debian/Ubuntu)',
    'text' => 'Neben dem Docker-Image (Docker Desktop) gibt es den BlogSite Agent als Installationspaket. Die Pakete enthalten die Laufzeit (Node.js) und keinerlei Zugangsdaten oder Schlüssel; diese entstehen erst beim Koppeln im lokalen Datenordner. Download: direkt von dieser Seite (Vorabversion) – Windows (.msi), Debian/Ubuntu (.deb); Prüfsummen: msi, deb. Dieselben Dateien liegen auch als GitHub-Release. System Datei Windows 64 Bit blogsite-agent-0.1.0-x64.msi Debian, Ubuntu (amd64) blogsite-agent_0.1.0_amd64.deb Vor der Installation: Datei prüfen Zu jeder Datei gibt es eine .sha256-Datei. Die Prüfsumme muss mit der Datei übereinstimmen; vergleiche sie im Zweifel mit der Prüfsumme im GitHub-Release. Windows (PowerShell): Get-FileHash .\\blogsite-agent-0.1.0-x64.msi -Algorithm SHA256 Linux: sha256sum -c blogsite-agent_0.1.0_amd64.deb.sha256 Windows MSI doppelklicken und die Rückfrage nach Administratorrechten bestätigen. Der Installer ist nicht signiert: Windows zeigt eine SmartScreen-Warnung („Weitere Informationen“ → „Trotzdem ausführen“). Bitte vorher die Prüfsumme kontrollieren. Der Agent startet automatisch als Aufgabe „BlogSite Agent“ (Konto Lokaler Dienst, kein Administrator) und bei jedem Windows-Start. Im Startmenü BlogSite Agent – Oberfläche öffnen wählen (fragt nach Administratorrechten, weil der Einrichtungs-Token im Protokoll steht). Die Oberfläche ist nur auf diesem Rechner unter http://127.0.0.1:8787 erreichbar. In der Oberfläche mit dem Kopplungscode aus BlogSite koppeln (siehe Connect), danach in BlogSite bestätigen. Daten, Konfiguration (agent.env) und Protokoll liegen unter C:\\ProgramData\\BlogSite Agent und sind nur für Administratoren und den Agenten zugänglich. Provider-Schlüssel gehören in agent.env, nie in BlogSite. Debian / Ubuntu sudo apt install ./blogsite-agent_0.1.0_amd64.deb sudo blogsite-agent-url Der zweite Befehl zeigt die Einrichtungs-Adresse mit Token. Der Dienst blogsite-agent läuft gehärtet unter einem eigenen Benutzer; Daten liegen in /var/lib/blogsite-agent, die Konfiguration in /etc/blogsite-agent/agent.env (nach Änderung sudo systemctl restart blogsite-agent). Aktualisieren und entfernen Aktualisieren: neues Paket installieren; Kopplung und Daten bleiben erhalten. Eine automatische Aktualisierung gibt es nicht. Windows entfernen: unter „Apps“ deinstallieren. Die Daten unter ProgramData bleiben erhalten und lassen sich von Hand löschen. Debian entfernen: sudo apt remove blogsite-agent (Daten bleiben) bzw. sudo apt purge blogsite-agent (Daten und Benutzer werden gelöscht). Grenzen dieser Vorabversion Nur amd64; Windows-Installer unsigniert; kein Paketrepository und keine Selbstaktualisierung. Getestet sind Installation, Start und Entfernung; ein Windows-Neustart und ein Update über eine neuere Version sind noch nicht geprüft.',
  ),
  18 => 
  array (
    'slug' => 'connect-api',
    'group' => 'reference',
    'title' => 'Connect-API',
    'text' => 'Alle Anfragen verwenden JSON über HTTPS. Endpunkt Zweck POST /api/connect/pair Kopplung mit Code, Zertifikat und Besitznachweis GET /api/connect/status Status und Rechte (signiert) POST /api/connect/renew Zertifikatserneuerung (signiert mit dem bisherigen Schlüssel) POST /api/connect/agent/sync Registrierung, Heartbeat, Scheduler-Zustand; Antwort mit Ausführungsfreigabe und Befehlen (Funktion agent.sync) POST /api/connect/agent/events Lauf gestartet, fehlgeschlagen, abgebrochen, übersprungen POST /api/connect/agent/results Ergebnis als age-Chiffrat; 201 neu, 200 Duplikat, 409 abweichender Inhalt zur selben Lauf-Identität (Funktion agent.result) POST /api/connect/agent/commands/ack Befehl bestätigen POST /api/connect/agent/definition Lokale Definition der Zentrale vorschlagen (nur freigegebene Felder, nie Geheimnisse; Funktion agent.sync) Signatur: HTTP Message Signatures (RFC 9421), Algorithmus ecdsa-p256-sha256, abgedeckt: @method, @target-uri, content-digest (RFC 9530, SHA-256), content-type; Parameter created, expires, nonce, keyid (SHA-256-Fingerabdruck des Zertifikats). Zeitfenster ±120 s, Gültigkeit höchstens 300 s, jede Kennung nur einmal. Fehlerantworten sind nach außen einheitlich 401. Sync-Felder (Version 2, additiv): Anfrage config{applied_version,checksum,state,error}, capabilities, released; Antwort desired{version,checksum,package} nur bei Abweichung. Ergebnisse und Ereignisse nehmen nur aktive oder auslaufende Zuweisungen an (sonst 409 not_assigned).',
  ),
  19 => 
  array (
    'slug' => 'release-manifest',
    'group' => 'reference',
    'title' => 'Release-Manifest',
    'text' => 'Jedes Release enthält release-manifest.json und SHA256SUMS. Das Manifest nennt Version, Commit, Komponenten (Kern, Agent-Image mit Digest, Author App, Compose-Datei), Datenbankmigrationen, die Connect-API-Kompatibilität und alle Artefakte mit SHA-256. Die Prüfung ist streng: Fehlt eine Datei, ist eine zusätzlich vorhanden oder stimmt eine Prüfsumme nicht, gilt das Release als ungültig. Die Downloads auf dieser Seite entstehen ausschließlich aus dem Manifest dieser Installation.',
  ),
  20 => 
  array (
    'slug' => 'konfiguration',
    'group' => 'reference',
    'title' => 'Konfiguration des Agenten',
    'text' => 'Variable Bedeutung Standard AGENT_PROFILE connect, worker, research, mcp, all-in-one connect AGENT_UI_PORT Port der lokalen Oberfläche 8787 AGENT_UI_BIND Bind-Adresse (nur Loopback empfohlen) 127.0.0.1 AGENT_DATA_DIR Datenverzeichnis /data ANTHROPIC_API_KEY, OPENAI_API_KEY Provider-Zugang, nur aus der Umgebung – MCP-Server und erlaubte Hosts stehen in mcp.json im Datenverzeichnis.',
  ),
);
