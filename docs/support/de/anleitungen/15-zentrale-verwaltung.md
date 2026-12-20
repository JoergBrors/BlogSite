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

## Rollen und lokale Anmeldung
Rollen: Platform Administrator, Runtime Administrator, Workload Administrator, Workload Operator, MCP Administrator, Security Administrator, Auditor, Viewer. Die Benutzerliste je Runtime wird mit synchronisiert. An der lokalen Oberfläche meldest du dich per Microsoft Entra ID an (eigene App-Registrierung als öffentlicher Client, Weiterleitung `http://localhost:<Port>/auth/callback`, keine Geheimnisse). Das Start-Token dient nur der Ersteinrichtung. Die **Recovery-Passphrase** wird einmal angezeigt und ermöglicht den Notfallzugang; nach 5 Fehlversuchen ist sie 10 Minuten gesperrt. Ist die Runtime länger als 12 Stunden offline, ist nur noch der Notfallzugang möglich.

## MCP-Wünsche
Zentral hinterlegte MCP-Server und Tools sind **Wünsche**: Die Runtime zeigt sie an, erlaubt sie aber nur, wenn lokal freigegeben. MCP-Ergebnisse gelten als nicht vertrauenswürdig.

## Bestehende Verbindungen umwandeln
Alte Verbindungen der Typen OpenAI, Google usw. bleiben gültig. Mit dem Assistenten „In Komponente umwandeln“ wird daraus nach ausdrücklicher Bestätigung eine Komponente auf einer vorhandenen Runtime; die alte Verbindung wird widerrufen. Lokal angelegte Agenten kannst du der Zentrale vorschlagen (nie Geheimnisse oder Ergebnisse).

## Diagnose
Im Admin siehst du je Runtime gewünschte und angewendete Version, Konfigurationsstatus („synchronisiert“, „wartet auf Freigabe“, Fehler), Fähigkeiten, Jobs und Übertragungen. Lokal: Bereich Diagnose. Updates, Backup und Restore: siehe die jeweiligen Anleitungen; das Datenvolumen enthält Konfiguration, Verlauf und Zertifikat.
