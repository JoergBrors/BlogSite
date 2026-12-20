# Agenten

Ein Agent ist ein Programm auf deinem Rechner (Docker-Container), das **nach eigenem Zeitplan** arbeitet und seine Ergebnisse an BlogSite **sendet**. BlogSite startet nichts, ruft nichts ab und braucht dafür weder Cron noch GitHub-Runner. Ergebnisse kommen als **verschlüsselte Entwürfe** zur menschlichen Prüfung; Agenten veröffentlichen nie.

## Wer führt was?
- **Der Agent** führt Definitionen, Zeitpläne, Läufe, Wiederholungen und Limits. Alles liegt in einer lokalen Datenbank im Datenvolumen (`agent.db`).
- **BlogSite** führt Verbindung, Zertifikat, Berechtigungen, Überwachung, Ergebnisempfang, Prüfung und Veröffentlichung. Im Admin unter „Zeitpläne und Jobs“ siehst du nur, was der Agent gemeldet hat: Zustand, letzter Kontakt, letzter Lauf und – nur bei laufendem Scheduler – der nächste Lauf.

## Agent anlegen
Lokale Oberfläche, Bereich **Agenten**: Name, Aufgabe, Anweisungen, Anbieter (OpenAI, Anthropic, Google, Azure AI Foundry), Quellen, freigegebene MCP-Tools, Empfängerschlüssel (age) und Limits. Bereich **Zeitpläne**: Intervall (5–1440 Minuten), täglich, wöchentlich, Cron (fünf Felder, höchstens alle 5 Minuten) oder nur manuell, mit Zeitzone. Sommerzeit wird beachtet: Eine ausgefallene Ortszeit läuft zum ersten gültigen Zeitpunkt, eine doppelte nur einmal.

Die lokale Oberfläche hat zwölf Bereiche: Übersicht, Verbindungen, Agenten, Zeitpläne, Laufende Jobs, Laufhistorie, Provider, MCP-Server, MCP-Tools, Ausstehende Übertragungen, Zertifikate und Diagnose. Zugangsdaten werden nie angezeigt.

## Steuerbefehle aus BlogSite
Im Admin kannst du je Agent **Jetzt ausführen**, **Pausieren**, **Fortsetzen**, **Lauf abbrechen**, **Status aktualisieren** und **Diagnose anfordern** auslösen. Der Agent holt Befehle bei seiner nächsten Synchronisation (etwa alle 20 Sekunden) ab, führt jeden genau einmal aus und bestätigt ihn. Ein Befehl gilt 24 Stunden.

## Wenn etwas ausfällt
- **Server nicht erreichbar:** Der Agent arbeitet weiter. Ergebnisse liegen in der Warteschlange „Ausstehende Übertragungen“ und werden mit Wiederholung nachgesendet; nichts geht verloren und nichts wird doppelt angelegt (jeder Lauf hat eine feste Kennung).
- **Agent war aus:** Beim Start holt er höchstens einen verpassten Lauf nach, und nur innerhalb des eingestellten Nachholfensters.
- **Ausführungsfreigabe:** BlogSite erteilt bei jeder erfolgreichen Synchronisation eine Freigabe für 72 Stunden. Läuft sie ab (lange offline, widerrufene Verbindung), starten keine neuen kostenpflichtigen Läufe mehr. Lokale Testläufe mit dem Mock-Anbieter bleiben möglich.
- **Verbindung widerrufen:** Der Agent stoppt die Übertragung und zeigt es in der Oberfläche an.

## Profile
`connect` (nur Verbindung), `worker`/`research` (Läufe ausführen), `mcp` (MCP-Gateway), `crawler` (prüft ausschließlich die im Agenten genannten https-Quellen, nur öffentliche Adressen), `all-in-one`.

## Ohne Docker, z. B. Azure Functions
Ein Timer-Trigger in Azure kann den Agenten ebenfalls betreiben, solange er dieselbe Schnittstelle nutzt: koppeln, regelmäßig synchronisieren und Ergebnisse signiert senden (siehe Connect-API). Der Zeitplan liegt dann im Timer der Funktion; BlogSite zeigt gemeldete Daten wie bei jedem anderen Agenten.

Eine Agentendefinition ist reine Konfiguration. Private Inhalte werden nicht an KI-Anbieter gesendet.
