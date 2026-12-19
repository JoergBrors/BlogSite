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
    'text' => 'Docker Desktop installieren und starten. Die Compose-Datei aus den Downloads verwenden und docker compose up -d ausführen. Den Link mit Zugriffstoken aus docker logs öffnen (lokale Oberfläche, nur auf diesem Rechner erreichbar, Port 8787). Koppeln wie unter Connect beschrieben. Der Container läuft als normaler Benutzer, mit schreibgeschütztem Dateisystem und ohne zusätzliche Rechte. Provider-Schlüssel (z. B. ANTHROPIC_API_KEY) werden nur als Umgebungsvariablen übergeben und nie gespeichert oder angezeigt. Das Datenvolumen enthält den Verbindungsschlüssel – sichere es wie ein Passwort.',
  ),
  3 => 
  array (
    'slug' => 'agenten',
    'group' => 'guides',
    'title' => 'Agenten',
    'text' => 'Agenten holen Aufträge ab (Recherche, Zusammenfassung) und liefern Entwürfe zur menschlichen Prüfung. Sie haben nur die Rechte „Auftrag abholen“ und „Ergebnis liefern“ – nie Veröffentlichung oder Scheduler. Profile: connect (nur Verbindung), worker/research (Aufträge verarbeiten), mcp (MCP-Gateway), all-in-one. Das Profil crawler prüft ausschließlich die in einem Agenten genannten https-Quellen (nur diese Hosts, nur öffentliche Adressen). Agenten legst du in der lokalen Oberfläche unter „Agenten“ an: Name, Aufgabe, Anweisungen, Anbieter (OpenAI, Anthropic, Google, Azure AI Foundry), Quellen, freigegebene Tools, Zeitplan und Limits. Die Prüfung durch einen Menschen ist Pflicht; Agenten veröffentlichen nie. Eine Agentendefinition ist reine Konfiguration (Aufgabe, Anbieter, erlaubte Quellen und Tools, Limits). Sie verlangt immer eine Prüfung der Ergebnisse. Private Inhalte werden nicht an KI-Anbieter gesendet.',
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
    'text' => 'Sichere regelmäßig: die Datenbank (Dump), config/.env und config/certs/ (Zugangsdaten, Zertifikate – geschützt aufbewahren), den age-Schlüssel (verschlüsselt, offline, getrennt vom Rechner). Nicht kopieren: Verbindungsschlüssel von Agenten und Apps. Nach einer Wiederherstellung auf einem anderen Rechner koppelst du neu. Teste die Wiederherstellung mindestens einmal auf einem anderen System.',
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
    'slug' => 'connect-api',
    'group' => 'reference',
    'title' => 'Connect-API',
    'text' => 'Alle Anfragen verwenden JSON über HTTPS. Endpunkt Zweck POST /api/connect/pair Kopplung mit Code, Zertifikat und Besitznachweis GET /api/connect/status Status und Rechte (signiert) POST /api/connect/renew Zertifikatserneuerung (signiert mit dem bisherigen Schlüssel) /api/agent/jobs/* Aufträge abholen und Ergebnisse liefern (signiert, nur mit passenden Rechten) Signatur: HTTP Message Signatures (RFC 9421), Algorithmus ecdsa-p256-sha256, abgedeckt: @method, @target-uri, content-digest (RFC 9530, SHA-256), content-type; Parameter created, expires, nonce, keyid (SHA-256-Fingerabdruck des Zertifikats). Zeitfenster ±120 s, Gültigkeit höchstens 300 s, jede Kennung nur einmal. Fehlerantworten sind nach außen einheitlich 401.',
  ),
  15 => 
  array (
    'slug' => 'release-manifest',
    'group' => 'reference',
    'title' => 'Release-Manifest',
    'text' => 'Jedes Release enthält release-manifest.json und SHA256SUMS. Das Manifest nennt Version, Commit, Komponenten (Kern, Agent-Image mit Digest, Author App, Compose-Datei), Datenbankmigrationen, die Connect-API-Kompatibilität und alle Artefakte mit SHA-256. Die Prüfung ist streng: Fehlt eine Datei, ist eine zusätzlich vorhanden oder stimmt eine Prüfsumme nicht, gilt das Release als ungültig. Die Downloads auf dieser Seite entstehen ausschließlich aus dem Manifest dieser Installation.',
  ),
  16 => 
  array (
    'slug' => 'konfiguration',
    'group' => 'reference',
    'title' => 'Konfiguration des Agenten',
    'text' => 'Variable Bedeutung Standard AGENT_PROFILE connect, worker, research, mcp, all-in-one connect AGENT_UI_PORT Port der lokalen Oberfläche 8787 AGENT_UI_BIND Bind-Adresse (nur Loopback empfohlen) 127.0.0.1 AGENT_DATA_DIR Datenverzeichnis /data ANTHROPIC_API_KEY, OPENAI_API_KEY Provider-Zugang, nur aus der Umgebung – MCP-Server und erlaubte Hosts stehen in mcp.json im Datenverzeichnis.',
  ),
);
