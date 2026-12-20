# Zentrale Verwaltung und mehrere Komponenten

BlogSite verwaltet Agenten **zentral** (gewünschter Zustand), die **Ausführung** bleibt **dezentral** auf deinem Rechner (gemeldeter Zustand). BlogSite startet nie selbst etwas.

## Runtime und Komponente
- **Runtime**: das gekoppelte Programm (z. B. Docker-Container) mit eigenem Zertifikat. Eine Runtime führt mehrere Komponenten aus.
- **Komponente (Workload)**: eine Aufgabe, z. B. OpenAI-, Anthropic-, Google-, Foundry-, Recherche-, Crawler-, MCP- oder Quellen-Beobachter. Sie hat **kein eigenes Zertifikat**, sondern wird einer Runtime zugewiesen.

Du koppelst eine Runtime **einmal** (Admin → Verbindungen) und legst weitere Komponenten unter **Komponenten** an. Sie erscheinen nach der nächsten Synchronisation (etwa 20 Sekunden) automatisch; die Runtime bestätigt die angewendete Version.

## Zuweisung und Wechsel
Eine Komponente läuft immer auf genau einer Runtime. Beim Wechsel gibt die alte Runtime sie nach dem laufenden Job frei und meldet das; erst dann wird sie auf der neuen aktiv. So läuft nichts doppelt. „Erzwingen“ ist nur mit Bestätigung möglich, falls die alte Runtime nicht erreichbar ist.

## Provider und Zugangsdaten
Provider-Profile enthalten Anbieter, Modell, erlaubte Endpunkte, Kostenlimit und nur den **Namen** eines Geheimnisses (Referenz). Den Wert hinterlegst du lokal: Umgebungsvariable `BLOGSITE_SECRET_<NAME>` oder Datei `/run/secrets/<name>`. BlogSite erfährt nur, ob das Geheimnis vorhanden ist. Fehlt es, endet der Lauf kontrolliert mit „secret_missing“.

## Lokale Freigabe kritischer Werte
Neue Provider-Endpunkte, Quellen-Hosts und Tools wendet die Runtime erst nach **lokaler Freigabe** an („Zentrale Konfiguration“ in der lokalen Oberfläche). Bis dahin gilt die letzte gültige Version. Zentrale Konfiguration kann lokale Grenzen nicht erweitern.

## Agent-Benutzer und lokale Anmeldung
Die Anmeldung an der lokalen Agent-Oberfläche funktioniert **ohne Microsoft Entra ID**. Eine Entra-App-Registrierung ist nicht nötig.

**Einladen (Administration → Sicherheit → Agent-Benutzer):** Name, E-Mail-Adresse, Sprache sowie Runtime und Rolle angeben. Die eingeladene Person erhält eine E-Mail von `brors.net` und vergibt ihr Passwort selbst (mindestens 12 Zeichen, Passwortmanager erlaubt). Es wird nie ein Passwort erzeugt oder verschickt.

**Anmelden:** In der lokalen Oberfläche „Mit BlogSite-Konto anmelden“ wählen. Auf der BlogSite-Seite E-Mail-Adresse und Passwort eingeben; danach kommt ein 6-stelliger Sicherheitscode per E-Mail (5 Minuten gültig, einmalig, höchstens 5 Versuche, neuer Code frühestens nach 60 Sekunden). Anschließend kehrt der Browser zur lokalen Oberfläche zurück. Der Agent löst die Anmeldung über seinen zertifikatsgebundenen Kanal ein; sie gilt nur für genau diese Runtime.

**Rollen je Runtime:** Runtime Administrator, Workload Administrator, Operator, Provider Administrator, MCP Administrator, Security Administrator, Auditor, Viewer. Was nicht erlaubt ist, ist verboten (deny by default).

**Sperren, Entzug, Sitzungen:** Rollenentzug, Sperre und „Sitzungen beenden“ wirken mit der nächsten Synchronisation (etwa 20 Sekunden). Sitzungen enden nach 30 Minuten Leerlauf oder 8 Stunden. Ist die Runtime länger als 30 Minuten ohne Synchronisation, enden Sitzungen; eine Neuanmeldung ist offline nicht möglich.

**Passwort vergessen:** Auf der Anmeldeseite „Passwort vergessen?“ wählen. Nach einer Passwortänderung enden alle Sitzungen.

**Notfallzugang (Recovery):** Eine Recovery-Passphrase wird einmal angezeigt und lokal nur als Hash gespeichert. Sie ist der einzige Zugang ohne Verbindung zu BlogSite; nach 5 Fehlversuchen ist sie 10 Minuten gesperrt. Das Start-Token gilt nur für die Ersteinrichtung.

**Hinweis:** Passwort und E-Mail-Code sind kein phishing-resistentes Verfahren. Prüfe immer, dass du dich auf deiner BlogSite-Adresse anmeldest.

## MCP-Wünsche
Zentral hinterlegte MCP-Server und Tools sind **Wünsche**: Die Runtime zeigt sie an, erlaubt sie aber nur, wenn lokal freigegeben. MCP-Ergebnisse gelten als nicht vertrauenswürdig.

## Bestehende Verbindungen umwandeln
Alte Verbindungen der Typen OpenAI, Google usw. bleiben gültig. Mit dem Assistenten „In Komponente umwandeln“ wird daraus nach ausdrücklicher Bestätigung eine Komponente auf einer vorhandenen Runtime; die alte Verbindung wird widerrufen. Lokal angelegte Agenten kannst du der Zentrale vorschlagen (nie Geheimnisse oder Ergebnisse).

## Diagnose
Im Admin siehst du je Runtime gewünschte und angewendete Version, Konfigurationsstatus („synchronisiert“, „wartet auf Freigabe“, Fehler), Fähigkeiten, Jobs und Übertragungen. Lokal: Bereich Diagnose. Updates, Backup und Restore: siehe die jeweiligen Anleitungen; das Datenvolumen enthält Konfiguration, Verlauf und Zertifikat.
